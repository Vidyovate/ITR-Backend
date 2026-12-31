<?php

namespace App\Tax\Corporate;

use App\Tax\InterestCalculator;
use App\Tax\Num as N;

/**
 * Tax engine for companies (ITR-6) and firms / LLPs (ITR-5). Pure PHP, no Laravel.
 *
 * Order of work (as in the department's utility):
 *   Schedule BP (business income from the audited P&L) → DPM/DOA (depreciation) →
 *   other heads (HP, CG, OS) → CYLA / BFLA (set-off) → Chapter VI-A → Part B-TI →
 *   Part B-TTI (normal tax, special rates, surcharge with marginal relief, cess) →
 *   MAT 115JB + MAT credit (companies) / AMT 115JC + credit (firms) →
 *   interest 234A/B/C + fee 234F → taxes paid → refund / payable.
 */
class CorporateCalculator
{
    /**
     * @param array $b    filing.business (see CorporateDefaults::empty())
     * @param array $R    config('corporate_tax_rules.years.<fy>')
     * @param array $IR   config('tax_rules.years.<fy>') — interest and 234F rules (same for every person)
     * @param array $ctx  ['kind' => company|firm, 'fy_start' => 2025, 'due_date' => 'Y-m-d', 'filing_date' => 'Y-m-d', 'regime' => override]
     */
    public static function compute(array $b, array $R, array $IR, array $ctx): array
    {
        $kind = in_array($ctx['kind'] ?? '', self::KINDS, true) ? $ctx['kind'] : 'company';
        $p = (array) ($b['profile'] ?? []);
        $person = self::isPerson($kind);
        if ($kind === 'company') {
            $regime = (string) ($ctx['regime'] ?? ($p['regime'] ?? 'normal'));
            if (!in_array($regime, ['normal', '115BA', '115BAA', '115BAB'], true)) {
                $regime = 'normal';
            }
        } elseif ($person) {
            // AOP / BOI / AJP / trust: new regime (115BAC) unless the old one is opted for
            $regime = (string) ($ctx['regime'] ?? ($p['regime'] ?? 'new')) === 'old' ? 'old' : 'new';
        } else {
            $regime = 'normal';
        }
        // "new regime" here = a concessional regime that takes away additional depreciation, MAT / AMT and most deductions
        $newRegime = $kind === 'company' ? $regime !== 'normal' : ($person && $regime === 'new');
        $domestic = ($p['domestic'] ?? true) !== false;
        $fy = (int) $ctx['fy_start'];
        $ay = $fy + 1;
        $late = ($ctx['filing_date'] ?? '') > ($ctx['due_date'] ?? '9999');
        $notes = [];

        // ---------------- depreciation ----------------
        $dep = Depreciation::compute((array) ($b['depreciation']['blocks'] ?? []), $R, $newRegime, !empty($p['manufacturing']));

        // ---------------- Schedule BP ----------------
        $bp = self::businessIncome($b, $R, $kind, $dep, $newRegime);

        // ---------------- other heads ----------------
        $hp = self::houseProperty((array) ($b['other']['hp'] ?? []), $R);
        $o = (array) ($b['other'] ?? []);
        $cg = [
            'stcg111A' => N::n($o['cg']['stcg111A'] ?? 0),
            'ltcg112A' => N::n($o['cg']['ltcg112A'] ?? 0),
            'ltcgOther' => N::n($o['cg']['ltcgOther'] ?? 0),
            'stcgOther' => N::n($o['cg']['stcgOther'] ?? 0) + $dep['stcg_50'],
            'vda' => N::pos($o['cg']['vda'] ?? 0),
        ];
        $os = [
            'interest' => N::pos($o['os']['interest'] ?? 0),
            'dividend' => N::pos($o['os']['dividend'] ?? 0),
            'other' => N::n($o['os']['other'] ?? 0),
            'winnings' => N::pos($o['os']['winnings'] ?? 0),
        ];
        $osNormal = $os['interest'] + $os['dividend'] + $os['other'];

        // ---------------- set-off (CYLA / BFLA / CFL) ----------------
        $so = self::setOff($bp['income'], $hp['income'], $cg, $osNormal, (array) ($b['losses'] ?? []), $R, $ay, $late);
        $heads = $so['heads'];
        $special = [
            'stcg111A' => $heads['stcg111A'], 'ltcg112A' => $heads['ltcg112A'], 'ltcgOther' => $heads['ltcgOther'],
            'winnings' => $os['winnings'], 'vda' => $cg['vda'],
        ];
        $gti = max(0, $heads['business'] + $heads['hp'] + $heads['stcgOther'] + $heads['os'] + array_sum($special));
        $specialTotal = array_sum($special);

        // ---------------- Chapter VI-A ----------------
        $ded = self::deductions((array) ($b['deductions'] ?? []), $R, $kind, $newRegime, $gti, $specialTotal, $heads['business'], $os['dividend']);
        $ti = N::nearest(max(0, $gti - $ded['total']), 10);              // 288A

        // ---------------- normal tax ----------------
        $taxBase = self::normalTax($kind, $regime, $domestic, $p, $R, $ti, $special, false, $IR);
        $sur = $person
            ? self::personSurcharge($regime, $p, $R, $ti, $taxBase, fn (float $inc) => self::normalTax($kind, $regime, $domestic, $p, $R, $inc, $special, true, $IR))
            : self::surcharge($kind, $regime, $domestic, $R, $ti, $taxBase['tax'], fn (float $inc) => self::normalTax($kind, $regime, $domestic, $p, $R, $inc, $special, true)['tax']);
        $cess = N::r(($taxBase['tax'] + $sur['amount']) * $R['cess']);
        $normalTotal = $taxBase['tax'] + $sur['amount'] + $cess;

        // ---------------- MAT (company) / AMT (firm) ----------------
        $alt = $kind === 'company'
            ? self::mat($b, $R, $domestic, $newRegime, $normalTotal, $ay)
            : self::amt($b, $R, $ti, $ded, $normalTotal, $ay, $kind, $newRegime);
        $liability = max($normalTotal, $alt['total']);
        $creditUsed = $alt['credit_used'];
        $finalTax = max(0, $liability - $creditUsed);

        // ---------------- taxes paid, interest, fee ----------------
        $t = (array) ($b['taxes'] ?? []);
        $adv = array_values(array_filter((array) ($t['advance'] ?? []), fn ($x) => N::pos($x['amount'] ?? 0) > 0));
        $sat = array_values(array_filter((array) ($t['selfAssessment'] ?? []), fn ($x) => N::pos($x['amount'] ?? 0) > 0));
        $tds = N::pos($t['tds'] ?? 0);
        $tcs = N::pos($t['tcs'] ?? 0);
        $interest = InterestCalculator::compute([
            'tax' => $finalTax, 'tds' => $tds, 'tcs' => $tcs,
            'advance_payments' => $adv, 'sat_payments' => $sat,
            'due_date' => $ctx['due_date'], 'filing_date' => $ctx['filing_date'], 'fy_start' => $fy,
            'presumptive' => false, 'advance_tax_exempt' => false,
            'total_income' => $ti, 'gti' => $gti, 'basic_exemption' => 0,
        ], $IR);
        $advTotal = array_sum(array_map(fn ($x) => N::pos($x['amount'] ?? 0), $adv));
        $satTotal = array_sum(array_map(fn ($x) => N::pos($x['amount'] ?? 0), $sat));
        $paid = $tds + $tcs + $advTotal + $satTotal;
        $due = $finalTax + $interest['total_interest'] + $interest['234F'];
        $balance = $due - $paid;

        return [
            'kind' => $kind,
            'regime' => $regime,
            'domestic' => $domestic,
            'depreciation' => $dep,
            'business' => $bp,
            'house_property' => $hp,
            'capital_gains' => $cg,
            'other_sources' => $os + ['normal_total' => N::r($osNormal)],
            'set_off' => $so,
            'gross_total_income' => N::r($gti),
            'special_income' => array_map(fn ($v) => N::r($v), $special),
            'deductions' => $ded,
            'total_income' => $ti,
            'normal' => [
                'income_at_normal_rate' => $taxBase['normal_income'],
                'rate' => $taxBase['rate'],
                'tax_normal' => $taxBase['tax_normal'],
                'tax_special' => $taxBase['tax_special'],
                'special_detail' => $taxBase['special_detail'],
                'mmr' => $taxBase['mmr'],
                'tax' => $taxBase['tax'],
                'surcharge' => $sur['amount'],
                'surcharge_rate' => $sur['rate'],
                'marginal_relief' => $sur['marginal_relief'],
                'cess' => $cess,
                'total' => N::r($normalTotal),
            ],
            'alternate' => $alt,                                 // MAT (company) or AMT (firm)
            'tax_liability' => N::r($liability),
            'credit_used' => N::r($creditUsed),
            'net_tax_liability' => N::r($finalTax),
            'interest' => $interest,
            'fee_234f' => $interest['234F'],
            'taxes_paid' => ['tds' => N::r($tds), 'tcs' => N::r($tcs), 'advance' => N::r($advTotal), 'self_assessment' => N::r($satTotal), 'total' => N::r($paid)],
            'balance' => N::r($balance),
            'payable' => $balance > 0 ? N::nearest($balance, 10) : 0,     // 288B
            'refund' => $balance < 0 ? N::nearest(-$balance, 10) : 0,
            'late' => $late,
            'notes' => $notes,
        ];
    }

