<?php

namespace App\Tax;

/**
 * Taxpayer types, decided by the 4th letter of the PAN.
 *
 *  P individual  → personal flow (ITR-1/2/3/4)
 *  H HUF         → personal flow (ITR-2/3/4), HUF rules
 *  C company     → corporate flow (ITR-6; ITR-7 for a section 8 company claiming exemption)
 *  F firm / LLP  → corporate flow (ITR-5)
 *  A AOP, B BOI, J artificial juridical person, L local authority, T trust
 *                → corporate flow (ITR-5; ITR-7 when claiming exemption as a trust / institution / political party)
 *
 * Not supported yet: G (government), and co-operative societies (they also get "A" — refused inside the AOP flow).
 */
class EntityKinds
{
    public const BY_LETTER = [
        'P' => 'individual', 'H' => 'huf', 'C' => 'company', 'F' => 'firm',
        'A' => 'aop', 'B' => 'boi', 'J' => 'ajp', 'L' => 'local', 'T' => 'trust',
    ];

    /** Kinds that use the personal (individual) flow. */
    public const PERSONAL = ['individual', 'huf'];

    /** Kinds that may claim exemption and file ITR-7. */
    public const ITR7_CAPABLE = ['company', 'aop', 'boi', 'ajp', 'trust'];

    public const LABELS = [
        'individual' => ['en' => 'Individual', 'hi' => 'व्यक्ति'],
        'huf' => ['en' => 'Hindu Undivided Family (HUF)', 'hi' => 'हिंदू अविभाजित परिवार (HUF)'],
        'company' => ['en' => 'Company', 'hi' => 'कंपनी'],
        'firm' => ['en' => 'Firm / LLP', 'hi' => 'फर्म / LLP'],
        'aop' => ['en' => 'Association of Persons (AOP) / society', 'hi' => 'व्यक्तियों का संघ (AOP) / सोसाइटी'],
        'boi' => ['en' => 'Body of Individuals (BOI)', 'hi' => 'व्यक्तियों का निकाय (BOI)'],
        'ajp' => ['en' => 'Artificial juridical person', 'hi' => 'कृत्रिम न्यायिक व्यक्ति'],
        'local' => ['en' => 'Local authority', 'hi' => 'स्थानीय प्राधिकरण'],
        'trust' => ['en' => 'Trust', 'hi' => 'ट्रस्ट'],
    ];

    public static function fromPan(?string $pan): ?string
    {
        $pan = strtoupper(trim((string) $pan));
        if (!preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $pan)) {
            return null;
        }

        return self::BY_LETTER[$pan[3]] ?? null;
    }

    public static function letter(string $kind): ?string
    {
        $l = array_search($kind, self::BY_LETTER, true);

        return $l === false ? null : $l;
    }

    public static function isPersonal(?string $kind): bool
    {
        return in_array($kind ?: 'individual', self::PERSONAL, true);
    }

    public static function isCorporate(?string $kind): bool
    {
        return in_array($kind, array_values(self::BY_LETTER), true) && !self::isPersonal($kind);
    }

    public static function supported(?string $kind): bool
    {
        return in_array($kind, array_values(self::BY_LETTER), true);
    }

    /** Registration number shown at sign-up: CIN for companies, LLPIN for LLPs, registration no. for societies / trusts. */
    public static function regNoKind(string $kind): ?string
    {
        return match ($kind) {
            'company' => 'cin',
            'firm' => 'llpin',
            'aop', 'boi', 'trust', 'ajp', 'local' => 'reg',
            default => null,
        };
    }
}
