<?php

namespace App\Services\Extraction;

/**
 * Makes sure an uploaded document belongs to the logged-in taxpayer and to the
 * tax year being filed. Pure PHP (no Laravel), so it can be unit tested.
 *
 *  - PAN:  documents issued against the taxpayer's PAN (Form 16, 26AS, AIS, TIS, …)
 *          are rejected when they carry another person's PAN and not the user's.
 *  - Name: when no PAN can be read, the user's name must appear, otherwise the
 *          document is rejected for PAN-based documents and flagged for the rest.
 *  - Year: an assessment / financial / tax year (or a salary-slip month) that is
 *          printed on the document must match the year being filed.
 *
 * Rent receipts and donation receipts carry the landlord's / trust's PAN, so only
 * the user's name and the year are checked there.
 */
class DocumentOwnershipCheck
{
    /** PAN must be the user's: another individual's PAN (and not the user's) → reject. */
    private const PAN_DOCS = ['form16', 'form26as', 'ais', 'tis', 'salaryslip', 'cg', 'bank', 'homeloan', 'taxaudit', 'prevreturn', 'form10b', 'form10'];

    /** If neither the user's PAN nor name is found, the user is warned (health / 80C proofs may be in a family member's name). */
    private const NAME_DOCS = ['salaryslip', 'cg', 'bank', 'homeloan', 'rent', 'donation', 'financials', 'taxaudit', 'prevreturn', 'partnerdeed', 'aopdeed', 'registration'];

    /** These must show the user's PAN or name; if neither can be read → reject. */
    private const STRICT_DOCS = ['form16', 'form26as', 'ais', 'tis'];

    /** Documents that state the year they relate to. */
    private const YEAR_DOCS = ['form16', 'form26as', 'ais', 'tis', 'salaryslip', 'cg', 'bank', 'homeloan', 'inv80c', 'health', 'donation', 'rent', 'financials', 'taxaudit', 'prevreturn', 'form10b'];

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    /**
     * @param string $type      document type id (DocumentCatalog)
     * @param string $text      text read from the file (JSON is flattened to "key: value" lines)
     * @param string $userPan   taxpayer's PAN
     * @param string $userName  taxpayer's name
     * @param int    $fyStart   tax year being filed, e.g. 2025 for FY 2025-26 (AY 2026-27)
     * @param array  $data      extracted fields (salary-slip month etc.)
     * @return array{ok:bool, error:?array{en:string,hi:string}, warnings:string[], found:array}
     */
    public static function check(string $type, string $text, string $userPan, string $userName, int $fyStart, array $data = []): array
    {
        $warnings = [];
        $upper = strtoupper($text);
        $userPan = strtoupper(trim($userPan));
        // PANs of the same kind as the taxpayer (4th letter: P person, C company, F firm…)
        $found = ['pans' => self::individualPans($upper, strlen($userPan) === 10 ? $userPan[3] : 'P'), 'fy' => [], 'name' => false];
        $readable = trim($text) !== '';

        // ---- 1. whose document is it? ----
        $panMatch = $userPan !== '' && str_contains($upper, $userPan);
        $found['name'] = self::nameFound($upper, $userName);
        if ($readable && $userPan !== '' && in_array($type, self::PAN_DOCS, true) && !$panMatch) {
            $others = array_values(array_diff($found['pans'], [$userPan]));
            if ($others) {
                $p = self::mask($others[0]);

                return self::reject(
                    "This document belongs to another PAN ($p), not to your PAN " . self::mask($userPan) . '. Please upload your own document.',
                    "यह दस्तावेज़ किसी और PAN ($p) का है, आपके PAN " . self::mask($userPan) . ' का नहीं। कृपया अपना दस्तावेज़ अपलोड करें।',
                    $found
                );
            }
        }
        if ($readable && !$panMatch && !$found['name']) {
            if (in_array($type, self::STRICT_DOCS, true)) {
                return self::reject(
                    'Your PAN or name could not be found in this document, so it cannot be used. Please upload the document issued to you (PAN ' . self::mask($userPan) . ').',
                    'इस दस्तावेज़ में आपका PAN या नाम नहीं मिला, इसलिए इसे इस्तेमाल नहीं किया जा सकता। कृपया अपने PAN (' . self::mask($userPan) . ') वाला दस्तावेज़ अपलोड करें।',
                    $found
                );
            }
            if (in_array($type, self::NAME_DOCS, true)) {
                $warnings[] = 'Your name / PAN could not be found in this document — make sure it is yours before confirming.';
            }
        }
        if (!$readable && in_array($type, self::STRICT_DOCS, true)) {
            $warnings[] = 'The file could not be read, so your PAN could not be verified — check that this is your own document.';
        }

        // ---- 2. which year is it for? ----
        if (in_array($type, self::YEAR_DOCS, true)) {
            if ($type === 'prevreturn') {
                $fyStart--;                       // last year's return
            }
            $label = self::fyLabel($fyStart);
            if ($type === 'salaryslip') {
                $months = self::monthsIn((string) ($data['month'] ?? '') . "\n" . $text);
                if ($months && !array_filter($months, fn ($ym) => self::inFy($ym, $fyStart))) {
                    [$y, $m] = $months[0];

                    return self::reject(
                        'This salary slip is for ' . self::monthName($m) . " $y, which is not in $label. Please upload slips from April $fyStart to March " . ($fyStart + 1) . '.',
                        'यह सैलरी स्लिप ' . self::monthName($m) . " $y की है, जो $label में नहीं आती। कृपया अप्रैल $fyStart से मार्च " . ($fyStart + 1) . ' की स्लिप अपलोड करें।',
                        $found
                    );
                }
            } else {
                $found['fy'] = self::yearsIn($text);
                if ($found['fy'] && !in_array($fyStart, $found['fy'], true)) {
                    $docLabel = self::fyLabel($found['fy'][0]);

                    return self::reject(
                        "This document is for $docLabel, but you are filing for $label. Please upload the document for $label.",
                        "यह दस्तावेज़ $docLabel का है, जबकि आप $label का रिटर्न भर रहे हैं। कृपया $label का दस्तावेज़ अपलोड करें।",
                        $found
                    );
                }
                if (!$found['fy'] && in_array($type, self::STRICT_DOCS, true) && $readable) {
                    $warnings[] = "The year could not be read from this document — make sure it is for $label.";
                }
            }
        }

        return ['ok' => true, 'error' => null, 'warnings' => $warnings, 'found' => $found];
    }