    // =====================================================================
    // Schedule BP
    // =====================================================================
    public static function businessIncome(array $b, array $R, string $kind, array $dep, bool $newRegime): array
    {
        $pl = (array) ($b['pl'] ?? []);
        $a = (array) ($b['adjustments'] ?? []);
        $num = fn (array $x, string $k) => N::n($x[$k] ?? 0);
        $pos = fn (array $x, string $k) => N::pos($x[$k] ?? 0);

        $pbt = self::pbt($pl);
        $lines = [];
        $line = function (string $key, array $label, float $v) use (&$lines) {
            if (abs($v) >= 0.5) {
                $lines[] = ['key' => $key, 'label' => $label, 'amount' => N::r($v)];
            }
        };

        // 3 / 5: incomes credited to P&L that belong to other heads or are exempt
        $otherHeads = $pos($pl, 'otherIncomeRent') + $pos($pl, 'otherIncomeGains') + $pos($pl, 'otherIncomeInterest') + $pos($pl, 'otherIncomeDividend');
        $exempt = $pos($pl, 'otherIncomeExempt');
        // 7 / 8: expenses debited for other heads / exempt income (incl. 14A)
        $expOther = $pos($a, 'expOtherHeads') + $pos($a, 'disallow14A');
        $bookDep = $pos($pl, 'depreciation');
        $taxDep = (float) $dep['total'];

        $dis = [
            's36' => $pos($a, 'disallow36'),
            's37' => $pos($a, 'disallow37') + $pos($a, 'csr'),
            's40a' => $pos($a, 'disallow40a') + N::r($pos($a, 'tdsDefaultExpense') * $R['tds_default_disallow_pct']),
            's40A2b' => $pos($a, 'disallow40A2b'),
            's40A3' => $pos($a, 'cashPaymentsOverLimit'),
            's43B' => $pos($a, 'unpaid43B'),
            'msme' => $pos($a, 'msmeInterest'),
            's41' => $pos($a, 'deemed41'),
            'other' => $pos($a, 'otherAdditions'),
        ];
        $allow = [
            's43B_paid' => $pos($a, 'paid43BEarlier'),
            's40_allowed' => $pos($a, 'allowed40Earlier'),
            's35' => $pos($a, 'excess35'),
            'other' => $pos($a, 'otherDeductions'),
        ];

        $income = $pbt - $otherHeads - $exempt + $expOther + $bookDep - $taxDep + array_sum($dis) - array_sum($allow);
        $line('pbt', ['en' => 'Profit before tax as per P&L', 'hi' => 'P&L के अनुसार कर-पूर्व लाभ'], $pbt);
        $line('other_heads', ['en' => 'Less: income taxed under other heads (rent, interest, dividend, gains)', 'hi' => 'घटाएँ: अन्य मदों की आय (किराया, ब्याज, डिविडेंड, लाभ)'], -$otherHeads);
        $line('exempt', ['en' => 'Less: exempt income', 'hi' => 'घटाएँ: कर-मुक्त आय'], -$exempt);
        $line('exp_other', ['en' => 'Add: expenses for other heads / exempt income (incl. 14A)', 'hi' => 'जोड़ें: अन्य मदों / कर-मुक्त आय के खर्च (14A सहित)'], $expOther);
        $line('book_dep', ['en' => 'Add: depreciation as per books', 'hi' => 'जोड़ें: बुक्स का डेप्रिसिएशन'], $bookDep);
        $line('tax_dep', ['en' => 'Less: depreciation as per Income-tax Act', 'hi' => 'घटाएँ: इनकम टैक्स एक्ट का डेप्रिसिएशन'], -$taxDep);
        $line('dis', ['en' => 'Add: disallowances (36, 37, 40, 40A, 43B, MSME, 41)', 'hi' => 'जोड़ें: अस्वीकार्य खर्च (36, 37, 40, 40A, 43B, MSME, 41)'], array_sum($dis));
        $line('allow', ['en' => 'Less: earlier disallowances now allowed / other deductions', 'hi' => 'घटाएँ: पहले अस्वीकार, अब मान्य / अन्य कटौती'], -array_sum($allow));

        // section 40(b): partners' interest and remuneration (firms / LLPs)
        $p40b = null;
        if ($kind === 'firm') {
            $p40b = self::partners((array) ($b['partners'] ?? []), $R['firm'], $income);
            $income = $p40b['income_after'];
            $line('40b_interest', ['en' => 'Add: partners\' interest above 12% (40(b))', 'hi' => 'जोड़ें: पार्टनर ब्याज 12% से ऊपर (40(b))'], $p40b['interest_disallowed']);
            $line('40b_rem', ['en' => 'Add: partners\' remuneration above the 40(b) limit', 'hi' => 'जोड़ें: 40(b) सीमा से ऊपर पार्टनर पारिश्रमिक'], $p40b['remuneration_disallowed']);
        }

        return [
            'pbt' => N::r($pbt),
            'other_heads_removed' => N::r($otherHeads),
            'exempt_removed' => N::r($exempt),
            'expenses_added' => N::r($expOther),
            'book_depreciation' => N::r($bookDep),
            'tax_depreciation' => N::r($taxDep),
            'disallowances' => array_map(fn ($v) => N::r($v), $dis),
            'disallowances_total' => N::r(array_sum($dis)),
            'allowances' => array_map(fn ($v) => N::r($v), $allow),
            'allowances_total' => N::r(array_sum($allow)),
            'partners' => $p40b,
            'income' => N::r($income),
            'lines' => $lines,
        ];
    }

