<?php

namespace App\Tax\Exempt;

use App\Tax\Corporate\CorporateCalculator;
use App\Tax\InterestCalculator;
use App\Tax\Num as N;

/**
 * ITR-7 tax engine for trusts / institutions claiming exemption (sections 11-12 and 10(23C)) and
 * political parties (section 13A). Pure PHP, no Laravel.
 *
 * Trusts / institutions (Part B-TI B1 of the AY 2026-27 utility, simplified):
 *   income to be applied = voluntary contributions (other than corpus) + other income of the trust
 *                          − anonymous donations taxed u/s 115BBC (+ corpus not invested in 11(5) modes)
 *   application          = revenue + capital application (− part out of corpus / borrowed funds,
 *                          − 30% of expenses without TDS, − cash payments above ₹10,000)
 *                          + 85% of donations to other registered trusts + loan repaid + corpus restored
 *                          + depreciation allowed + deemed application (Form 9A)
 *   15% may be set apart; more can be accumulated for up to 5 years with Form 10 filed by the due date
 *   specified income u/s 115BBI (30%) = shortfall beyond 15% not validly accumulated
 *                          + earlier accumulations not used within the period (11(3))
 *                          + income not exempt because of section 13(1)(c)/(d)
 *   anonymous donations u/s 115BBC (30%) = above the higher of 5% of total donations or ₹1 lakh
 *                          (not for a wholly religious trust)
 *
 * Political parties: the whole income is exempt when the 13A conditions are met (books, audit,
 * contribution report to the Election Commission, no donation above ₹2,000 except by banking channel,
 * return by the due date); otherwise it is all taxable as an AOP.
 */
