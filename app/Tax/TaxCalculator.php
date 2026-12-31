<?php

namespace App\Tax;

use App\Tax\Num as N;
use DateTimeImmutable;

/**
 * Deterministic tax engine for individuals (old & new regime).
 *
 * Input: plain filing array (see FilingData / Filing::engineData()).
 * Output: full working — every intermediate number the UI, validator,
 * AI CA and return preview need. No Laravel dependency.
 */
class TaxCalculator
{
    private TaxYears $years;

    public function __construct(array $yearsConfig)
    {
        $this->years = new TaxYears($yearsConfig);
    }

    public function years(): TaxYears
    {
        return $this->years;
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /** Age completed on 31 March of the FY (a person born on 1 April is treated as a year older, as per the utility). */
    /** Deductions an HUF cannot claim (they are for individuals only) are dropped before computing. */
    public const HUF_NOT_ALLOWED = ['epf', 'tuitionFees', 'ssy', 'ccc80', 'ccd1', 'ccd1b', 'ccd2', 'cch80', 'e80', 'u80', 'gg80Rent',
        'd80Parents', 'd80PreventiveParents', 'parentsSenior', 'eea80', 'eeb80'];

    public static function hufDeductions(array $d): array
    {
        foreach (self::HUF_NOT_ALLOWED as $k) {
            unset($d[$k]);
        }

        return $d;
    }

    public static function ageOnFyEnd(?string $dob, string $yearEnd): int
    {
        if (!$dob || strtotime($dob) === false) {
            return 30;
        }
        $d = new DateTimeImmutable($dob);
        $end = (new DateTimeImmutable($yearEnd))->modify('+1 day');

        return (int) $d->diff($end)->y;
    }

    public static function residency(array $personal): string
    {
        $r = strtolower((string) ($personal['residency'] ?? 'resident'));

        return in_array($r, ['resident', 'rnor', 'nri'], true) ? $r : 'resident';
    }

    private static function slabs(array $R, string $regime, int $age, bool $resident): array
    {
        if ($regime === 'new') {
            return $R['slabs']['new'];
        }
        $basic = $R['old_basic_exemption']['normal'];
        if ($resident && $age >= $R['super_senior_age']) {
            $basic = $R['old_basic_exemption']['super_senior'];
        } elseif ($resident && $age >= $R['senior_age']) {
            $basic = $R['old_basic_exemption']['senior'];
        }
        $out = [[$basic, 0.0]];
        foreach (array_slice($R['slabs']['old'], 1) as $s) {
            if ($s[0] === null || $s[0] > $basic) {
                $out[] = $s;
            }
        }

        return $out;
    }

    /** Slab tax with row-wise working. */
    public static function slabTax(float $income, array $slabs): array
    {
        $tax = 0.0;
        $prev = 0.0;
        $rows = [];
        foreach ($slabs as [$limit, $rate]) {
            if ($income <= $prev) {
                break;
            }
            $upper = $limit === null ? $income : min($income, (float) $limit);
            $part = $upper - $prev;
            $t = $part * $rate;
            $rows[] = ['from' => N::r($prev), 'to' => $limit, 'rate' => $rate, 'amount' => N::r($part), 'tax' => N::r($t)];
            $tax += $t;
            if ($limit === null) {
                break;
            }
            $prev = (float) $limit;
        }

        return ['tax' => $tax, 'rows' => $rows];
    }

    // ---------------------------------------------------------------------
    // Main computation
    // ---------------------------------------------------------------------

    public function compute(array $f, string $regime, array $opt = []): array
    {
        $regime = $regime === 'old' ? 'old' : 'new';
        $isNew = $regime === 'new';
        $fy = (int) ($f['tax_year'] ?? $this->years->defaultYear());
        $Y = $this->years->info($fy);
        $R = $this->years->rules($fy);
        $p = (array) ($f['personal'] ?? []);
        $inc = (array) ($f['income'] ?? []);
        $answers = (array) ($f['answers'] ?? []);
        // HUF: same slabs as an individual below 60, but no salary, no 87A rebate and no individual-only deductions
        $huf = ($f['kind'] ?? 'individual') === 'huf';
        $age = $huf ? 0 : self::ageOnFyEnd($p['dob'] ?? null, $Y['year_end']);
        $residency = self::residency($p);
        $resident = $residency !== 'nri';           // RNOR is resident for slabs / rebate
        $notes = [];

        // ---------------- Salary ----------------
        $s = $huf ? [] : (array) ($inc['salary'] ?? []);
        $hasSalary = !$huf && (!empty($answers['salary']) || N::pos($s['gross'] ?? 0) > 0);
        $gross = N::pos($s['gross'] ?? 0);
        $perq = N::pos($s['perquisites'] ?? 0);
        $basic = N::pos($s['basic'] ?? 0);
        $hra = $isNew ? 0 : self::hraExempt($s, $R);
        $otherExempt = $isNew ? 0 : N::pos($s['otherExemptAllowances'] ?? 0);
        $exempt10 = min($gross, $hra + $otherExempt);
        $netSalary = max(0, $gross - $exempt10);
        $std = $netSalary > 0 ? min($netSalary, $R['standard_deduction'][$regime]) : 0;
        $pt = $isNew ? 0 : min(N::pos($s['profTax'] ?? 0), $R['professional_tax_max']);
        $ent = $isNew ? 0 : min(N::pos($s['entertainmentAllowance'] ?? 0), $R['entertainment_allowance_max']);
        $salaryIncome = max(0, $netSalary - $std - $pt - $ent);
        $salaryBase80ccd = $basic > 0 ? $basic : max(0, $gross - $perq);

        // ---------------- House property ----------------
        $hp = $this->houseProperty($inc, $R, $isNew);

        // ---------------- Other sources ----------------
        $os = (array) ($inc['otherSources'] ?? []);
        $custom = array_sum(array_map(fn ($c) => N::n($c['amount'] ?? 0), array_filter((array) ($inc['custom'] ?? []), 'is_array')));
        $famPension = N::pos($os['familyPension'] ?? 0);
        $famDed = $famPension > 0 ? min(N::r($famPension / 3), $R['family_pension_deduction'][$regime]) : 0;
        $osNormal = N::pos($os['savings'] ?? 0) + N::pos($os['fd'] ?? 0) + N::pos($os['dividend'] ?? 0)
            + N::pos($os['other'] ?? 0) + max(0, $famPension - $famDed) + max(0, $custom);
        $winnings = N::pos($os['winnings'] ?? 0);
        $agri = N::pos($os['agricultural'] ?? ($inc['agriculturalIncome'] ?? 0));

        // ---------------- Capital gains ----------------
        $cg = (array) ($inc['capitalGains'] ?? []);
        $stcg111A = N::n($cg['stcg111A'] ?? 0);
        $ltcg112A = N::n($cg['ltcg112A'] ?? 0);
        $ltcg112 = N::n($cg['ltcgOther'] ?? 0);
        $stcgSlab = N::n($cg['stcgOther'] ?? 0) + N::n($cg['other'] ?? 0);   // 'other' = prototype field
        $vda = N::n($cg['vda'] ?? 0);
        $cgLoss = 0;
        foreach (['stcg111A', 'ltcg112A', 'ltcg112', 'stcgSlab', 'vda'] as $k) {
            if ($$k < 0) {
                $cgLoss += -$$k;
                $$k = 0;   // capital losses never reduce other heads; carried forward (ITR-2/3)
            }
        }
        if ($cgLoss > 0) {
            $notes[] = ['en' => 'Capital loss is not set off against other heads; it is carried forward (use ITR-2/3 schedule CFL).', 'hi' => 'कैपिटल लॉस दूसरी आय से नहीं घटता; इसे आगे ले जाया जाता है (ITR-2/3 शेड्यूल CFL)।'];
        }

        // ---------------- Business / profession ----------------
        $mode = $answers['business'] ?? (isset($inc['business']) ? 'presumptive' : 'none');
        $biz = BusinessCalculator::compute($inc['business'] ?? null, $mode, $R);
        $bizLoss = -min(0, (float) $biz['net']);

        // ---------------- Set-off (CYLA) ----------------
        // HP loss: old regime ≤ 2 L against any head; new regime — no set-off (carried forward).
        $hpSetoff = $hp['income'];
        $hpLossCf = 0;
        if ($hpSetoff < 0) {
            if ($isNew) {
                $hpLossCf = -$hpSetoff;
                $hpSetoff = 0;
            } else {
                $cap = $R['house_property']['loss_setoff_cap'];
                if (-$hpSetoff > $cap) {
                    $hpLossCf = -$hpSetoff - $cap;
                    $hpSetoff = -$cap;
                }
            }
        }
        // Business loss: set off against every head except salary (and not against winnings / VDA).
        $bizLossLeft = $bizLoss;
        $absorb = function (float &$income) use (&$bizLossLeft) {
            if ($bizLossLeft <= 0 || $income <= 0) {
                return;
            }
            $use = min($income, $bizLossLeft);
            $income -= $use;
            $bizLossLeft -= $use;
        };
        $hpPos = max(0, $hpSetoff);
        $absorb($hpPos);
        $absorb($osNormal);
        $absorb($stcgSlab);
        $absorb($stcg111A);
        $absorb($ltcg112);
        $absorb($ltcg112A);
        $hpAfter = $hpSetoff < 0 ? $hpSetoff : $hpPos;

        $normalGross = $salaryIncome + $hpAfter + $osNormal + $stcgSlab + $biz['total'];
        // HP loss larger than other slab income → absorb from special-rate gains
        if ($normalGross < 0) {
            $left = -$normalGross;
            foreach (['stcg111A', 'ltcg112', 'ltcg112A'] as $k) {
                $use = min($$k, $left);
                $$k -= $use;
                $left -= $use;
            }
            $hpLossCf += $left;
            $normalGross = 0;
        }

        $special = ['stcg_111a' => $stcg111A, 'ltcg_112a' => $ltcg112A, 'ltcg_112' => $ltcg112, 'winnings' => $winnings, 'vda' => $vda];
        $specialTotal = array_sum($special);
        $gti = $normalGross + $specialTotal;

        // ---------------- Deductions (Chapter VI-A) ----------------
        $dedIn = (array) ($f['deductions'] ?? []);
        if ($huf) {
            $dedIn = self::hufDeductions($dedIn);
        }
        $ded = DeductionCalculator::compute($dedIn, [
            'age' => $age, 'resident' => $resident, 'regime' => $regime,
            'gti_normal' => $normalGross, 'salary_base_80ccd' => $salaryBase80ccd, 'has_salary' => $hasSalary && $gross > 0,
            'employer_category' => $p['employer_category'] ?? ($s['employerCategory'] ?? 'private'),
            'savings_interest' => N::pos($os['savings'] ?? 0), 'other_interest' => N::pos($os['fd'] ?? 0),
            'hra_received' => N::pos($s['hraReceived'] ?? 0), 'rent_paid' => N::pos($s['rentPaid'] ?? 0),
        ], $R);
        $deductions = min($ded['total'], $normalGross);

        // ---------------- Total income (sec 288A) ----------------
        $normalTaxableRaw = max(0, $normalGross - $deductions);
        $totalIncome = N::nearest($normalTaxableRaw + $specialTotal, $R['total_income_rounding']);
        $normalTaxable = max(0, $totalIncome - $specialTotal);

        // ---------------- Tax on normal income (+ agricultural partial integration) ----------------
        $slabs = self::slabs($R, $regime, $age, $resident);
        $basicLimit = (float) $slabs[0][0];
        $agriIntegrated = $agri > $R['itr_limits']['agri_max'] && $normalTaxable > $basicLimit;
        if ($agriIntegrated) {
            $a = self::slabTax($normalTaxable + $agri, $slabs);
            $b = self::slabTax($basicLimit + $agri, $slabs);
            $normalTax = max(0, $a['tax'] - $b['tax']);
            $rows = self::slabTax($normalTaxable, $slabs)['rows'];
        } else {
            $st = self::slabTax($normalTaxable, $slabs);
            $normalTax = $st['tax'];
            $rows = $st['rows'];
        }

        // ---------------- Special-rate income ----------------
        $sp = $this->specialTax($special, $R, $resident, max(0, $basicLimit - $normalTaxable));
        $specialTax = $sp['tax'];

        // ---------------- Rebate 87A (resident individuals) ----------------
        $rebate = 0.0;
        $RB = $R['rebate_87a'][$regime];
        if ($resident && !$huf) {
            if ($isNew) {
                if ($totalIncome <= $RB['limit']) {
                    $rebate = min($normalTax, $RB['max']);
                } elseif ($RB['marginal_relief'] && ($normalTax + $specialTax) > ($totalIncome - $RB['limit'])) {
                    $rebate = min($normalTax, ($normalTax + $specialTax) - ($totalIncome - $RB['limit']));
                }
            } elseif ($totalIncome <= $RB['limit']) {
                // old regime: rebate also against 111A tax, but never against 112A
                $eligible = $normalTax + $sp['by_type']['stcg_111a']['tax'] + $sp['by_type']['winnings']['tax'] + $sp['by_type']['ltcg_112']['tax'];
                $rebate = min($eligible, $RB['max']);
            }
        }
        $rebate = max(0, $rebate);
        $taxAfterRebate = max(0, $normalTax + $specialTax - $rebate);

        // ---------------- Surcharge (+ marginal relief) ----------------
        $sur = $this->surcharge($totalIncome, $normalTax - min($rebate, $normalTax), $sp, $regime, $R, $slabs, $basicLimit, $normalTaxable, $resident, $special);
        $surcharge = $sur['surcharge'];

        // ---------------- Cess ----------------
        $cess = N::r(($taxAfterRebate + $surcharge) * $R['cess']);
        $grossLiability = N::r($taxAfterRebate + $surcharge + $cess);
        $relief = min($grossLiability, N::pos($inc['relief89'] ?? 0));
        $netLiability = $grossLiability - $relief;

        // ---------------- Taxes paid ----------------
        $tp = (array) ($inc['taxesPaid'] ?? []);
        $tds = N::pos($tp['tdsSalary'] ?? 0) + N::pos($tp['tdsOther'] ?? 0);
        $tcs = N::pos($tp['tcs'] ?? 0);
        $advList = !empty($tp['advanceTaxPayments']) ? $tp['advanceTaxPayments'] : (N::pos($tp['advanceTax'] ?? 0) > 0 ? [['amount' => N::pos($tp['advanceTax'])]] : []);
        $satList = !empty($tp['selfAssessmentPayments']) ? $tp['selfAssessmentPayments'] : (N::pos($tp['selfAssessment'] ?? 0) > 0 ? [['amount' => N::pos($tp['selfAssessment']), 'date' => $tp['selfAssessmentDate'] ?? null]] : []);
        $advance = array_sum(array_map(fn ($x) => N::pos(is_array($x) ? ($x['amount'] ?? 0) : $x), $advList));
        $sa = array_sum(array_map(fn ($x) => N::pos(is_array($x) ? ($x['amount'] ?? 0) : $x), $satList));
        $paid = $tds + $tcs + $advance + $sa;

        // ---------------- Interest 234A/B/C + fee 234F ----------------
        $checks = BusinessCalculator::checks($inc['business'] ?? null, $mode, $R, $totalIncome, $basicLimit);
        $audit = (bool) ($checks['audit']['required'] ?? false);
        $itr = $opt['itr'] ?? ($f['itr_form'] ?? 'ITR-1');
        $dueDate = $this->years->dueDate($fy, $itr, $audit);
        $filingDate = $opt['filing_date'] ?? ($f['filing_date'] ?? (new DateTimeImmutable('today'))->format('Y-m-d'));
        if ($filingDate < $Y['year_end']) {
            $filingDate = (new DateTimeImmutable($Y['year_end']))->modify('+1 day')->format('Y-m-d'); // estimate for running year
        }
        $presumptive = $mode === 'presumptive' && ($biz['ad_income'] + $biz['ada_income']) > 0;
        $interest = InterestCalculator::compute([
            'tax' => $netLiability, 'tds' => $tds, 'tcs' => $tcs,
            'advance_payments' => $advList, 'sat_payments' => $satList,
            'due_date' => $dueDate, 'filing_date' => $filingDate, 'fy_start' => $fy,
            'presumptive' => $presumptive,
            'advance_tax_exempt' => $resident && $age >= $R['senior_age'] && (float) $biz['total'] <= 0 && $mode !== 'regular' && $mode !== 'presumptive',
            'total_income' => $totalIncome, 'gti' => $gti, 'basic_exemption' => $basicLimit,
        ], $R);
        $fee = (int) $interest['234F'];
        $totalLiability = $netLiability + $interest['total_interest'] + $fee;
        $balanceRaw = $totalLiability - $paid;
        $balance = N::nearest($balanceRaw, $R['refund_or_payable_rounding']);

        return [
            'regime' => $regime,
            'tax_year' => $fy,
            'year' => ['label' => $Y['label'], 'fy' => $Y['fy'], 'ay' => $Y['ay'], 'rules_known' => $Y['rules_known']],
            'age' => $age,
            'residency' => $residency,
            'salary' => [
                'gross' => N::r($gross), 'hra_exempt' => N::r($hra), 'other_exempt' => N::r($otherExempt),
                'exempt_10' => N::r($exempt10), 'net_salary' => N::r($netSalary),
                'standard_deduction' => N::r($std), 'professional_tax' => N::r($pt), 'entertainment' => N::r($ent),
                'income' => N::r($salaryIncome),
            ],
            'house_property' => $hp + ['setoff_income' => N::r($hpAfter), 'loss_carried_forward' => N::r($hpLossCf)],
            'other_sources' => [
                'savings' => N::r(N::pos($os['savings'] ?? 0)), 'fd' => N::r(N::pos($os['fd'] ?? 0)),
                'dividend' => N::r(N::pos($os['dividend'] ?? 0)), 'family_pension' => N::r($famPension),
                'family_pension_deduction' => N::r($famDed), 'other' => N::r(N::pos($os['other'] ?? 0)),
                'custom' => N::r($custom), 'winnings' => N::r($winnings), 'agricultural' => N::r($agri),
                'income' => N::r($osNormal),
            ],
            'capital_gains' => [
                'stcg_111a' => N::r($stcg111A), 'ltcg_112a' => N::r($ltcg112A), 'ltcg_112' => N::r($ltcg112),
                'stcg_slab' => N::r($stcgSlab), 'vda' => N::r($vda), 'loss_carried_forward' => N::r($cgLoss),
                'ltcg_112a_exempt' => N::r(min($ltcg112A, $R['ltcg_112a_exemption'])),
            ],
            'business' => $biz + ['loss_carried_forward' => N::r($bizLossLeft), 'checks' => $checks, 'audit_required' => $audit],
            'gross_total_income' => N::r($gti),
            'normal_income' => N::r($normalGross),
            'special_income' => N::r($specialTotal),
            'deductions' => N::r($deductions),
            'deduction_detail' => $ded,
            'total_income' => $totalIncome,
            'normal_taxable' => N::r($normalTaxable),
            'basic_exemption' => N::r($basicLimit),
            'slab_rows' => $rows,
            'agri_integrated' => $agriIntegrated,
            'normal_tax' => N::r($normalTax),
            'special_tax' => N::r($specialTax),
            'special_detail' => $sp,
            'tax_before_rebate' => N::r($normalTax + $specialTax),
            'rebate_87a' => N::r($rebate),
            'tax_after_rebate' => N::r($taxAfterRebate),
            'surcharge' => N::r($surcharge),
            'surcharge_rate' => $sur['rate'],
            'surcharge_marginal_relief' => N::r($sur['marginal_relief']),
            'cess' => $cess,
            'gross_tax_liability' => $grossLiability,
            'relief_89' => N::r($relief),
            'net_tax_liability' => N::r($netLiability),
            'interest' => $interest,
            'fee_234f' => $fee,
            'total_tax_and_interest' => N::r($totalLiability),
            // aliases for the prototype UI
            'totalTax' => N::r($netLiability),
            'taxes_paid' => ['tds' => N::r($tds), 'tcs' => N::r($tcs), 'advance_tax' => N::r($advance), 'self_assessment' => N::r($sa), 'total' => N::r($paid)],
            'balance' => $balance,
            'payable' => max(0, $balance),
            'refund' => max(0, -$balance),
            'due_date' => $dueDate,
            'assumed_filing_date' => $filingDate,
            'notes' => array_merge($notes, $interest['notes']),
        ];
    }

    public function compare(array $f, array $opt = []): array
    {
        $new = $this->compute($f, 'new', $opt);
        $old = $this->compute($f, 'old', $opt);
        $best = $new['net_tax_liability'] <= $old['net_tax_liability'] ? 'new' : 'old';

        return [
            'new' => $new,
            'old' => $old,
            'best' => $best,
            'saving' => abs($new['net_tax_liability'] - $old['net_tax_liability']),
        ];
    }

    // ---------------------------------------------------------------------
    // Heads
    // ---------------------------------------------------------------------

    /** HRA exemption u/s 10(13A): least of HRA received, rent − 10% salary, 50%/40% salary. */
    public static function hraExempt(array $s, array $R): float
    {
        $rent = N::pos($s['rentPaid'] ?? 0);
        $basic = N::pos($s['basic'] ?? 0);
        $hra = N::pos($s['hraReceived'] ?? 0);
        if (!$rent || !$hra) {
            return 0;
        }
        $metro = !empty($s['metro']) || in_array(strtolower(trim((string) ($s['city'] ?? ''))), $R['hra']['metro_cities'], true);
        $pct = $metro ? $R['hra']['metro_rate'] : $R['hra']['non_metro_rate'];

        return max(0, min($hra, $rent - $R['hra']['rent_excess_rate'] * $basic, $pct * $basic));
    }

    /** Normalise the single prototype object and/or a list of properties. */
    public static function properties(array $inc): array
    {
        $list = array_values(array_filter((array) ($inc['houseProperties'] ?? []), 'is_array'));
        if (!$list && !empty($inc['houseProperty']) && is_array($inc['houseProperty']) && ($inc['houseProperty']['type'] ?? 'none') !== 'none') {
            $list = [$inc['houseProperty']];
        }

        return array_values(array_filter($list, fn ($h) => ($h['type'] ?? 'none') !== 'none'));
    }

    private function houseProperty(array $inc, array $R, bool $isNew): array
    {
        $H = $R['house_property'];
        $props = self::properties($inc);
        $rows = [];
        $selfInterest = 0.0;
        $total = 0.0;
        foreach ($props as $i => $h) {
            $type = in_array($h['type'] ?? 'self', ['self', 'let', 'deemed'], true) ? $h['type'] : 'self';
            $share = isset($h['ownershipShare']) ? max(0, min(100, N::n($h['ownershipShare']))) / 100 : 1;
            $interest = N::pos($h['interest'] ?? 0) + N::pos($h['preConstructionInterest'] ?? 0);
            if ($type === 'self') {
                $selfInterest += $interest * $share;
                $rows[] = ['index' => $i, 'type' => 'self', 'gross_rent' => 0, 'municipal_tax' => 0, 'nav' => 0, 'standard_deduction' => 0, 'interest' => N::r($interest * $share), 'income' => 0, 'share' => $share];
                continue;
            }
            $gav = N::pos($h['rent'] ?? 0) - N::pos($h['unrealisedRent'] ?? 0);
            $nav = max(0, $gav - N::pos($h['municipalTax'] ?? 0)) * $share;
            $std = N::r($H['standard_deduction_rate'] * $nav);
            $arrears = N::pos($h['arrearsRent'] ?? 0) * (1 - $H['standard_deduction_rate']);
            $income = $nav - $std - $interest * $share + $arrears;
            $total += $income;
            $rows[] = ['index' => $i, 'type' => $type, 'gross_rent' => N::r($gav), 'municipal_tax' => N::r(N::pos($h['municipalTax'] ?? 0)), 'nav' => N::r($nav), 'standard_deduction' => $std, 'interest' => N::r($interest * $share), 'arrears' => N::r($arrears), 'income' => N::r($income), 'share' => $share];
        }
        // Self-occupied: new regime → nil; old regime → interest capped at 2 L (aggregate)
        $selfAllowed = $isNew ? 0 : min($selfInterest, $H['self_occupied_interest_cap']);
        $total -= $selfAllowed;
        foreach ($rows as &$r) {
            if ($r['type'] === 'self') {
                $r['income'] = $selfInterest > 0 ? -N::r($selfAllowed * ($r['interest'] / $selfInterest)) : 0;
            }
        }
        unset($r);

        return [
            'count' => count($props),
            'self_occupied_count' => count(array_filter($rows, fn ($r) => $r['type'] === 'self')),
            'properties' => $rows,
            'self_occupied_interest_allowed' => N::r($selfAllowed),
            'income' => N::r($total),
        ];
    }

    /** Tax on special-rate income, using unused basic exemption (residents) in order 111A → 112A → 112. */
    private function specialTax(array $special, array $R, bool $resident, float $unused): array
    {
        $rates = $R['special_rates'];
        $unused = $resident ? $unused : 0;
        $by = [];
        $tax = 0.0;

        $take = function (float $amt) use (&$unused) {
            $use = min($amt, $unused);
            $unused -= $use;

            return $amt - $use;
        };
        $stcg = $take($special['stcg_111a']);
        $ltcgExempt = min($special['ltcg_112a'], $R['ltcg_112a_exemption']);
        $ltcgA = $take(max(0, $special['ltcg_112a'] - $ltcgExempt));
        $ltcgB = $take($special['ltcg_112']);

        $map = [
            'stcg_111a' => [$special['stcg_111a'], $stcg, $rates['stcg_111a']],
            'ltcg_112a' => [$special['ltcg_112a'], $ltcgA, $rates['ltcg_112a']],
            'ltcg_112' => [$special['ltcg_112'], $ltcgB, $rates['ltcg_112']],
            'winnings' => [$special['winnings'], $special['winnings'], $rates['winnings']],
            'vda' => [$special['vda'], $special['vda'], $rates['vda']],
        ];
        foreach ($map as $k => [$income, $taxable, $rate]) {
            $t = $taxable * $rate;
            $by[$k] = ['income' => N::r($income), 'taxable' => N::r($taxable), 'rate' => $rate, 'tax' => $t];
            $tax += $t;
        }

        return ['tax' => $tax, 'by_type' => $by, 'ltcg_112a_exempt' => N::r($ltcgExempt)];
    }

    /**
     * Surcharge with the 15% cap on 111A/112A/112 tax, new-regime cap of 25%,
     * and marginal relief at every threshold.
     */
    private function surcharge(float $ti, float $normalTaxAfterRebate, array $sp, string $regime, array $R, array $slabs, float $basicLimit, float $normalTaxable, bool $resident, array $special): array
    {
        $rateFor = function (float $income) use ($R, $regime) {
            $rate = 0.0;
            foreach ($R['surcharge'] as [$th, $r]) {
                if ($income > $th) {
                    $rate = $r;
                }
            }

            return $regime === 'new' ? min($rate, $R['surcharge_max_new_regime']) : $rate;
        };
        $rate = $rateFor($ti);
        if ($rate <= 0) {
            return ['surcharge' => 0.0, 'rate' => 0.0, 'marginal_relief' => 0.0];
        }
        $capSpecial = $R['surcharge_max_special_income'];
        $cgTax = $sp['by_type']['stcg_111a']['tax'] + $sp['by_type']['ltcg_112a']['tax'] + $sp['by_type']['ltcg_112']['tax'];
        $otherSpecial = $sp['by_type']['winnings']['tax'] + $sp['by_type']['vda']['tax'];
        $calc = fn (float $normal, float $cg, float $oth, float $r) => ($normal + $oth) * $r + $cg * min($r, $capSpecial);
        $surcharge = $calc(max(0, $normalTaxAfterRebate), $cgTax, $otherSpecial, $rate);

        // Marginal relief: tax + surcharge may not exceed (tax + surcharge at the threshold) + (income − threshold)
        $threshold = 0.0;
        foreach ($R['surcharge'] as [$th, $r]) {
            if ($ti > $th) {
                $threshold = (float) $th;
            }
        }
        $excess = $ti - $threshold;
        // Tax at threshold: reduce normal income first, then special-rate income
        $reduceNormal = min($excess, $normalTaxable);
        $normalAt = self::slabTax($normalTaxable - $reduceNormal, $slabs)['tax'];
        $left = $excess - $reduceNormal;
        $specAt = $special;
        foreach (['ltcg_112a', 'ltcg_112', 'stcg_111a', 'vda', 'winnings'] as $k) {
            $use = min($specAt[$k], $left);
            $specAt[$k] -= $use;
            $left -= $use;
        }
        $spAt = $this->specialTax($specAt, $R, $resident, max(0, $basicLimit - ($normalTaxable - $reduceNormal)));
        $rateAt = $rateFor($threshold);
        $cgAt = $spAt['by_type']['stcg_111a']['tax'] + $spAt['by_type']['ltcg_112a']['tax'] + $spAt['by_type']['ltcg_112']['tax'];
        $othAt = $spAt['by_type']['winnings']['tax'] + $spAt['by_type']['vda']['tax'];
        $taxAt = $normalAt + $spAt['tax'] + $calc($normalAt, $cgAt, $othAt, $rateAt);
        $taxNow = $normalTaxAfterRebate + $sp['tax'] + $surcharge;
        $mr = max(0, $taxNow - ($taxAt + $excess));
        $mr = min($mr, $surcharge);

        return ['surcharge' => N::r($surcharge - $mr), 'rate' => $rate, 'marginal_relief' => $mr];
    }
}
