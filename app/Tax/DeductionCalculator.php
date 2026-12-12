<?php

namespace App\Tax;

use App\Tax\Num as N;

/**
 * Chapter VI-A deductions with statutory caps (mirrors the AY 2026-27 utility formulas).
 * Deductions can never exceed gross total income excluding special-rate income.
 */
class DeductionCalculator
{
    /**
     * @param array $ctx [age, resident, regime, gti_normal, salary_base_80ccd, has_salary,
     *                    employer_category, savings_interest, other_interest, hra_received, rent_paid]
     */
    public static function compute(array $d, array $ctx, array $R): array
    {
        $D = $R['deductions'];
        $isNew = $ctx['regime'] === 'new';
        $age = (int) $ctx['age'];
        $senior = $age >= $R['senior_age'];
        $gti = max(0, (float) $ctx['gti_normal']);
        $items = [];

        $add = function (string $key, string $en, string $hi, float $claimed, float $allowed, ?float $cap, bool $newOk, array $extra = []) use (&$items, $isNew) {
            $allowedInRegime = $isNew && !$newOk ? 0 : $allowed;
            $items[$key] = array_merge([
                'section' => $key,
                'label' => ['en' => $en, 'hi' => $hi],
                'claimed' => N::r($claimed),
                'eligible' => N::r($allowed),          // after caps (old-regime view)
                'allowed' => N::r($allowedInRegime),   // after caps, for this regime
                'cap' => $cap,
                'new_regime' => $newOk,
            ], $extra);
        };

        // ---- 80C + 80CCC + 80CCD(1): aggregate cap 1.5 L ----
        $c80 = N::pos($d['epf'] ?? 0) + N::pos($d['ppf'] ?? 0) + N::pos($d['elss'] ?? 0) + N::pos($d['lic'] ?? 0)
            + N::pos($d['homeLoanPrincipal'] ?? 0) + N::pos($d['tuitionFees'] ?? 0) + N::pos($d['nsc'] ?? 0)
            + N::pos($d['ssy'] ?? 0) + N::pos($d['fd5yr'] ?? 0) + N::pos($d['other80C'] ?? 0);
        $agg = $D['80C_aggregate'];
        $c80Allowed = min($c80, $agg);
        $add('80C', 'Investments – 80C (PF, PPF, ELSS, LIC, home-loan principal, tuition…)', 'निवेश – 80C (PF, PPF, ELSS, LIC, होम-लोन मूलधन, ट्यूशन…)', $c80, $c80Allowed, $agg, false);

        $ccc = N::pos($d['ccc80'] ?? 0);
        $cccAllowed = min($ccc, max(0, $agg - $c80Allowed));
        if ($ccc > 0) {
            $add('80CCC', 'Pension fund – 80CCC', 'पेंशन फंड – 80CCC', $ccc, $cccAllowed, null, false);
        }

        $ccd1 = N::pos($d['ccd1'] ?? 0);
        $ccd1Limit = $ctx['has_salary']
            ? $D['80CCD1_salary_rate'] * max(0, (float) $ctx['salary_base_80ccd'])
            : $D['80CCD1_self_employed_rate'] * $gti;
        $ccd1Allowed = min($ccd1, $ccd1Limit, max(0, $agg - $c80Allowed - $cccAllowed));
        if ($ccd1 > 0) {
            $add('80CCD(1)', 'Own NPS – 80CCD(1) (within ₹1.5 lakh)', 'स्वयं NPS – 80CCD(1) (₹1.5 लाख के अंदर)', $ccd1, $ccd1Allowed, null, false);
        }

        // ---- 80CCD(1B) ----
        $ccd1b = N::pos($d['ccd1b'] ?? 0);
        $add('80CCD(1B)', 'Own NPS – 80CCD(1B) (extra ₹50,000)', 'स्वयं NPS – 80CCD(1B) (अतिरिक्त ₹50,000)', $ccd1b, min($ccd1b, $D['80CCD1B']), $D['80CCD1B'], false);

        // ---- 80CCD(2): employer NPS, % of salary (basic + DA) ----
        $ccd2 = N::pos($d['ccd2'] ?? 0);
        $cat = (string) ($ctx['employer_category'] ?? 'private');
        $govt = in_array($cat, ['central_govt', 'state_govt'], true);
        $rateOld = $govt ? $D['80CCD2_rate']['old_government'] : $D['80CCD2_rate']['old_private'];
        $rate = $isNew ? $D['80CCD2_rate']['new'] : $rateOld;
        $ccd2Cap = $rate * max(0, (float) $ctx['salary_base_80ccd']);
        $ccd2Allowed = min($ccd2, $ccd2Cap);
        $items['80CCD(2)'] = [
            'section' => '80CCD(2)',
            'label' => ['en' => 'Employer NPS – 80CCD(2)', 'hi' => 'नियोक्ता NPS – 80CCD(2)'],
            'claimed' => N::r($ccd2), 'eligible' => N::r(min($ccd2, $rateOld * max(0, (float) $ctx['salary_base_80ccd']))),
            'allowed' => N::r($ccd2Allowed), 'cap' => N::r($ccd2Cap), 'new_regime' => true,
            'note' => ['en' => sprintf('Up to %d%% of salary (basic + DA) in this regime', $rate * 100), 'hi' => sprintf('इस व्यवस्था में वेतन (बेसिक + DA) का %d%% तक', $rate * 100)],
        ];

        // ---- 80CCH (Agniveer corpus) — allowed in both regimes ----
        $cch = N::pos($d['cch80'] ?? 0);
        if ($cch > 0) {
            $items['80CCH'] = ['section' => '80CCH', 'label' => ['en' => 'Agniveer Corpus Fund – 80CCH', 'hi' => 'अग्निवीर कॉर्पस फंड – 80CCH'], 'claimed' => N::r($cch), 'eligible' => N::r($cch), 'allowed' => N::r($cch), 'cap' => null, 'new_regime' => true];
        }

        // ---- 80D ----
        $L = $D['80D'];
        $selfSenior = $senior || !empty($d['spouseSenior']);
        $selfCap = $selfSenior ? $L['self_senior'] : $L['self'];
        $parCap = !empty($d['parentsSenior']) ? $L['parents_senior'] : $L['parents'];
        $prevSelf = min(N::pos($d['d80PreventiveSelf'] ?? ($d['d80Preventive'] ?? 0)), $L['preventive']);
        $prevPar = min(N::pos($d['d80PreventiveParents'] ?? 0), max(0, $L['preventive'] - $prevSelf));
        $selfClaim = N::pos($d['d80Self'] ?? 0) + $prevSelf;
        $parClaim = N::pos($d['d80Parents'] ?? 0) + $prevPar;
        $d80 = min($selfCap, $selfClaim) + min($parCap, $parClaim);
        $add('80D', 'Health insurance – 80D', 'स्वास्थ्य बीमा – 80D', $selfClaim + $parClaim, $d80, $selfCap + $parCap, false, [
            'breakup' => ['self_cap' => $selfCap, 'parents_cap' => $parCap, 'self_allowed' => N::r(min($selfCap, $selfClaim)), 'parents_allowed' => N::r(min($parCap, $parClaim))],
        ]);

        // ---- 80DD / 80U / 80DDB (fixed / capped) ----
        if (!empty($d['dd80']) && is_array($d['dd80']) && N::pos($d['dd80']['amount'] ?? 0) > 0) {
            $flat = !empty($d['dd80']['severe']) ? $D['80DD']['severe'] : $D['80DD']['normal'];
            $add('80DD', 'Disabled dependant – 80DD', 'दिव्यांग आश्रित – 80DD', N::pos($d['dd80']['amount']), $flat, $flat, false);
        }
        if (!empty($d['u80']) && is_array($d['u80']) && !empty($d['u80']['claim'])) {
            $flat = !empty($d['u80']['severe']) ? $D['80U']['severe'] : $D['80U']['normal'];
            $add('80U', 'Self disability – 80U', 'स्वयं दिव्यांगता – 80U', $flat, $flat, $flat, false);
        }
        if (!empty($d['ddb80']) && is_array($d['ddb80']) && N::pos($d['ddb80']['amount'] ?? 0) > 0) {
            $cap = !empty($d['ddb80']['senior']) || $senior ? $D['80DDB']['senior'] : $D['80DDB']['normal'];
            $add('80DDB', 'Specified disease treatment – 80DDB', 'गंभीर बीमारी इलाज – 80DDB', N::pos($d['ddb80']['amount']), min(N::pos($d['ddb80']['amount']), $cap), $cap, false);
        }

        // ---- Loans ----
        $e80 = N::pos($d['e80'] ?? 0);
        if ($e80 > 0) {
            $add('80E', 'Education-loan interest – 80E', 'शिक्षा-ऋण ब्याज – 80E', $e80, $e80, null, false);
        }
        foreach (['ee80' => ['80EE', 'Home-loan interest (first home, 2016-17) – 80EE', 'होम-लोन ब्याज (पहला घर, 2016-17) – 80EE'],
                  'eea80' => ['80EEA', 'Affordable housing loan interest – 80EEA', 'अफोर्डेबल हाउसिंग लोन ब्याज – 80EEA'],
                  'eeb80' => ['80EEB', 'Electric vehicle loan interest – 80EEB', 'इलेक्ट्रिक वाहन लोन ब्याज – 80EEB']] as $f => [$sec, $en, $hi]) {
            $v = N::pos($d[$f] ?? 0);
            if ($v > 0) {
                $add($sec, $en, $hi, $v, min($v, $D[$sec]), $D[$sec], false);
            }
        }

        // ---- 80TTA / 80TTB ----
        $resident = (bool) $ctx['resident'];
        if ($senior && $resident) {
            $int = max(0, (float) $ctx['savings_interest'] + (float) $ctx['other_interest']);
            $add('80TTB', 'Interest income (senior citizen) – 80TTB', 'ब्याज आय (वरिष्ठ नागरिक) – 80TTB', $int, min($int, $D['80TTB']), $D['80TTB'], false);
        } else {
            $int = max(0, (float) $ctx['savings_interest']);
            $add('80TTA', 'Savings-account interest – 80TTA', 'सेविंग्स खाते का ब्याज – 80TTA', $int, min($int, $D['80TTA']), $D['80TTA'], false);
        }

        // ---- 80GGC (political party, non-cash) ----
        $ggc = N::pos($d['ggc80'] ?? 0);
        if ($ggc > 0) {
            $add('80GGC', 'Donation to political party – 80GGC', 'राजनीतिक दल को दान – 80GGC', $ggc, $ggc, null, false);
        }

        // Sum so far (old-regime eligible amounts) → adjusted GTI for 80GG / 80G
        // (in the new regime only 80CCD(2)/80CCH reduce it; 80G/80GG are not allowed there anyway)
        $sumOld = array_sum(array_column($items, 'eligible'));
        $atiBase = max(0, $gti - $sumOld);

        // ---- 80GG: rent paid when no HRA is received ----
        $rent = N::pos($d['gg80Rent'] ?? 0);
        if ($rent > 0) {
            $G = $D['80GG'];
            $hraReceived = (float) ($ctx['hra_received'] ?? 0) > 0;
            $allowed = $hraReceived ? 0 : max(0, min($G['annual'], $G['ati_rate'] * $atiBase, $rent - 0.10 * $atiBase));
            $add('80GG', 'Rent paid (no HRA) – 80GG', 'किराया (HRA नहीं मिलता) – 80GG', $rent, $allowed, $G['annual'], false, [
                'blocked_reason' => $hraReceived ? ['en' => '80GG is not allowed when you receive HRA.', 'hi' => 'HRA मिलने पर 80GG नहीं मिलता।'] : null,
            ]);
            $atiBase = max(0, $atiBase - $allowed);
        }

        // ---- 80G donations ----
        $donations = self::normaliseDonations($d);
        if ($donations) {
            $cashLimit = $D['80G_cash_limit'];
            $noLimit = 0;
            $limitPool = ['100' => 0, '50' => 0];
            $claimed = 0;
            $cashRejected = 0;
            foreach ($donations as $don) {
                $amt = N::pos($don['amount'] ?? 0);
                $claimed += $amt;
                if (($don['mode'] ?? 'other') === 'cash' && $amt > $cashLimit) {
                    $cashRejected += $amt;   // cash donation > 2,000 not allowed
                    continue;
                }
                $cat = (string) ($don['category'] ?? '50_no_limit');
                $pct = str_starts_with($cat, '100') ? 1.0 : 0.5;
                if (str_ends_with($cat, '_limit') && !str_ends_with($cat, 'no_limit')) {
                    $limitPool[$pct === 1.0 ? '100' : '50'] += $amt;
                } else {
                    $noLimit += $amt * $pct;
                }
            }
            $qualifying = $D['80G_qualifying_rate'] * $atiBase;
            $q100 = min($limitPool['100'], $qualifying);
            $q50 = min($limitPool['50'], max(0, $qualifying - $q100)) * 0.5;
            $add('80G', 'Donations – 80G', 'दान – 80G', $claimed, $noLimit + $q100 + $q50, null, false, [
                'cash_rejected' => N::r($cashRejected),
                'qualifying_limit' => N::r($qualifying),
            ]);
        }

        $total = array_sum(array_column($items, 'allowed'));
        $eligibleOld = array_sum(array_column($items, 'eligible'));

        return [
            'items' => array_values($items),
            'by_section' => $items,
            'total' => N::r(min($total, $gti)),
            'total_before_gti_cap' => N::r($total),
            'old_regime_total' => N::r(min($eligibleOld, $gti)),
            'unused' => self::unused($items, $R, $ctx),
        ];
    }