class ExemptCalculator
{
    public static function compute(array $b, array $R, array $IR, array $ctx): array
    {
        $p = (array) ($b['profile'] ?? []);
        $x = (array) ($b['exempt'] ?? []);
        $rc = (array) ($x['receipts'] ?? []);
        $ap = (array) ($x['application'] ?? []);
        $E = $R['exempt'];
        $fy = (int) $ctx['fy_start'];
        $ay = $fy + 1;
        $due = (string) ($ctx['due_date'] ?? '9999-12-31');
        $late = ($ctx['filing_date'] ?? '') > $due;
        $regime = (string) ($p['exemption'] ?? 'sec11');
        $party = $regime === 'sec13A';
        $notes = [];
        $num = fn (array $a, string $k) => N::pos($a[$k] ?? 0);

        // ---------------- receipts ----------------
        $voluntary = $num($rc, 'voluntary');
        $corpus = $num($rc, 'corpus');
        $corpusNotInvested = min($corpus, $num($rc, 'corpusNotInvested'));
        $anonymous = $num($rc, 'anonymous');
        $otherIncome = $num($rc, 'grants') + $num($rc, 'fees') + $num($rc, 'interest') + $num($rc, 'dividend') + $num($rc, 'rent')
            + $num($rc, 'businessIncidental') + N::n($rc['capitalGains'] ?? 0) + $num($rc, 'other');
        $donationsTotal = $voluntary + $corpus + $anonymous;
        $gross = $voluntary + $anonymous + $otherIncome;            // corpus and agricultural income are outside

        if ($party) {
            return self::party($b, $R, $IR, $ctx, $p, $x, $gross + $corpus, $late);
        }

        // ---------------- 115BBC anonymous donations ----------------
        $religious = ($p['objects'] ?? 'charitable') === 'religious';
        $anonFree = max($E['anonymous_min'], $E['anonymous_pct'] * $donationsTotal);
        $anonTaxable = $religious ? 0 : max(0, $anonymous - $anonFree);
        if ($religious && $anonymous > 0) {
            $notes[] = ['en' => 'Anonymous donations of a wholly religious trust are not taxed u/s 115BBC.', 'hi' => 'पूरी तरह धार्मिक ट्रस्ट के गुमनाम दान पर 115BBC का टैक्स नहीं लगता।'];
        }

        // ---------------- income to be applied ----------------
        $income = max(0, $gross - $anonTaxable + $corpusNotInvested);
        $required = $income * (1 - $E['set_apart_pct']);             // 85%
        $setApart = $income * $E['set_apart_pct'];                    // 15% (Part B-TI 6v)

        // ---------------- application ----------------
        $revenue = $num($ap, 'revenue');
        $capital = $num($ap, 'capital');
        $donTrusts = $num($ap, 'donationsToTrusts');
        $fromCorpus = min($revenue + $capital, $num($ap, 'fromCorpus'));
        $fromLoans = min(max(0, $revenue + $capital - $fromCorpus), $num($ap, 'fromLoans'));
        $tdsDefault = $num($ap, 'tdsDefault') * $E['tds_default_disallow'];      // 40(a)(ia): 30%
        $cash = $num($ap, 'cashOver10000');                                        // 40A(3)
        $outside = $num($ap, 'outsideIndia');                                      // without CBDT approval
        $depreciation = $num($ap, 'depreciation');
        $donApplied = $donTrusts * $E['donation_to_trust_pct'];                   // 85% (Explanation 2 to 11(1))
        $applied = max(0, $revenue + $capital - $fromCorpus - $fromLoans - $tdsDefault - $cash - $outside)
            + $donApplied + $num($ap, 'loanRepaid') + $num($ap, 'corpusRestored') + $depreciation;

        $d9a = (array) ($x['deemed9A'] ?? []);
        $f9aOk = !empty($d9a['filedDate']) && (string) $d9a['filedDate'] <= $due;
        $deemed = $f9aOk ? min($num($d9a, 'amount'), max(0, $required - $applied)) : 0;

        $acc = (array) ($x['accumulation'] ?? []);
        $f10Ok = !empty($acc['form10Date']) && (string) $acc['form10Date'] <= $due;
        $accAsked = $num($acc, 'amount');
        $accAllowed = $f10Ok ? min($accAsked, max(0, $required - $applied - $deemed)) : 0;

        $shortfall = max(0, $required - $applied - $deemed - $accAllowed);
        $excess = max(0, $applied + $deemed - $income);

        // ---------------- earlier accumulations (11(3)) ----------------
        $lapsed = 0;
        $prior = [];
        foreach ((array) ($x['priorAccumulations'] ?? []) as $row) {
            $from = (int) ($row['ay'] ?? 0);
            $amt = N::pos($row['amount'] ?? 0);
            $used = min($amt, N::pos($row['utilised'] ?? 0));
            $deadlineAy = $from + $E['accumulation_years'];           // to be used by the end of this AY's previous year
            $taxNow = $from > 0 && $ay > $deadlineAy && empty($row['taxedEarlier']) ? $amt - $used : 0;
            $lapsed += $taxNow;
            $prior[] = ['ay' => $from, 'amount' => N::r($amt), 'utilised' => N::r($used), 'balance' => N::r($amt - $used),
                'last_ay' => $deadlineAy, 'taxed_now' => N::r($taxNow), 'expires_next_year' => $ay === $deadlineAy && $amt - $used > 0];
        }
        $violation = $num($x, 'violation13');
        $specified = $shortfall + $lapsed + $violation;

        // ---------------- tax ----------------
        $ti = N::nearest($specified + $anonTaxable, 10);
        $rate = $E['rate'];
        $tax = N::r($specified * $rate) + N::r($anonTaxable * $rate);
        $sur = CorporateCalculator::personSurcharge('old', [], $R, $ti, ['tax' => $tax, 'special_detail' => []],
            fn (float $inc) => ['tax' => $inc * $rate, 'special_detail' => []]);
        $cess = N::r(($tax + $sur['amount']) * $R['cess']);
        $total = $tax + $sur['amount'] + $cess;
        if ($excess > 0) {
            $notes[] = ['en' => 'Application is more than the income of the year. The excess cannot be set off against next year\'s income (Explanation 5 to section 11(1)).', 'hi' => 'उपयोग इस वर्ष की आय से अधिक है। यह अतिरिक्त राशि अगले वर्ष की आय से सेट-ऑफ़ नहीं हो सकती (धारा 11(1) का स्पष्टीकरण 5)।'];
        }

        $exempt = [
            'regime' => $regime,
            'gross_receipts' => N::r($gross + $corpus),
            'voluntary' => N::r($voluntary), 'corpus' => N::r($corpus), 'corpus_not_invested' => N::r($corpusNotInvested),
            'anonymous' => N::r($anonymous), 'anonymous_free' => N::r($religious ? $anonymous : min($anonymous, $anonFree)), 'anonymous_taxable' => N::r($anonTaxable),
            'other_income' => N::r($otherIncome),
            'income_to_apply' => N::r($income), 'required_85' => N::r($required), 'set_apart_15' => N::r($setApart),
            'applied' => N::r($applied), 'applied_detail' => [
                'revenue' => N::r($revenue), 'capital' => N::r($capital), 'from_corpus' => N::r($fromCorpus), 'from_loans' => N::r($fromLoans),
                'tds_default_disallowed' => N::r($tdsDefault), 'cash_disallowed' => N::r($cash), 'outside_india' => N::r($outside),
                'donations_to_trusts' => N::r($donTrusts), 'donations_counted_85' => N::r($donApplied),
                'loan_repaid' => N::r($num($ap, 'loanRepaid')), 'corpus_restored' => N::r($num($ap, 'corpusRestored')), 'depreciation' => N::r($depreciation),
            ],
            'applied_pct' => $income > 0 ? round(($applied + $deemed) / $income * 100, 1) : 100.0,
            'deemed_9a' => N::r($deemed), 'form9a_in_time' => $f9aOk,
            'accumulated' => N::r($accAllowed), 'accumulation_asked' => N::r($accAsked), 'form10_in_time' => $f10Ok,
            'shortfall' => N::r($shortfall), 'excess_application' => N::r($excess),
            'prior_accumulations' => $prior, 'lapsed_11_3' => N::r($lapsed), 'violation_13' => N::r($violation),
            'specified_income_115BBI' => N::r($specified),
            'tax_115BBI' => N::r($specified * $rate), 'tax_115BBC' => N::r($anonTaxable * $rate),
        ];

        return self::finish($b, $IR, $ctx, $ti, $tax, $sur, $cess, $total, $gross + $corpus, $exempt, $notes, $late, ['rate' => $rate]);
    }