    /** "FY 2025-26 (AY 2026-27)" for the old Act, "tax year 2026-27" from 2026. */
    public static function fyLabel(int $start): string
    {
        $fy = $start . '-' . substr((string) ($start + 1), 2);

        return $start >= 2026 ? "tax year $fy" : "FY $fy (AY " . ($start + 1) . '-' . substr((string) ($start + 2), 2) . ')';
    }

    /**
     * Financial-year starts named in the text (assessment years are converted).
     * @return int[]
     */
    public static function yearsIn(string $text): array
    {
        $out = [];
        $sep = '[\s_\.:"\'=\-]*';
        $range = '(20\d{2})\s*(?:-|–|—|\/|to)\s*(20\d{2}|\d{2})\b';
        $patterns = [
            -1 => ['/assessment' . $sep . 'year' . $sep . $range . '/i', '/\bA\.?\s?Y\.?' . $sep . $range . '/i'],
            0 => ['/financial' . $sep . 'year' . $sep . $range . '/i', '/\bF\.?\s?Y\.?' . $sep . $range . '/i', '/\btax' . $sep . 'year' . $sep . $range . '/i', '/previous' . $sep . 'year' . $sep . $range . '/i'],
        ];
        foreach ($patterns as $shift => $list) {
            foreach ($list as $re) {
                if (!preg_match_all($re, $text, $m, PREG_SET_ORDER)) {
                    continue;
                }
                foreach ($m as $hit) {
                    $a = (int) $hit[1];
                    $b = (int) $hit[2];
                    $b = $b < 100 ? (int) floor($a / 100) * 100 + $b : $b;
                    if ($b !== $a + 1) {
                        continue;          // not a year range like 2025-26
                    }
                    $out[] = $a + $shift;
                }
            }
        }
        // accounts "for the year ended 31st March 2026" / "as at 31.03.2026"
        if (preg_match_all('/(?:year|period)\s+ended\s+(?:on\s+)?31(?:st)?[\s\-\/\.]*(?:march|mar|03)[\s\-\/\.,]*(20\d{2})/i', $text, $m)) {
            foreach ($m[1] as $y) {
                $out[] = (int) $y - 1;
            }
        }
        // a period such as "01-Apr-2025 to 31-Mar-2026"
        if (preg_match_all('/0?1[\s\-\/\.]*(?:apr[a-z]*|04)[\s\-\/\.,]*(20\d{2})\s*(?:to|-|–)\s*31[\s\-\/\.]*(?:mar[a-z]*|03)[\s\-\/\.,]*(20\d{2})/i', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                if ((int) $hit[2] === (int) $hit[1] + 1) {
                    $out[] = (int) $hit[1];
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** @return array<int,array{0:int,1:int}> [year, month] pairs such as "March 2026", "Mar-26", "03/2026" */
    public static function monthsIn(string $text): array
    {
        $out = [];
        $month = '(jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sep(?:t(?:ember)?)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)';
        if (preg_match_all('/\b' . $month . '\b\.?[\s\-\/,\']*((?:20)?\d{2})\b/i', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $y = (int) $hit[2];
                $y = $y < 100 ? 2000 + $y : $y;
                if ($y >= 2000 && $y <= 2100) {
                    $out[] = [$y, self::MONTHS[strtolower(substr($hit[1], 0, 3))]];
                }
            }
        }

        return $out;
    }

    private static function inFy(array $ym, int $fyStart): bool
    {
        [$y, $m] = $ym;

        return ($y === $fyStart && $m >= 4) || ($y === $fyStart + 1 && $m <= 3);
    }

    private static function monthName(int $m): string
    {
        return ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'][$m];
    }

    /** PANs of one holder type (4th letter, P = individual) printed in the text; other kinds and TANs are ignored. */
    private static function individualPans(string $upper, string $kind = 'P'): array
    {
        $kind = preg_match('/^[A-Z]$/', $kind) ? $kind : 'P';
        preg_match_all('/(?<![A-Z0-9])([A-Z]{3}' . $kind . '[A-Z][0-9]{4}[A-Z])(?![A-Z0-9])/', $upper, $m);

        return array_values(array_unique($m[1]));
    }

    /** True when the user's first name (or initials + surname) appears as a word. */
    private static function nameFound(string $upper, string $name): bool
    {
        $parts = array_values(array_filter(
            preg_split('/[^A-Z0-9]+/', strtoupper($name), -1, PREG_SPLIT_NO_EMPTY),
            fn ($w) => strlen($w) >= 3 && !in_array($w, ['MR', 'MRS', 'MS', 'SHRI', 'SMT', 'KUMAR', 'KUMARI', 'DEVI', 'THE', 'PVT', 'PRIVATE', 'LTD', 'LIMITED', 'LLP', 'AND', 'COMPANY'], true)
        ));
        if (!$parts) {
            return false;
        }
        $text = ' ' . preg_replace('/[^A-Z0-9]+/', ' ', $upper) . ' ';
        $first = $parts[0];
        $last = end($parts);
        if (str_contains($text, " $first ")) {
            return true;
        }

        // initials, e.g. "A K SINGH" for "Abhishek Kumar Singh"
        return count($parts) > 1 && str_contains($text, " $last ") && (bool) preg_match('/ ' . $first[0] . ' (?:[A-Z] )*' . $last . ' /', $text);
    }

    private static function mask(string $pan): string
    {
        return strlen($pan) === 10 ? substr($pan, 0, 2) . 'XXX' . substr($pan, 5, 4) . substr($pan, 9) : $pan;
    }

    private static function reject(string $en, string $hi, array $found): array
    {
        return ['ok' => false, 'error' => ['en' => $en, 'hi' => $hi], 'warnings' => [], 'found' => $found];
    }
}
