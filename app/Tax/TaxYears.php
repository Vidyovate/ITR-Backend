<?php

namespace App\Tax;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Tax-year metadata: labels, due dates, filing status. Pure PHP (no Laravel),
 * so the whole tax engine can be unit-tested without the framework.
 */
class TaxYears
{
    /** @param array<int,array> $years config('tax_rules.years') */
    public function __construct(private array $years)
    {
        if (!$years) {
            throw new InvalidArgumentException('No tax rules configured.');
        }
    }

    public static function fyStartFor(DateTimeImmutable $date): int
    {
        $y = (int) $date->format('Y');

        return ((int) $date->format('n')) >= 4 ? $y : $y - 1;
    }

    public function latestKnown(): int
    {
        return max(array_keys($this->years));
    }

    public function rules(int $start): array
    {
        return $this->years[$start] ?? $this->years[$this->latestKnown()];
    }

    public function info(int $start): array
    {
        $known = isset($this->years[$start]);
        $rules = $this->rules($start);
        $end = $start + 1;
        $two = fn (int $y) => substr((string) $y, -2);
        $newAct = ($rules['act'] ?? '1961') === '2025' || $start >= 2026;

        // Due dates: if the year is unknown, derive them from the pattern of the latest known year
        $due = $known ? $rules['due_dates'] : [
            'ITR-1' => "$end-07-31", 'ITR-2' => "$end-07-31", 'ITR-3' => "$end-08-31",
            'ITR-4' => "$end-08-31", 'audit' => "$end-10-31",
        ];

        return [
            'id' => (string) $start,
            'start' => $start,
            'fy' => "FY $start-" . $two($end),
            'ay' => "AY $end-" . $two($end + 1),
            'label' => $newAct
                ? ['en' => "Tax year $start-" . $two($end), 'hi' => "कर वर्ष $start-" . $two($end)]
                : ['en' => "FY $start-" . $two($end) . " (AY $end-" . $two($end + 1) . ')', 'hi' => "वित्त वर्ष $start-" . $two($end) . " (AY $end-" . $two($end + 1) . ')'],
            'short' => $newAct ? "TY $start-" . $two($end) : "AY $end-" . $two($end + 1),
            'new_act' => $newAct,
            'year_start' => "$start-04-01",
            'year_end' => "$end-03-31",
            'due_dates' => $due,
            'belated_date' => $known ? $rules['belated_date'] : "$end-12-31",
            'revised_date' => $known ? ($rules['revised_date'] ?? "$end-12-31") : "$end-12-31",
            'rules_known' => $known,
        ];
    }

    /** Due date for a given ITR form (audit cases get the audit due date). */
    public function dueDate(int $start, string $itr = 'ITR-1', bool $audit = false): string
    {
        $i = $this->info($start);

        return $audit ? $i['due_dates']['audit'] : ($i['due_dates'][$itr] ?? $i['due_dates']['ITR-1']);
    }

    /** running → open → belated → closed */
    public function status(int $start, ?DateTimeImmutable $today = null, string $itr = 'ITR-1', bool $audit = false): string
    {
        $today = ($today ?? new DateTimeImmutable('today'))->setTime(0, 0);
        $i = $this->info($start);
        $d = fn (string $s) => new DateTimeImmutable($s);
        if ($today <= $d($i['year_end'])) {
            return 'running';
        }
        if ($today <= $d($this->dueDate($start, $itr, $audit))) {
            return 'open';
        }
        if ($today <= $d($i['belated_date'])) {
            return 'belated';
        }

        return 'closed';
    }

    public static function statusText(string $status): array
    {
        return [
            'running' => ['en' => 'Year in progress — estimate & plan', 'hi' => 'वर्ष जारी है — अनुमान व योजना'],
            'open' => ['en' => 'Filing open', 'hi' => 'फाइलिंग खुली है'],
            'belated' => ['en' => 'Belated return (late fee applies)', 'hi' => 'विलंबित रिटर्न (लेट फीस लगेगी)'],
            'closed' => ['en' => 'Closed — only updated return (ITR-U)', 'hi' => 'बंद — केवल अपडेटेड रिटर्न (ITR-U)'],
        ][$status] ?? ['en' => $status, 'hi' => $status];
    }

    /** Years offered to the user: running year and the previous one (newest first). */
    public function available(?DateTimeImmutable $today = null): array
    {
        $today ??= new DateTimeImmutable('today');
        $fy = self::fyStartFor($today);
        $out = [];
        foreach ([$fy, $fy - 1] as $y) {
            $info = $this->info($y);
            $st = $this->status($y, $today);
            $info['status'] = $st;
            $info['status_text'] = self::statusText($st);
            $out[] = $info;
        }

        return $out;
    }

    /** Latest year whose filing window is open/belated, else the running year. */
    public function defaultYear(?DateTimeImmutable $today = null): int
    {
        foreach ($this->available($today) as $y) {
            if (in_array($y['status'], ['open', 'belated'], true)) {
                return $y['start'];
            }
        }

        return self::fyStartFor($today ?? new DateTimeImmutable('today'));
    }
}