    /** Legacy prototype fields g80 + g80Rate are mapped to the donation list. */
    private static function normaliseDonations(array $d): array
    {
        $list = array_values(array_filter((array) ($d['donations80G'] ?? []), 'is_array'));
        if (!$list && N::pos($d['g80'] ?? 0) > 0) {
            $list[] = ['amount' => N::pos($d['g80']), 'category' => (($d['g80Rate'] ?? '50') === '100' ? '100_no_limit' : '50_no_limit'), 'mode' => $d['g80Mode'] ?? 'other'];
        }

        return $list;
    }

    /** Head-room left in the popular deductions (used for "save more tax" hints). */
    private static function unused(array $items, array $R, array $ctx): array
    {
        $D = $R['deductions'];
        $c = ($items['80C']['eligible'] ?? 0) + ($items['80CCC']['eligible'] ?? 0) + ($items['80CCD(1)']['eligible'] ?? 0);
        $out = [];
        if ($c < $D['80C_aggregate']) {
            $out['80C'] = $D['80C_aggregate'] - $c;
        }
        if (($items['80CCD(1B)']['eligible'] ?? 0) < $D['80CCD1B']) {
            $out['80CCD(1B)'] = $D['80CCD1B'] - ($items['80CCD(1B)']['eligible'] ?? 0);
        }
        if (isset($items['80D']['breakup'])) {
            $b = $items['80D']['breakup'];
            $left = ($b['self_cap'] - $b['self_allowed']) + ($b['parents_cap'] - $b['parents_allowed']);
            if ($left > 0) {
                $out['80D'] = $left;
            }
        }

        return $out;
    }
}