    /** Profit before tax from the P&L figures (revenue − expenses). */
    public static function pbt(array $pl): float
    {
        $n = fn (string $k) => N::n($pl[$k] ?? 0);
        $income = $n('revenue') + self::otherIncome($pl);
        $exp = $n('materials') + $n('purchases') + $n('inventoryChange') + $n('employee') + $n('finance')
            + $n('depreciation') + $n('otherExpenses') + $n('partnerRemuneration') + $n('partnerInterest');

        return $income - $exp - $n('exceptional');
    }

    public static function otherIncome(array $pl): float
    {
        $n = fn (string $k) => N::n($pl[$k] ?? 0);

        return $n('otherIncomeInterest') + $n('otherIncomeDividend') + $n('otherIncomeRent') + $n('otherIncomeGains') + $n('otherIncomeExempt') + $n('otherIncomeBusiness');
    }

    public static function pat(array $pl): float
    {
        return self::pbt($pl) - N::n($pl['taxCurrent'] ?? 0) - N::n($pl['taxDeferred'] ?? 0);
    }

    /**
     * Section 40(b): interest to partners allowed up to 12% simple on capital; remuneration to
     * working partners allowed up to: on the first ₹6 lakh of book profit (or a loss) the higher
     * of ₹3 lakh or 90%; on the balance 60%. Book profit = income computed after interest,
     * before remuneration.
     */
    public static function partners(array $list, array $F, float $incomeBefore): array
    {
        $rows = [];
        $interestPaid = $interestAllowed = $remPaid = $remWorking = 0;
        $share = 0;
        foreach ($list as $p) {
            $cap = N::pos($p['capital'] ?? 0);
            $int = N::pos($p['interest'] ?? 0);
            $rem = N::pos($p['remuneration'] ?? 0);
            $working = ($p['working'] ?? true) !== false;
            $authorised = ($p['authorised'] ?? true) !== false;    // as per the partnership deed
            $intOk = $authorised ? min($int, $cap * $F['partner_interest_max_rate']) : 0;
            $interestPaid += $int;
            $interestAllowed += $intOk;
            $remPaid += $rem;
            if ($working && $authorised) {
                $remWorking += $rem;
            }
            $share += N::n($p['share'] ?? 0);
            $rows[] = ['name' => (string) ($p['name'] ?? ''), 'pan' => strtoupper((string) ($p['pan'] ?? '')), 'share' => N::n($p['share'] ?? 0), 'interest_paid' => N::r($int), 'interest_allowed' => N::r($intOk), 'remuneration' => N::r($rem), 'working' => $working];
        }
        $interestDis = $interestPaid - $interestAllowed;
        // P&L is already net of interest and remuneration → book profit for 40(b)
        $bookProfit = $incomeBefore + $interestDis + $remPaid;
        $R = $F['remuneration'];
        $limit = $bookProfit <= $R['first_slab']
            ? max($R['first_min'], $R['first_pct'] * max(0, $bookProfit))
            : max($R['first_min'], $R['first_pct'] * $R['first_slab']) + $R['rest_pct'] * ($bookProfit - $R['first_slab']);
        $remAllowed = min($remWorking, $limit);
        $remDis = $remPaid - $remAllowed;

        return [
            'partners' => $rows,
            'share_total' => round($share, 2),
            'interest_paid' => N::r($interestPaid), 'interest_allowed' => N::r($interestAllowed), 'interest_disallowed' => N::r($interestDis),
            'book_profit' => N::r($bookProfit),
            'remuneration_paid' => N::r($remPaid), 'remuneration_limit' => N::r($limit), 'remuneration_allowed' => N::r($remAllowed), 'remuneration_disallowed' => N::r($remDis),
            'income_after' => N::r($incomeBefore + $interestDis + $remDis),
        ];
    }

