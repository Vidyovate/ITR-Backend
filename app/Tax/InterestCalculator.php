<?php

namespace App\Tax;

use App\Tax\Num as N;
use DateTimeImmutable;

/**
 * Interest u/s 234A (late filing), 234B (advance tax < 90%), 234C (deferment of
 * instalments) and fee u/s 234F (late filing). Month counting: part of a month
 * is a full month; principal in multiples of 100 (rounded down) — as in the
 * department's utility (calcNoOfMonths / Calculate_InterestPayable234B).
 */
class InterestCalculator
{
    /**
     * @param array $in [tax, tds, tcs, advance_payments[[date,amount]], sat_payments[[date,amount]],
     *                   due_date, filing_date, fy_start, presumptive, advance_tax_exempt,
     *                   total_income, gti, basic_exemption]
     */
    public static function compute(array $in, array $R): array
    {
        $I = $R['interest'];
        $rate = $I['rate_per_month'];
        $fy = (int) $in['fy_start'];
        $filing = new DateTimeImmutable($in['filing_date']);
        $due = new DateTimeImmutable($in['due_date']);
        $tax = max(0, (float) $in['tax']);
        $tds = max(0, (float) $in['tds']);
        $tcs = max(0, (float) $in['tcs']);
        $adv = self::payments($in['advance_payments'] ?? [], "$fy-04-01", ($fy + 1) . '-03-31', ($fy + 1) . '-03-15');
        $sat = self::payments($in['sat_payments'] ?? [], ($fy + 1) . '-04-01', null, ($fy + 1) . '-04-01');
        $advTotal = array_sum(array_column($adv, 'amount'));
        $assessed = max(0, $tax - $tds - $tcs);
        $notes = [];

        // ---------- 234C ----------
        $c = ['amount' => 0, 'quarters' => []];
        $advanceApplies = !$in['advance_tax_exempt'] && $assessed >= $I['advance_tax_threshold'];
        if ($advanceApplies) {
            foreach ($I['234c'] as $i => $q) {
                $qDate = new DateTimeImmutable(($q['due'] === '03-15' ? $fy + 1 : $fy) . '-' . $q['due']);
                $paid = array_sum(array_map(fn ($p) => $p['date'] <= $qDate ? $p['amount'] : 0, $adv));
                $isLast = $i === count($I['234c']) - 1;
                if ($in['presumptive'] && !$isLast) {
                    $c['quarters'][] = ['due' => $qDate->format('Y-m-d'), 'required' => 0, 'paid' => N::r($paid), 'shortfall' => 0, 'interest' => 0];
                    continue;   // 44AD/44ADA: single instalment by 15 March
                }
                $required = $assessed * $q['pct'];
                $short = ($paid >= $assessed * $q['safe'] && !$isLast) ? 0 : max(0, $required - $paid);
                $short = N::floorTo($short);
                $int = N::r($short * $rate * $q['months']);
                $c['quarters'][] = ['due' => $qDate->format('Y-m-d'), 'required' => N::r($required), 'paid' => N::r($paid), 'shortfall' => $short, 'interest' => $int];
                $c['amount'] += $int;
            }
            if ($adv && !array_filter($adv, fn ($p) => $p['dated'])) {
                $notes[] = ['en' => 'Advance-tax dates were not given, so payments are assumed on 15 March. Add challan dates for exact 234C interest.', 'hi' => 'एडवांस टैक्स की तारीखें नहीं दी गईं, इसलिए भुगतान 15 मार्च माना गया। सही 234C ब्याज के लिए चालान की तारीखें जोड़ें।'];
            }
        }

        // ---------- 234B ----------
        $b = ['amount' => 0, 'shortfall' => 0, 'months' => 0];
        if ($advanceApplies && $advTotal < $I['234b_paid_ratio'] * $assessed) {
            $short = N::floorTo($assessed - $advTotal);
            $start = new DateTimeImmutable(($fy + 1) . '-04-01');
            $months = self::monthsInclusive($start, $filing);
            $sum = 0;
            $cursor = $start;
            for ($m = 0; $m < $months; $m++) {
                $monthStart = $cursor->modify("+$m month");
                $paidBefore = array_sum(array_map(fn ($p) => $p['date'] < $monthStart ? $p['amount'] : 0, $sat));
                $outstanding = N::floorTo($short - $paidBefore);
                $sum += $outstanding * $rate;
            }
            $b = ['amount' => N::r($sum), 'shortfall' => $short, 'months' => $months];
        }

        // ---------- 234A ----------
        $a = ['amount' => 0, 'principal' => 0, 'months' => 0];
        if ($filing > $due) {
            $satByDue = array_sum(array_map(fn ($p) => $p['date'] <= $due ? $p['amount'] : 0, $sat));
            $principal = N::floorTo($tax - $tds - $tcs - $advTotal - $satByDue);
            if ($principal > 0) {
                $start = $due->modify('+1 day');
                $months = self::monthsInclusive($start, $filing);
                $sum = 0;
                for ($m = 0; $m < $months; $m++) {
                    $monthStart = $start->modify('first day of this month')->modify("+$m month");
                    $paidLater = array_sum(array_map(fn ($p) => ($p['date'] > $due && $p['date'] < $monthStart) ? $p['amount'] : 0, $sat));
                    $sum += N::floorTo($principal - $paidLater) * $rate;
                }
                $a = ['amount' => N::r($sum), 'principal' => $principal, 'months' => $months];
            }
        }

        // ---------- 234F ----------
        $fee = 0;
        if ($filing > $due && (float) $in['gti'] > (float) $in['basic_exemption']) {
            $F = $R['fee_234f'];
            $fee = (float) $in['total_income'] <= $F['small_income_limit'] ? $F['small'] : $F['default'];
        }

        return [
            '234A' => $a,
            '234B' => $b,
            '234C' => $c,
            '234F' => $fee,
            'total_interest' => $a['amount'] + $b['amount'] + $c['amount'],
            'advance_tax_applicable' => $advanceApplies,
            'assessed_tax' => N::r($assessed),
            'advance_paid' => N::r($advTotal),
            'self_assessment_paid' => N::r(array_sum(array_column($sat, 'amount'))),
            'late' => $filing > $due,
            'notes' => $notes,
        ];
    }

    /** Months from $from to $to counting any part month as a full month. */
    public static function monthsInclusive(DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        if ($to < $from) {
            return 0;
        }
        $m = ((int) $to->format('Y') - (int) $from->format('Y')) * 12 + ((int) $to->format('n') - (int) $from->format('n'));

        return $m + 1;
    }

    /** Normalise payments. Undated amounts get $defaultDate. */
    private static function payments(array|float|int|null $list, string $min, ?string $max, string $defaultDate): array
    {
        $out = [];
        foreach ((array) $list as $p) {
            if (!is_array($p)) {
                if (N::pos($p) > 0) {
                    $out[] = ['date' => new DateTimeImmutable($defaultDate), 'amount' => N::pos($p), 'dated' => false];
                }
                continue;
            }
            $amt = N::pos($p['amount'] ?? 0);
            if ($amt <= 0) {
                continue;
            }
            $dated = !empty($p['date']) && strtotime((string) $p['date']) !== false;
            $out[] = ['date' => new DateTimeImmutable($dated ? (string) $p['date'] : $defaultDate), 'amount' => $amt, 'dated' => $dated];
        }

        return $out;
    }
}