    /** Political party (13A). */
    private static function party(array $b, array $R, array $IR, array $ctx, array $p, array $x, float $gross, bool $late): array
    {
        $pc = (array) ($x['party'] ?? []);
        $broken = [];
        if (empty($pc['booksMaintained'])) {
            $broken[] = ['en' => 'books of account are not maintained', 'hi' => 'खाते नहीं रखे गए'];
        }
        if (empty($pc['audited'])) {
            $broken[] = ['en' => 'accounts are not audited by a chartered accountant', 'hi' => 'खातों का CA से ऑडिट नहीं हुआ'];
        }
        if (empty($pc['contributionReportFiled'])) {
            $broken[] = ['en' => 'the report of contributions above ₹20,000 was not given to the Election Commission', 'hi' => '₹20,000 से अधिक के योगदान की रिपोर्ट चुनाव आयोग को नहीं दी गई'];
        }
        if (N::pos($pc['cashDonationsAbove2000'] ?? 0) > 0) {
            $broken[] = ['en' => 'donations above ₹2,000 were received in cash', 'hi' => '₹2,000 से अधिक का दान नकद लिया गया'];
        }
        if ($late) {
            $broken[] = ['en' => 'the return is filed after the due date', 'hi' => 'रिटर्न देय तिथि के बाद भरा जा रहा है'];
        }
        $exemptOk = !$broken;
        $ti = $exemptOk ? 0 : N::nearest($gross, 10);
        // when the exemption is lost, the party is taxed like an AOP (new regime slabs)
        $tax = $exemptOk ? 0 : N::r(CorporateCalculator::slabTax($ti, $IR['slabs']['new']));
        $sur = $exemptOk ? ['amount' => 0, 'rate' => 0, 'marginal_relief' => 0]
            : CorporateCalculator::personSurcharge('new', [], $R, $ti, ['tax' => $tax, 'special_detail' => []],
                fn (float $inc) => ['tax' => CorporateCalculator::slabTax($inc, $IR['slabs']['new']), 'special_detail' => []]);
        $cess = N::r(($tax + $sur['amount']) * $R['cess']);
        $exempt = [
            'regime' => 'sec13A', 'gross_receipts' => N::r($gross), 'exemption_available' => $exemptOk, 'conditions_broken' => $broken,
            'exempt_income' => $exemptOk ? N::r($gross) : 0,
            'cash_donations_above_2000' => N::r(N::pos($pc['cashDonationsAbove2000'] ?? 0)),
            'specified_income_115BBI' => 0, 'anonymous_taxable' => 0,
        ];
        $notes = $exemptOk ? [] : [['en' => 'The 13A exemption is lost, so the whole income is taxed.', 'hi' => '13A की छूट नहीं मिलेगी, इसलिए पूरी आय पर टैक्स लगेगा।']];

        return self::finish($b, $IR, $ctx, $ti, $tax, $sur, $cess, $tax + $sur['amount'] + $cess, $gross, $exempt, $notes, $late, ['rate' => 0]);
    }