    // =====================================================================
    // House property (companies / firms: let-out or deemed let-out only)
    // =====================================================================
    public static function houseProperty(array $list, array $R): array
    {
        $rows = [];
        $total = 0;
        foreach ($list as $h) {
            $rent = N::pos($h['rent'] ?? 0);
            $tax = N::pos($h['municipalTax'] ?? 0);
            $intr = N::pos($h['interest'] ?? 0);
            if ($rent + $tax + $intr <= 0) {
                continue;
            }
            $nav = max(0, $rent - $tax);
            $std = N::r($nav * $R['hp_standard_deduction']);
            $inc = $nav - $std - $intr;
            $rows[] = ['address' => (string) ($h['address'] ?? ''), 'rent' => N::r($rent), 'municipal_tax' => N::r($tax), 'nav' => N::r($nav), 'standard_deduction' => $std, 'interest' => N::r($intr), 'income' => N::r($inc)];
            $total += $inc;
        }

        return ['properties' => $rows, 'income' => N::r($total)];
    }

    // =====================================================================
    // Set-off of losses (CYLA, BFLA, CFL)
    // =====================================================================
    public static function setOff(float $business, float $hp, array $cg, float $os, array $L, array $R, int $ay, bool $late): array
    {
        $heads = ['business' => max(0, $business), 'hp' => max(0, $hp), 'stcgOther' => max(0, $cg['stcgOther']), 'os' => max(0, $os),
            'stcg111A' => max(0, $cg['stcg111A']), 'ltcgOther' => max(0, $cg['ltcgOther']), 'ltcg112A' => max(0, $cg['ltcg112A'])];
        $log = [];
        // normal-rate heads first (they are taxed higher than the special-rate gains)
        $order = ['hp', 'os', 'stcgOther', 'business', 'stcg111A', 'ltcgOther', 'ltcg112A'];
        $absorb = function (float $loss, array $from) use (&$heads) {
            $used = 0;
            foreach ($from as $h) {
                if ($loss - $used <= 0) {
                    break;
                }
                $take = min($heads[$h], $loss - $used);
                $heads[$h] -= $take;
                $used += $take;
            }

            return $used;
        };

        // --- capital losses: short-term against any gain, long-term only against long-term gains
        $stcl = max(0, -$cg['stcgOther']) + max(0, -$cg['stcg111A']);
        $ltcl = max(0, -$cg['ltcgOther']) + max(0, -$cg['ltcg112A']);
        $usedSt = $absorb($stcl, ['stcgOther', 'stcg111A', 'ltcgOther', 'ltcg112A']);
        $usedLt = $absorb($ltcl, ['ltcgOther', 'ltcg112A']);

        // --- current-year business loss: against every head except (here) nothing excluded
        $bLoss = max(0, -$business);
        $bUsed = $absorb($bLoss, ['hp', 'os', 'stcgOther', 'stcg111A', 'ltcgOther', 'ltcg112A']);
        // --- house property loss: inter-head up to ₹2 lakh
        $hpLoss = max(0, -$hp);
        $hpUsed = $absorb(min($hpLoss, $R['hp_loss_setoff_limit']), ['business', 'os', 'stcgOther', 'stcg111A', 'ltcgOther', 'ltcg112A']);
        if ($bUsed + $hpUsed > 0) {
            $log[] = ['type' => 'current', 'business_loss_set_off' => N::r($bUsed), 'hp_loss_set_off' => N::r($hpUsed)];
        }

        // --- brought-forward business losses (8 years, oldest first) — only against business income
        $bfRows = [];
        $bfUsedTotal = 0;
        $list = array_values(array_filter((array) ($L['business'] ?? []), fn ($x) => N::pos($x['amount'] ?? 0) > 0));
        usort($list, fn ($x, $y) => (int) ($x['ay'] ?? 0) <=> (int) ($y['ay'] ?? 0));
        foreach ($list as $x) {
            $from = (int) ($x['ay'] ?? 0);
            $amt = N::pos($x['amount']);
            $eligible = $from >= $ay - $R['business_loss_years'] && $from < $ay;
            $used = $eligible ? $absorb($amt, ['business']) : 0;
            $bfUsedTotal += $used;
            $bfRows[] = ['ay' => $from, 'amount' => N::r($amt), 'eligible' => $eligible, 'set_off' => N::r($used), 'balance' => $eligible ? N::r($amt - $used) : 0, 'lapsed' => $eligible ? 0 : N::r($amt)];
        }
        // --- brought-forward house property loss (8 years) — only against HP income
        $hpBf = N::pos($L['houseProperty'] ?? 0);
        $hpBfUsed = $absorb($hpBf, ['hp']);
        // --- unabsorbed depreciation (no time limit) — against any head
        $ud = N::pos($L['unabsorbedDepreciation'] ?? 0);
        $udUsed = $absorb($ud, ['business', 'hp', 'os', 'stcgOther', 'stcg111A', 'ltcgOther', 'ltcg112A']);

        // --- carry forward (current-year business / HP loss is lost if the return is belated — sec 80)
        $cfBusiness = $late ? 0 : max(0, $bLoss - $bUsed);
        $cfHp = $late ? 0 : max(0, $hpLoss - $hpUsed);

        return [
            'heads' => array_map(fn ($v) => N::r($v), $heads),
            'current' => ['business_loss' => N::r($bLoss), 'business_set_off' => N::r($bUsed), 'hp_loss' => N::r($hpLoss), 'hp_set_off' => N::r($hpUsed), 'stcl_set_off' => N::r($usedSt), 'ltcl_set_off' => N::r($usedLt)],
            'brought_forward' => ['business' => $bfRows, 'business_set_off' => N::r($bfUsedTotal), 'hp' => N::r($hpBf), 'hp_set_off' => N::r($hpBfUsed), 'unabsorbed_depreciation' => N::r($ud), 'unabsorbed_set_off' => N::r($udUsed)],
            'carry_forward' => [
                'business_current' => N::r($cfBusiness),
                'business_bf' => N::r(array_sum(array_column($bfRows, 'balance'))),
                'house_property' => N::r($cfHp + max(0, $hpBf - $hpBfUsed)),
                'unabsorbed_depreciation' => N::r($ud - $udUsed),
                'short_term_capital_loss' => $late ? 0 : N::r($stcl - $usedSt),
                'long_term_capital_loss' => $late ? 0 : N::r($ltcl - $usedLt),
                'lost_due_to_late' => $late ? N::r(max(0, $bLoss - $bUsed) + max(0, $hpLoss - $hpUsed)) : 0,
            ],
            'log' => $log,
        ];
    }

