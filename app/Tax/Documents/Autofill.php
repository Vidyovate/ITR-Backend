<?php

namespace App\Tax\Documents;

use App\Tax\BusinessCalculator;
use App\Tax\Num as N;

/**
 * Builds income + deduction schedules from extracted document data.
 * Every auto-filled field remembers its source ("src") so the UI can show ⚡ badges.
 */
class Autofill
{
    public const USABLE = ['extracted', 'confirmed'];

    public static function build(array $f): array
    {
        $docs = (array) ($f['docs'] ?? []);
        $got = fn (string $id) => in_array($docs[$id]['status'] ?? null, self::USABLE, true) ? (array) ($docs[$id]['data'] ?? []) : null;
        $f16 = $got('form16');
        $as26 = $got('form26as');
        $ais = $got('ais');
        $rent = $got('rent');
        $hl = $got('homeloan');
        $inv = $got('inv80c');
        $hlt = $got('health');
        $bank = $got('bank');
        $don = $got('donation');
        $cgs = $got('cg');
        $bb = $got('bizbank');
        $bk = $got('books');
        $gst = $got('gst');
        $slip = $got('salaryslip');
        // several Form 16s (job change) → one row per employer for Schedule TDS-1
        $employers = array_values(array_filter(array_map(fn ($e) => [
            'employer' => $e['employer'] ?? '', 'tan' => strtoupper((string) ($e['tan'] ?? '')),
            'gross' => N::n($e['grossSalary'] ?? 0), 'tds' => N::n($e['tds'] ?? 0),
        ], (array) ($f16['_items'] ?? ($f16 ? [$f16] : []))), fn ($e) => $e['gross'] > 0 || $e['tds'] > 0 || $e['tan'] !== ''));
        $a = (array) ($f['answers'] ?? []);
        $src = [];

        // first non-null candidate wins: [value, source]
        $pick = function (string $key, array ...$cands) use (&$src) {
            foreach ($cands as [$val, $from]) {
                if ($val !== null && $val !== '') {
                    $src[$key] = $from;

                    return is_numeric($val) ? (float) $val : $val;
                }
            }

            return 0;
        };

        $income = [
            'salary' => !empty($a['salary']) ? [
                'employer' => $f16['employer'] ?? ($slip['employer'] ?? ''),
                'employerTan' => $f16['tan'] ?? '',
                'employers' => $employers,
                'gross' => $pick('salary.gross', [$f16['grossSalary'] ?? null, count($employers) > 1 ? count($employers) . ' Form 16s' : 'Form 16'], [$slip['grossSalary'] ?? null, 'Salary slips'], [$ais['salary'] ?? null, 'AIS']),
                'basic' => $pick('salary.basic', [$f16['basic'] ?? null, 'Form 16'], [$slip['basic'] ?? null, 'Salary slips']),
                'perquisites' => $pick('salary.perquisites', [$f16['perquisites'] ?? null, 'Form 16']),
                'hraReceived' => $pick('salary.hraReceived', [$f16['hraReceived'] ?? null, 'Form 16'], [$slip['hraReceived'] ?? null, 'Salary slips']),
                'rentPaid' => $pick('salary.rentPaid', [$rent['annualRent'] ?? (isset($rent['monthlyRent']) ? $rent['monthlyRent'] * 12 : null), 'Rent receipts']),
                'city' => $rent['city'] ?? '',
                'metro' => $rent ? in_array(strtolower(trim((string) ($rent['city'] ?? ''))), ['mumbai', 'delhi', 'new delhi', 'kolkata', 'chennai'], true) : false,
                'landlordPan' => $rent['landlordPan'] ?? '',
                'profTax' => $pick('salary.profTax', [$f16['profTax'] ?? null, 'Form 16'], [$slip['profTax'] ?? null, 'Salary slips']),
            ] : null,
            'houseProperty' => (empty($a['houseProperty']) || $a['houseProperty'] === 'none')
                ? ['type' => 'none']
                : ['type' => 'self', 'interest' => $pick('hp.interest', [$hl['interest'] ?? null, 'Home loan cert.']), 'rent' => 0, 'municipalTax' => 0, 'lender' => $hl['lender'] ?? ''],
            'otherSources' => [
                'savings' => $pick('os.savings', [$bank['savings'] ?? null, 'Bank cert.'], [$ais['savingsInterest'] ?? null, 'AIS']),
                'fd' => $pick('os.fd', [$bank['fd'] ?? null, 'Bank cert.'], [$ais['fdInterest'] ?? null, 'AIS']),
                'dividend' => $pick('os.dividend', [$ais['dividend'] ?? null, 'AIS']),
                'other' => 0,
            ],
            'capitalGains' => [
                'ltcg112A' => $pick('cg.ltcg112A', [$cgs['ltcg112A'] ?? null, 'CG statement'], [!empty($a['capitalGains']) ? ($ais['ltcg112A'] ?? null) : null, 'AIS']),
                'stcg111A' => $pick('cg.stcg111A', [$cgs['stcg111A'] ?? null, 'CG statement'], [!empty($a['capitalGains']) ? ($ais['stcg111A'] ?? null) : null, 'AIS']),
                'ltcgOther' => $pick('cg.ltcgOther', [$cgs['ltcgOther'] ?? null, 'CG statement']),
                'stcgOther' => $pick('cg.stcgOther', [$cgs['stcgOther'] ?? null, 'CG statement']),
            ],
            'taxesPaid' => [
                'tdsSalary' => $pick('tp.tdsSalary', [$as26['tdsSalary'] ?? null, '26AS'], [$f16['tds'] ?? null, 'Form 16'], [$slip['tds'] ?? null, 'Salary slips']),
                'tdsOther' => $pick('tp.tdsOther', [$as26 ? N::n($as26['tdsBank'] ?? 0) + N::n($as26['tdsBusiness'] ?? 0) + N::n($as26['tdsOther'] ?? 0) : null, '26AS'], [$bank['tds'] ?? null, 'Bank cert.']),
                'tcs' => $pick('tp.tcs', [$as26['tcs'] ?? null, '26AS']),
                'advanceTax' => $pick('tp.advanceTax', [$as26['advanceTax'] ?? null, '26AS']),
                'selfAssessment' => $pick('tp.selfAssessment', [$as26['selfAssessment'] ?? null, '26AS']),
            ],
            'custom' => [],
            'business' => null,
        ];

        $biz = $a['business'] ?? 'none';
        if ($biz === 'presumptive') {
            $prof194J = N::n($ais['professionalFees194J'] ?? 0);
            $income['business'] = array_merge(BusinessCalculator::empty(), [
                'gstin' => $gst['gstin'] ?? '',
                'nature' => ($prof194J > 0 || N::n($bb['professionalDigital'] ?? 0) > 0) ? 'Professional / freelance services' : '',
                'adDigital' => $pick('b.adDigital', [N::n($bb['businessDigital'] ?? 0) ?: null, 'Bank statement']),
                'adCash' => $pick('b.adCash', [N::n($bb['businessCash'] ?? 0) ?: null, 'Bank statement']),
                'adaReceipts' => $pick('b.adaReceipts', [$bb ? (N::n($bb['professionalDigital'] ?? 0) + N::n($bb['professionalCash'] ?? 0)) ?: null : null, 'Bank statement'], [$prof194J ?: null, 'AIS']),
                'adaCash' => $pick('b.adaCash', [$bb['professionalCash'] ?? null, 'Bank statement']),
                'bankBalance' => $pick('b.bankBalance', [$bb['closingBalance'] ?? null, 'Bank statement']),
            ]);
        } elseif ($biz === 'regular') {
            $income['business'] = array_merge(BusinessCalculator::empty(), [
                'tradeName' => $bk['tradeName'] ?? '', 'gstin' => $gst['gstin'] ?? '',
                'nature' => $bk ? 'As per books' : '',
                'turnover' => $pick('b.turnover', [$bk['turnover'] ?? null, 'P&L'], [$gst['turnover'] ?? null, 'GST']),
                'turnoverCash' => $pick('b.turnoverCash', [$bk['turnoverCash'] ?? null, 'P&L']),
                'otherIncome' => $pick('b.otherIncome', [$bk['otherIncome'] ?? null, 'P&L']),
                'expenses' => $pick('b.expenses', [$bk['expenses'] ?? null, 'P&L']),
                'depreciation' => $pick('b.depreciation', [$bk['depreciation'] ?? null, 'P&L']),
                'debtors' => $pick('b.debtors', [$bk['debtors'] ?? null, 'Balance sheet']),
                'creditors' => $pick('b.creditors', [$bk['creditors'] ?? null, 'Balance sheet']),
                'stock' => $pick('b.stock', [$bk['stock'] ?? null, 'Balance sheet']),
                'cashInHand' => $pick('b.cashInHand', [$bk['cashInHand'] ?? null, 'Balance sheet']),
                'capital' => $pick('b.capital', [$bk['capital'] ?? null, 'Balance sheet']),
                'loans' => $pick('b.loans', [$bk['loans'] ?? null, 'Balance sheet']),
                'fixedAssets' => $pick('b.fixedAssets', [$bk['fixedAssets'] ?? null, 'Balance sheet']),
                'bankBalance' => $pick('b.bankBalance', [$bk['bankBalance'] ?? null, 'Balance sheet']),
            ]);
        }

        $deductions = [
            'epf' => $pick('d.epf', [$f16['epf'] ?? null, 'Form 16'], [$slip['epf'] ?? null, 'Salary slips']),
            'ppf' => $pick('d.ppf', [$inv['ppf'] ?? null, '80C proofs']),
            'elss' => $pick('d.elss', [$inv['elss'] ?? null, '80C proofs']),
            'lic' => $pick('d.lic', [$inv['lic'] ?? null, '80C proofs']),
            'tuitionFees' => $pick('d.tuitionFees', [$inv['tuitionFees'] ?? null, '80C proofs']),
            'homeLoanPrincipal' => $pick('d.homeLoanPrincipal', [$hl['principal'] ?? null, 'Home loan cert.']),
            'other80C' => 0,
            'ccd1b' => $pick('d.ccd1b', [$inv['nps'] ?? null, '80C proofs']),
            'ccd2' => $pick('d.ccd2', [$f16['employerNps'] ?? null, 'Form 16'], [$slip['employerNps'] ?? null, 'Salary slips']),
            'd80Self' => $pick('d.d80Self', [$hlt['self'] ?? null, '80D receipts']),
            'd80Parents' => $pick('d.d80Parents', [$hlt['parents'] ?? null, '80D receipts']),
            'parentsSenior' => $hlt ? (bool) ($hlt['parentsSenior'] ?? false) : false,
            'd80PaidInCash' => $hlt ? (bool) ($hlt['paidInCash'] ?? false) : false,
            'donations80G' => array_values(array_map(fn ($x) => [
                'amount' => N::n($x['amount'] ?? 0),
                'category' => N::n($x['rate'] ?? 50) >= 100 ? '100_no_limit' : '50_no_limit',
                'mode' => strtolower((string) ($x['mode'] ?? 'other')) === 'cash' ? 'cash' : 'other',
                'name' => $x['trustName'] ?? '', 'pan' => $x['trustPan'] ?? '',
            ], array_filter((array) ($don['_items'] ?? ($don ? [$don] : [])), fn ($x) => N::n($x['amount'] ?? 0) > 0))),
            'e80' => 0,
        ];
        if ($don) {
            $src['d.donations80G'] = '80G receipt';
        }

        return ['income' => $income, 'deductions' => $deductions, 'src' => $src];
    }

    /**
     * Merge auto-filled values into existing user data. Existing non-zero values
     * the user typed are kept unless $overwrite = true.
     */
    public static function merge(?array $current, ?array $auto, bool $overwrite = false): ?array
    {
        if ($auto === null) {
            return $current;
        }
        if ($current === null || $overwrite) {
            return $overwrite && is_array($current) ? array_replace_recursive($current, $auto) : $auto;
        }
        foreach ($auto as $k => $v) {
            $cur = $current[$k] ?? null;
            if (is_array($v) && is_array($cur) && !array_is_list($v)) {
                $current[$k] = self::merge($cur, $v, false);
            } elseif ($cur === null || $cur === '' || $cur === 0 || $cur === 0.0 || $cur === '0' || $cur === [] || ($k === 'type' && $cur === 'none') || $k === 'employers') {
                $current[$k] = $v;
            }
        }

        return $current;
    }
}