    private static function finish(array $b, array $IR, array $ctx, float $ti, float $tax, array $sur, float $cess, float $total, float $gross, array $exempt, array $notes, bool $late, array $extra): array
    {
        $fy = (int) $ctx['fy_start'];
        $t = (array) ($b['taxes'] ?? []);
        $adv = array_values(array_filter((array) ($t['advance'] ?? []), fn ($x) => N::pos($x['amount'] ?? 0) > 0));
        $sat = array_values(array_filter((array) ($t['selfAssessment'] ?? []), fn ($x) => N::pos($x['amount'] ?? 0) > 0));
        $tds = N::pos($t['tds'] ?? 0);
        $tcs = N::pos($t['tcs'] ?? 0);
        $interest = InterestCalculator::compute([
            'tax' => $total, 'tds' => $tds, 'tcs' => $tcs, 'advance_payments' => $adv, 'sat_payments' => $sat,
            'due_date' => $ctx['due_date'], 'filing_date' => $ctx['filing_date'], 'fy_start' => $fy,
            'presumptive' => false, 'advance_tax_exempt' => false, 'total_income' => $ti, 'gti' => $ti, 'basic_exemption' => 0,
        ], $IR);
        $advTotal = array_sum(array_map(fn ($x) => N::pos($x['amount'] ?? 0), $adv));
        $satTotal = array_sum(array_map(fn ($x) => N::pos($x['amount'] ?? 0), $sat));
        $paid = $tds + $tcs + $advTotal + $satTotal;
        $balance = $total + $interest['total_interest'] + $interest['234F'] - $paid;

        return [
            'kind' => (string) ($ctx['kind'] ?? 'trust'),
            'form' => 'ITR-7',
            'regime' => 'exempt',
            'exempt' => $exempt,
            'business' => ['income' => 0, 'lines' => [], 'pbt' => 0, 'book_depreciation' => 0, 'tax_depreciation' => 0, 'partners' => null],
            'gross_total_income' => N::r($gross),
            'deductions' => ['by_section' => [], 'total' => 0, 'donations' => [], 'cap' => 0],
            'total_income' => $ti,
            'normal' => ['income_at_normal_rate' => $ti, 'rate' => $extra['rate'], 'tax_normal' => N::r($tax), 'tax_special' => 0, 'special_detail' => [],
                'tax' => N::r($tax), 'surcharge' => $sur['amount'], 'surcharge_rate' => $sur['rate'], 'marginal_relief' => $sur['marginal_relief'],
                'cess' => $cess, 'total' => N::r($total)],
            'alternate' => ['type' => null, 'applicable' => false, 'total' => 0, 'credit_created' => 0, 'credit_used' => 0],
            'tax_liability' => N::r($total),
            'credit_used' => 0,
            'net_tax_liability' => N::r($total),
            'interest' => $interest,
            'fee_234f' => $interest['234F'],
            'taxes_paid' => ['tds' => N::r($tds), 'tcs' => N::r($tcs), 'advance' => N::r($advTotal), 'self_assessment' => N::r($satTotal), 'total' => N::r($paid)],
            'balance' => N::r($balance),
            'payable' => $balance > 0 ? N::nearest($balance, 10) : 0,
            'refund' => $balance < 0 ? N::nearest(-$balance, 10) : 0,
            'late' => $late,
            'notes' => $notes,
        ];
    }
}