    // =====================================================================
    // Chapter VI-A
    // =====================================================================
    public static function deductions(array $d, array $R, string $kind, bool $newRegime, float $gti, float $special, float $businessIncome, float $dividend): array
    {
        $dk = self::isPerson($kind) ? 'person' : $kind;
        $allowed = fn (string $s) => ($R['deductions'][$s][$dk] ?? false) && (!$newRegime || ($R['deductions'][$s]['new_regime'] ?? false));
        $cap = max(0, $gti - $special);           // VI-A never reduces special-rate income
        $out = [];
        $left = $cap;
        $take = function (string $sec, float $amt) use (&$left, &$out) {
            $v = max(0, min($amt, $left));
            $left -= $v;
            $out[$sec] = N::r($v);
        };

        // income-linked deductions first (they are capped by business profits)
        if ($allowed('80IAC')) {
            $take('80IAC', min(N::pos($d['d80IAC'] ?? 0), max(0, $businessIncome)));
        }
        if ($allowed('80JJAA')) {
            $take('80JJAA', min(N::r(N::pos($d['additionalEmployeeCost'] ?? 0) * 0.30), max(0, $businessIncome)));
        }
        if ($allowed('80M')) {
            $take('80M', min($dividend, N::pos($d['dividendDistributed'] ?? 0)));
        }
        if ($allowed('80GGB')) {
            $take('80GGB', N::pos($d['d80GGB'] ?? 0));
        }
        if ($allowed('80GGC')) {
            $take('80GGC', N::pos($d['d80GGC'] ?? 0));
        }
        // 80G: no-limit categories in full; limited ones within 10% of adjusted GTI
        if ($allowed('80G')) {
            $noLimit = $limited = 0;
            $rows = [];
            foreach ((array) ($d['donations'] ?? []) as $x) {
                $amt = N::pos($x['amount'] ?? 0);
                if (!empty($x['cash']) && $amt > 2000) {
                    $amt = 0;                      // a cash donation above ₹2,000 is not deductible at all
                }
                $pct = (int) ($x['pct'] ?? 100) === 50 ? 0.5 : 1.0;
                if (!empty($x['limited'])) {
                    $limited += $amt * $pct;
                } else {
                    $noLimit += $amt * $pct;
                }
                $rows[] = ['name' => (string) ($x['name'] ?? ''), 'amount' => N::r(N::pos($x['amount'] ?? 0)), 'eligible' => N::r($amt * $pct)];
            }
            $adjGti = max(0, $cap - array_sum($out));
            $limitedOk = min($limited, $adjGti * $R['g80_qualifying_limit']);
            $take('80G', $noLimit + $limitedOk);
            $out['_80G_rows'] = $rows;
        }
        $rows80G = $out['_80G_rows'] ?? [];
        unset($out['_80G_rows']);

        return ['by_section' => $out, 'total' => N::r(array_sum($out)), 'donations' => $rows80G, 'cap' => N::r($cap)];
    }

    // =====================================================================
    // Normal tax (Part B-TTI 1–2)
    // =====================================================================
    public static function normalTax(string $kind, string $regime, bool $domestic, array $p, array $R, float $ti, array $special, bool $atThreshold = false, ?array $IR = null): array
    {
        $S = $R['special_rates'];
        // when the income is reduced to a surcharge threshold, normal income is reduced first
        $specialSum = array_sum($special);
        $normalIncome = max(0, $ti - $specialSum);
        if ($atThreshold && $ti < $specialSum) {
            $scale = $specialSum > 0 ? $ti / $specialSum : 0;
            $special = array_map(fn ($v) => $v * $scale, $special);
        }

        $mmrInfo = null;
        if ($kind === 'firm' || $kind === 'local') {
            $rate = $R[$kind]['rate'];
            $taxNormal = $normalIncome * $rate;
        } elseif (self::isPerson($kind)) {
            // share of income taxed at the maximum marginal rate (167B for AOP / BOI, 164 for a trust); the rest at slab rates
            $mmrShare = self::mmrShare($kind, $p);
            $slabs = $IR['slabs'][$regime === 'old' ? 'old' : 'new'];
            $atMmr = $normalIncome * $mmrShare;
            $taxNormal = $atMmr * $R['person']['mmr_rate'] + self::slabTax($normalIncome - $atMmr, $slabs);
            $rate = $mmrShare >= 1 ? $R['person']['mmr_rate'] : 0;
            $mmrInfo = ['share' => $mmrShare, 'income_at_mmr' => N::r($atMmr), 'income_at_slab' => N::r($normalIncome - $atMmr)];
        } else {
            $C = $R['company'];
            $rate = match (true) {
                !$domestic => $C['rates']['foreign'],
                $regime === '115BAA' => $C['rates']['115BAA'],
                $regime === '115BA' => $C['rates']['115BA'],
                $regime === '115BAB' => $C['rates']['115BAB'],
                default => (!empty($p['turnoverAbove400cr'])) ? $C['rates']['domestic'] : $C['rates']['domestic_small'],
            };
            if ($regime === '115BAB' && $domestic) {
                $other = min($normalIncome, N::pos($p['babNonManufacturingIncome'] ?? 0));
                $taxNormal = ($normalIncome - $other) * $rate + $other * $C['rates']['115BAB_other'];
            } else {
                $taxNormal = $normalIncome * $rate;
            }
        }
        $detail = [
            'stcg111A' => N::r($special['stcg111A'] * $S['stcg111A']),
            'ltcg112A' => N::r(max(0, $special['ltcg112A'] - $S['ltcg112A_exempt']) * $S['ltcg112A']),
            'ltcgOther' => N::r($special['ltcgOther'] * $S['ltcgOther']),
            'winnings' => N::r($special['winnings'] * $S['winnings']),
            'vda' => N::r($special['vda'] * $S['vda']),
        ];
        $taxSpecial = array_sum($detail);

        return [
            'normal_income' => N::r($normalIncome),
            'rate' => $rate,
            'tax_normal' => N::r($taxNormal),
            'tax_special' => N::r($taxSpecial),
            'special_detail' => $detail,
            'tax' => N::r($taxNormal) + $taxSpecial,
            'mmr' => $mmrInfo,
        ];
    }

    public const KINDS = ['company', 'firm', 'aop', 'boi', 'ajp', 'local', 'trust'];

    /** AOP, BOI, artificial juridical person and non-exempt trust: taxed like an individual (slabs / 115BAC) or at MMR. */
    public static function isPerson(string $kind): bool
    {
        return in_array($kind, ['aop', 'boi', 'ajp', 'trust'], true);
    }

    /** Portion of income taxed at the maximum marginal rate. */
    public static function mmrShare(string $kind, array $p): float
    {
        if ($kind === 'trust') {
            return 1.0;                                    // s. 164: private / non-exempt trust — maximum marginal rate
        }
        if (!in_array($kind, ['aop', 'boi'], true)) {
            return 0.0;                                    // AJP: slab rates
        }
        if (($p['sharesDeterminate'] ?? true) === false) {
            return 1.0;                                    // s. 167B(1): shares indeterminate / unknown
        }
        $members = array_values(array_filter((array) ($p['members'] ?? []), 'is_array'));
        $share = 0.0;
        foreach ($members as $m) {
            if (!empty($m['incomeAboveExemption'])) {    // s. 167B(2): member's own income above the basic exemption limit
                $share += max(0, (float) ($m['share'] ?? 0)) / 100;
            }
        }

        return min(1.0, $share);
    }

    public static function slabTax(float $income, array $slabs): float
    {
        $tax = 0.0;
        $prev = 0.0;
        foreach ($slabs as [$limit, $rate]) {
            $top = $limit === null ? $income : min($income, (float) $limit);
            if ($top > $prev) {
                $tax += ($top - $prev) * $rate;
            }
            if ($limit === null || $income <= $limit) {
                break;
            }
            $prev = (float) $limit;
        }

        return $tax;
    }

    /**
     * Surcharge for AOP / BOI / AJP / trust: 10% above ₹50 L, 15% above ₹1 Cr, 25% above ₹2 Cr, 37% above ₹5 Cr (old regime only);
     * capped at 25% in the new regime, 15% on 111A / 112 / 112A / dividend, 15% for an AOP of companies; marginal relief at each step.
     */
    public static function personSurcharge(string $regime, array $p, array $R, float $ti, array $taxBase, callable $taxAt): array
    {
        $P = $R['person'];
        $tax = (float) $taxBase['tax'];
        if ($tax <= 0) {
            return ['amount' => 0, 'rate' => 0, 'marginal_relief' => 0];
        }
        $cap = $regime === 'old' ? 1.0 : $P['surcharge_max_new_regime'];
        if (!empty($p['allMembersCompanies'])) {
            $cap = min($cap, $P['surcharge_max_aop_of_companies']);
        }
        $rateAt = function (float $inc) use ($P, $cap): float {
            $r = 0.0;
            foreach ($P['surcharge'] as [$threshold, $rate]) {
                if ($inc > $threshold) {
                    $r = $rate;
                }
            }

            return min($r, $cap);
        };
        $amountAt = function (float $inc, array $tb) use ($rateAt, $P): float {
            $r = $rateAt($inc);
            $capped = (float) ($tb['special_detail']['stcg111A'] ?? 0) + (float) ($tb['special_detail']['ltcg112A'] ?? 0) + (float) ($tb['special_detail']['ltcgOther'] ?? 0);

            return ($tb['tax'] - $capped) * $r + $capped * min($r, $P['surcharge_max_special_income']);
        };
        $rate = $rateAt($ti);
        if ($rate <= 0) {
            return ['amount' => 0, 'rate' => 0, 'marginal_relief' => 0];
        }
        $sur = $amountAt($ti, $taxBase);
        // marginal relief: tax + surcharge may not exceed that at the threshold + income above it
        $threshold = 0;
        foreach ($P['surcharge'] as [$t, $r]) {
            if ($ti > $t && $r <= $cap + 1e-9) {
                $threshold = $t;
            }
        }
        $relief = 0;
        if ($threshold > 0) {
            $tb = $taxAt($threshold);
            $limit = $tb['tax'] + $amountAt($threshold, $tb) + ($ti - $threshold);
            $relief = max(0, $tax + $sur - $limit);
        }

        return ['amount' => N::r(max(0, $sur - $relief)), 'rate' => $rate, 'marginal_relief' => N::r($relief)];
    }

    /** Surcharge with marginal relief at ₹1 crore and ₹10 crore. */
    public static function surcharge(string $kind, string $regime, bool $domestic, array $R, float $ti, float $tax, callable $taxAt): array
    {
        if ($tax <= 0) {
            return ['amount' => 0, 'rate' => 0, 'marginal_relief' => 0];
        }
        if ($kind === 'company' && in_array($regime, ['115BAA', '115BAB'], true)) {
            $r = $R['company']['surcharge_115BAA'];

            return ['amount' => N::r($tax * $r), 'rate' => $r, 'marginal_relief' => 0];
        }
        [$t1, $t2] = $R['surcharge_thresholds'];
        $rates = in_array($kind, ['firm', 'local'], true) ? $R[$kind]['surcharge'] : ($domestic ? $R['company']['surcharge']['domestic'] : $R['company']['surcharge']['foreign']);
        if ($ti <= $t1) {
            return ['amount' => 0, 'rate' => 0, 'marginal_relief' => 0];
        }
        $rate = $ti > $t2 ? $rates[1] : $rates[0];
        $sur = $tax * $rate;
        // tax + surcharge may not exceed tax at the threshold (+ its surcharge) + income above the threshold
        $threshold = $ti > $t2 ? $t2 : $t1;
        $rateBelow = $ti > $t2 ? $rates[0] : 0;
        $cap = $taxAt($threshold) * (1 + $rateBelow) + ($ti - $threshold);
        $relief = max(0, $tax + $sur - $cap);

        return ['amount' => N::r(max(0, $sur - $relief)), 'rate' => $rate, 'marginal_relief' => N::r($relief)];
    }

    // =====================================================================
    // MAT u/s 115JB + MAT credit 115JAA (companies)
    // =====================================================================
    public static function mat(array $b, array $R, bool $domestic, bool $newRegime, float $normalTotal, int $ay): array
    {
        $C = $R['company'];
        $m = (array) ($b['mat'] ?? []);
        $pl = (array) ($b['pl'] ?? []);
        $empty = ['type' => 'MAT', 'applicable' => false, 'book_profit' => 0, 'tax' => 0, 'surcharge' => 0, 'cess' => 0, 'total' => 0, 'credit_created' => 0, 'credit_available' => 0, 'credit_used' => 0, 'credit_carry_forward' => 0, 'credits' => []];
        if ($newRegime) {
            return $empty + ['reason' => ['en' => 'MAT does not apply to companies taxed u/s 115BAA / 115BAB.', 'hi' => '115BAA / 115BAB वाली कंपनियों पर MAT लागू नहीं होता।']];
        }
        $pat = self::pat($pl);
        $add = [
            'incomeTax' => N::pos($pl['taxCurrent'] ?? 0) + max(0, N::n($pl['taxDeferred'] ?? 0)),
            'reserves' => N::pos($m['reserves'] ?? 0),
            'unascertained' => N::pos($m['unascertained'] ?? 0),
            'dividend' => N::pos($m['dividend'] ?? 0),
            'exemptExpenses' => N::pos($m['exemptExpenses'] ?? 0),
            'revaluationDep' => N::pos($m['revaluationDep'] ?? 0),
            'others' => N::pos($m['otherAdditions'] ?? 0),
        ];
        $ded = [
            'reserveWithdrawn' => N::pos($m['reserveWithdrawn'] ?? 0),
            'exemptIncome' => N::pos($pl['otherIncomeExempt'] ?? 0),
            'deferredTaxCredit' => max(0, -N::n($pl['taxDeferred'] ?? 0)),
            'lossOrDepreciation' => N::pos($m['lowerOfLossOrDepreciation'] ?? 0),   // as per books
            'others' => N::pos($m['otherDeductions'] ?? 0),
        ];
        $bookProfit = max(0, $pat + array_sum($add) - array_sum($ded));
        $tax = N::r($bookProfit * $C['mat_rate']);
        $sur = self::surcharge('company', 'normal', $domestic, $R, $bookProfit, $tax, fn (float $inc) => $inc * $C['mat_rate']);
        $cess = N::r(($tax + $sur['amount']) * $R['cess']);
        $total = $tax + $sur['amount'] + $cess;

        // MAT credit: available from the last 15 years; used only when normal tax exceeds MAT
        $credits = [];
        $available = 0;
        foreach ((array) ($b['losses']['matCredit'] ?? []) as $c) {
            $from = (int) ($c['ay'] ?? 0);
            $amt = N::pos($c['amount'] ?? 0);
            $ok = $from >= $ay - $C['mat_credit_years'] && $from < $ay;
            $credits[] = ['ay' => $from, 'amount' => N::r($amt), 'eligible' => $ok];
            if ($ok) {
                $available += $amt;
            }
        }
        $applicable = $total > $normalTotal;
        $created = $applicable ? $total - $normalTotal : 0;
        $used = $applicable ? 0 : min($available, max(0, $normalTotal - $total));

        return [
            'type' => 'MAT',
            'applicable' => $applicable,
            'pat' => N::r($pat),
            'additions' => array_map(fn ($v) => N::r($v), $add),
            'deductions' => array_map(fn ($v) => N::r($v), $ded),
            'book_profit' => N::r($bookProfit),
            'rate' => $C['mat_rate'],
            'tax' => $tax,
            'surcharge' => $sur['amount'],
            'cess' => $cess,
            'total' => N::r($total),
            'credit_created' => N::r($created),
            'credit_available' => N::r($available),
            'credit_used' => N::r($used),
            'credit_carry_forward' => N::r($available - $used + $created),
            'credits' => $credits,
        ];
    }

    // =====================================================================
    // AMT u/s 115JC + credit 115JD (firms / LLPs claiming 80-IAC / 80JJAA etc.)
    // =====================================================================
    public static function amt(array $b, array $R, float $ti, array $ded, float $normalTotal, int $ay, string $kind = 'firm', bool $newRegime = false): array
    {
        $F = $R['firm'];
        if ($newRegime) {
            return ['type' => 'AMT', 'applicable' => false, 'adjusted_total_income' => N::r($ti), 'adjustment' => 0, 'rate' => $F['amt_rate'],
                'tax' => 0, 'surcharge' => 0, 'cess' => 0, 'total' => 0, 'amt_for_credit' => 0, 'credit_created' => 0, 'credit_available' => 0,
                'credit_used' => 0, 'credit_carry_forward' => 0, 'credits' => [],
                'reason' => ['en' => 'AMT does not apply under the new tax regime (115BAC); AMT credit cannot be used either.', 'hi' => 'नई टैक्स व्यवस्था (115BAC) में AMT लागू नहीं होता; AMT क्रेडिट भी उपयोग नहीं होता।']];
        }
        $amtSections = array_keys(array_filter($R['deductions'], fn ($d) => !empty($d['amt'])));
        $adj = array_sum(array_map(fn ($s) => (float) ($ded['by_section'][$s] ?? 0), $amtSections));
        $credits = [];
        $available = 0;
        foreach ((array) ($b['losses']['amtCredit'] ?? []) as $c) {
            $from = (int) ($c['ay'] ?? 0);
            $amt = N::pos($c['amount'] ?? 0);
            $ok = $from >= $ay - $F['amt_credit_years'] && $from < $ay;
            $credits[] = ['ay' => $from, 'amount' => N::r($amt), 'eligible' => $ok];
            if ($ok) {
                $available += $amt;
            }
        }
        $ati = $ti + $adj;
        if (self::isPerson($kind) && $ati <= $R['person']['amt_threshold']) {
            $adj = 0;                                      // 115JEE(2): no AMT for these persons up to ₹20 lakh ATI
        }
        $tax = N::r($ati * $F['amt_rate']);
        $sur = self::isPerson($kind)
            ? self::personSurcharge('old', [], $R, $ati, ['tax' => $tax, 'special_detail' => []], fn (float $inc) => ['tax' => $inc * $F['amt_rate'], 'special_detail' => []])
            : self::surcharge($kind === 'local' ? 'local' : 'firm', 'normal', true, $R, $ati, $tax, fn (float $inc) => $inc * $F['amt_rate']);
        $cess = N::r(($tax + $sur['amount']) * $R['cess']);
        $total = $tax + $sur['amount'] + $cess;
        // 115JC applies only when such deductions are claimed; the credit (115JD) is set off in a
        // year when regular tax exceeds the AMT worked out on the adjusted total income
        $applicable = $adj > 0 && $total > $normalTotal;
        $created = $applicable ? $total - $normalTotal : 0;
        $used = $applicable ? 0 : min($available, max(0, $normalTotal - $total));
        if ($adj <= 0) {
            return ['type' => 'AMT', 'applicable' => false, 'adjusted_total_income' => N::r($ati), 'adjustment' => 0, 'rate' => $F['amt_rate'],
                'tax' => 0, 'surcharge' => 0, 'cess' => 0, 'total' => 0, 'amt_for_credit' => N::r($total),
                'credit_created' => 0, 'credit_available' => N::r($available), 'credit_used' => N::r($used), 'credit_carry_forward' => N::r($available - $used), 'credits' => $credits,
                'reason' => ['en' => 'AMT applies only when deductions like 80-IAC / 80JJAA / 10AA / 35AD are claimed.', 'hi' => 'AMT तभी लगता है जब 80-IAC / 80JJAA / 10AA / 35AD जैसी कटौती ली जाए।']];
        }

        return ['type' => 'AMT', 'applicable' => $applicable, 'adjusted_total_income' => N::r($ati), 'adjustment' => N::r($adj), 'rate' => $F['amt_rate'],
            'tax' => $tax, 'surcharge' => $sur['amount'], 'cess' => $cess, 'total' => N::r($total),
            'credit_created' => N::r($created), 'credit_available' => N::r($available), 'credit_used' => N::r($used),
            'credit_carry_forward' => N::r($available - $used + $created), 'credits' => $credits];
    }
}
