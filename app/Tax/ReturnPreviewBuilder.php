<?php

namespace App\Tax;

use App\Tax\Num as N;

/**
 * Step 7: ITR-style preview — Part A, Schedule S, HP, BP (+ financial particulars /
 * balance sheet), OS, CG, VI-A, Part B-TI, Part B-TTI, taxes paid, bank, verification.
 */
class ReturnPreviewBuilder
{
    private static function row(string $en, string $hi, mixed $value, ?string $code = null): array
    {
        return ['label' => ['en' => $en, 'hi' => $hi], 'value' => $value, 'code' => $code];
    }

    private static function section(string $key, string $en, string $hi, array $rows): array
    {
        return ['key' => $key, 'title' => ['en' => $en, 'hi' => $hi], 'rows' => array_values(array_filter($rows))];
    }

    public static function build(array $f, array $res, array $itr, array $validation, array $yearInfo): array
    {
        $p = (array) ($f['personal'] ?? []);
        $inc = (array) ($f['income'] ?? []);
        $a = (array) ($f['answers'] ?? []);
        $r = fn (string $en, string $hi, mixed $v, ?string $c = null) => self::row($en, $hi, $v, $c);
        $sections = [];
        $late = $validation['filing_status'] === 'belated';

        $sections[] = self::section('part_a', 'Part A – General information', 'भाग A – सामान्य जानकारी', [
            $r('Name', 'नाम', $p['name'] ?? ''),
            $r('PAN', 'PAN', strtoupper((string) ($p['pan'] ?? ''))),
            ($f['kind'] ?? '') === 'huf' ? $r('Status', 'स्थिति', 'Hindu Undivided Family (HUF)') : null,
            ($f['kind'] ?? '') === 'huf' ? $r('Date of formation', 'गठन की तारीख', $p['dob'] ?? '') : $r('Date of birth', 'जन्मतिथि', $p['dob'] ?? ''),
            ($f['kind'] ?? '') === 'huf' ? $r('Karta', 'कर्ता', trim(($p['kartaName'] ?? '') . (!empty($p['kartaPan']) ? ' (' . strtoupper($p['kartaPan']) . ')' : ''))) : null,
            $r('Address', 'पता', trim(implode(', ', array_filter(array_map(fn ($v) => trim((string) $v), [$p['flatNo'] ?? '', $p['address'] ?? '', $p['locality'] ?? '', $p['city'] ?? '', $p['state'] ?? '', $p['pincode'] ?? '']))))),
            $r('Mobile / Email', 'मोबाइल / ईमेल', trim(($p['mobile'] ?? '') . ' / ' . ($p['email'] ?? ''), ' /')),
            $r('Residential status', 'आवासीय स्थिति', ['resident' => 'Resident', 'rnor' => 'Resident but not ordinarily resident', 'nri' => 'Non-resident'][TaxCalculator::residency($p)]),
            $r('ITR form', 'ITR फ़ॉर्म', $itr['name']),
            $r('Assessment / tax year', 'कर निर्धारण / कर वर्ष', $yearInfo['label']),
            $r('Filed under section', 'धारा', $late ? '139(4) – Belated' : '139(1) – On or before due date'),
            $r('Tax regime', 'टैक्स व्यवस्था', $res['regime'] === 'new' ? ['en' => 'New regime u/s 115BAC (default)', 'hi' => 'नई व्यवस्था 115BAC (डिफ़ॉल्ट)'] : ['en' => 'Old regime (opted out of 115BAC)', 'hi' => 'पुरानी व्यवस्था (115BAC से बाहर)']),
            $r('Due date', 'अंतिम तारीख', $validation['due_date']),
        ]);

        if (!empty($a['salary']) || $res['salary']['gross'] > 0) {
            $S = $res['salary'];
            $emps = array_values(array_filter((array) ($inc['salary']['employers'] ?? []), 'is_array'));
            $empRows = [];
            if (count($emps) > 1) {
                foreach ($emps as $i => $e) {
                    $n = $i + 1;
                    $label = trim(($e['employer'] ?? '') . (($e['tan'] ?? '') !== '' ? ' (TAN ' . $e['tan'] . ')' : ''));
                    $empRows[] = $r("Employer $n", "नियोक्ता $n", $label);
                    $empRows[] = $r("Employer $n – gross salary", "नियोक्ता $n – कुल वेतन", (float) ($e['gross'] ?? 0));
                    $empRows[] = $r("Employer $n – TDS", "नियोक्ता $n – TDS", (float) ($e['tds'] ?? 0));
                }
            } else {
                $tan = strtoupper(trim((string) ($inc['salary']['employerTan'] ?? ($emps[0]['tan'] ?? ''))));
                $empRows[] = $r('Employer', 'नियोक्ता', trim(($inc['salary']['employer'] ?? '') . ($tan !== '' ? " (TAN $tan)" : '')));
            }
            $sections[] = self::section('schedule_s', 'Schedule S – Salary', 'शेड्यूल S – वेतन', [
                ...$empRows,
                $r('Gross salary', 'कुल वेतन', $S['gross'], '1'),
                $r('Less: exempt allowances u/s 10 (HRA etc.)', 'घटाएँ: धारा 10 में छूट वाले भत्ते (HRA आदि)', $S['exempt_10'], '2'),
                $r('Net salary', 'शुद्ध वेतन', $S['net_salary'], '3'),
                $r('Standard deduction u/s 16(ia)', 'मानक कटौती 16(ia)', $S['standard_deduction'], '4a'),
                $S['professional_tax'] ? $r('Professional tax u/s 16(iii)', 'प्रोफेशनल टैक्स 16(iii)', $S['professional_tax'], '4c') : null,
                $r('Income chargeable under "Salaries"', '"वेतन" शीर्ष में कर योग्य आय', $S['income'], '6'),
            ]);
        }

        $hp = $res['house_property'];
        if ($hp['count'] > 0) {
            $rows = [];
            foreach ($hp['properties'] as $i => $h) {
                $n = $i + 1;
                $rows[] = $r("House $n – type", "मकान $n – प्रकार", ['self' => 'Self-occupied', 'let' => 'Let out', 'deemed' => 'Deemed let out'][$h['type']]);
                if ($h['type'] !== 'self') {
                    $rows[] = $r("House $n – gross rent", "मकान $n – कुल किराया", $h['gross_rent']);
                    $rows[] = $r("House $n – municipal tax", "मकान $n – नगरपालिका टैक्स", $h['municipal_tax']);
                    $rows[] = $r("House $n – annual value", "मकान $n – वार्षिक मूल्य", $h['nav']);
                    $rows[] = $r("House $n – 30% standard deduction", "मकान $n – 30% मानक कटौती", $h['standard_deduction']);
                }
                $rows[] = $r("House $n – interest on borrowed capital u/s 24(b)", "मकान $n – उधार पूँजी पर ब्याज 24(b)", $h['interest']);
                $rows[] = $r("House $n – income", "मकान $n – आय", $h['income']);
            }
            $rows[] = $r('Income from house property (after set-off)', 'हाउस प्रॉपर्टी से आय (सेट-ऑफ के बाद)', $hp['setoff_income']);
            if ($hp['loss_carried_forward'] > 0) {
                $rows[] = $r('HP loss carried forward', 'आगे ले जाया गया HP घाटा', $hp['loss_carried_forward']);
            }
            $sections[] = self::section('schedule_hp', 'Schedule HP – House property', 'शेड्यूल HP – हाउस प्रॉपर्टी', $rows);
        }

        $B = $res['business'];
        $bz = (array) ($inc['business'] ?? []);
        if ($B['mode'] === 'presumptive') {
            $sections[] = self::section('schedule_bp', 'Schedule BP – Presumptive income', 'शेड्यूल BP – अनुमानित आय', [
                $r('Trade name / nature of business', 'व्यापार का नाम / प्रकार', trim(($bz['tradeName'] ?? '') . ' ' . ($bz['nature'] ?? ''))),
                $B['ad_turnover'] ? $r('44AD – turnover via bank / digital', '44AD – बैंक / डिजिटल टर्नओवर', N::r(N::pos($bz['adDigital'] ?? 0)), 'E1a') : null,
                $B['ad_turnover'] ? $r('44AD – turnover in cash', '44AD – नकद टर्नओवर', N::r(N::pos($bz['adCash'] ?? 0)), 'E1b') : null,
                $B['ad_turnover'] ? $r('44AD – presumptive income (6% / 8%, or higher declared)', '44AD – अनुमानित आय (6% / 8% या अधिक घोषित)', $B['ad_income'], 'E2') : null,
                $B['ada_receipts'] ? $r('44ADA – gross receipts', '44ADA – कुल प्राप्तियाँ', $B['ada_receipts'], 'E3') : null,
                $B['ada_receipts'] ? $r('44ADA – presumptive income (50%, or higher declared)', '44ADA – अनुमानित आय (50% या अधिक घोषित)', $B['ada_income'], 'E4') : null,
                $B['ae_income'] ? $r('44AE – goods carriages: presumptive income', '44AE – मालवाहक: अनुमानित आय', $B['ae_income'], 'E5') : null,
                $r('Total business income', 'कुल बिज़नेस आय', $B['total'], 'E8'),
            ]);
            $sections[] = self::financial($bz, 'financial_particulars', 'Financial particulars of business (as on 31 March)', 'बिज़नेस का वित्तीय विवरण (31 मार्च को)');
        } elseif ($B['mode'] === 'regular') {
            $sections[] = self::section('schedule_bp', 'Schedule BP / P&L – Business from books', 'शेड्यूल BP / P&L – खातों से बिज़नेस', [
                $r('Trade name', 'व्यापार का नाम', $bz['tradeName'] ?? ''),
                $r('Turnover / gross receipts', 'टर्नओवर / कुल प्राप्तियाँ', N::r(N::pos($bz['turnover'] ?? 0))),
                $r('Other business income', 'अन्य बिज़नेस आय', N::r(N::pos($bz['otherIncome'] ?? 0))),
                $r('Expenses', 'खर्च', N::r(N::pos($bz['expenses'] ?? 0))),
                $r('Depreciation', 'मूल्यह्रास', N::r(N::pos($bz['depreciation'] ?? 0))),
                $r('Net profit / (loss)', 'शुद्ध लाभ / (हानि)', $B['net']),
                $B['loss_carried_forward'] ? $r('Business loss carried forward', 'आगे ले जाया गया बिज़नेस घाटा', $B['loss_carried_forward']) : null,
                $r('Tax audit u/s 44AB required', 'टैक्स ऑडिट 44AB ज़रूरी', $B['audit_required'] ? ['en' => 'Yes', 'hi' => 'हाँ'] : ['en' => 'No', 'hi' => 'नहीं']),
            ]);
            $sections[] = self::financial($bz, 'balance_sheet', 'Balance sheet (as on 31 March)', 'बैलेंस शीट (31 मार्च को)');
        }

        $O = $res['other_sources'];
        $sections[] = self::section('schedule_os', 'Schedule OS – Other sources', 'शेड्यूल OS – अन्य स्रोत', [
            $r('Savings-account interest', 'सेविंग्स खाते का ब्याज', $O['savings']),
            $r('Deposit (FD / RD) interest', 'जमा (FD / RD) ब्याज', $O['fd']),
            $r('Dividend', 'डिविडेंड', $O['dividend']),
            $O['family_pension'] ? $r('Family pension (less deduction u/s 57(iia))', 'फैमिली पेंशन (57(iia) कटौती के बाद)', $O['family_pension'] - $O['family_pension_deduction']) : null,
            ($O['other'] + $O['custom']) ? $r('Other income', 'अन्य आय', $O['other'] + $O['custom']) : null,
            $O['winnings'] ? $r('Winnings (taxed @30%)', 'जीत (30% पर टैक्स)', $O['winnings']) : null,
            $r('Income from other sources (normal rate)', 'अन्य स्रोतों से आय (सामान्य दर)', $O['income']),
            $O['agricultural'] ? $r('Exempt agricultural income (for rate purpose)', 'छूट प्राप्त कृषि आय (दर हेतु)', $O['agricultural']) : null,
        ]);

        $CG = $res['capital_gains'];
        if (array_sum([$CG['stcg_111a'], $CG['ltcg_112a'], $CG['ltcg_112'], $CG['stcg_slab'], $CG['vda']]) > 0) {
            $sections[] = self::section('schedule_cg', 'Schedule CG – Capital gains', 'शेड्यूल CG – कैपिटल गेन', [
                $r('STCG u/s 111A (listed equity) @20%', 'STCG 111A (लिस्टेड इक्विटी) @20%', $CG['stcg_111a']),
                $r('LTCG u/s 112A (listed equity)', 'LTCG 112A (लिस्टेड इक्विटी)', $CG['ltcg_112a']),
                $r('   of which exempt (₹1.25 lakh)', '   इसमें छूट (₹1.25 लाख)', $CG['ltcg_112a_exempt']),
                $CG['ltcg_112'] ? $r('Other LTCG u/s 112 @12.5%', 'अन्य LTCG 112 @12.5%', $CG['ltcg_112']) : null,
                $CG['stcg_slab'] ? $r('Other STCG (slab rate)', 'अन्य STCG (स्लैब रेट)', $CG['stcg_slab']) : null,
                $CG['vda'] ? $r('Virtual digital assets @30%', 'वर्चुअल डिजिटल एसेट @30%', $CG['vda']) : null,
            ]);
        }

        $via = [];
        foreach ($res['deduction_detail']['items'] as $it) {
            if ($it['claimed'] > 0 || $it['allowed'] > 0) {
                $via[] = $r($it['label']['en'], $it['label']['hi'], $it['allowed'], $it['section']);
            }
        }
        $via[] = $r('Total Chapter VI-A deductions', 'कुल अध्याय VI-A कटौती', $res['deductions']);
        $sections[] = self::section('schedule_via', 'Schedule VI-A – Deductions', 'शेड्यूल VI-A – कटौतियाँ', $via);

        $sections[] = self::section('part_b_ti', 'Part B-TI – Computation of total income', 'भाग B-TI – कुल आय की गणना', [
            $r('Salaries', 'वेतन', $res['salary']['income']),
            $r('House property', 'हाउस प्रॉपर्टी', $hp['setoff_income']),
            $B['total'] ? $r('Business / profession', 'बिज़नेस / प्रोफेशन', $B['total']) : null,
            $r('Capital gains', 'कैपिटल गेन', $CG['stcg_111a'] + $CG['ltcg_112a'] + $CG['ltcg_112'] + $CG['stcg_slab'] + $CG['vda']),
            $r('Other sources', 'अन्य स्रोत', $O['income'] + $O['winnings']),
            $r('Gross total income', 'सकल कुल आय', $res['gross_total_income']),
            $r('Deductions under Chapter VI-A', 'अध्याय VI-A कटौतियाँ', $res['deductions']),
            $r('Total income (rounded u/s 288A)', 'कुल आय (288A अनुसार पूर्णांकित)', $res['total_income']),
            $r('Income taxable at special rates', 'विशेष दर वाली आय', $res['special_income']),
        ]);

        $I = $res['interest'];
        $T = $res['taxes_paid'];
        $sections[] = self::section('part_b_tti', 'Part B-TTI – Tax computation', 'भाग B-TTI – टैक्स गणना', [
            $r('Tax at normal (slab) rates', 'सामान्य (स्लैब) दर पर टैक्स', $res['normal_tax']),
            $r('Tax at special rates', 'विशेष दर पर टैक्स', $res['special_tax']),
            $r('Rebate u/s 87A', 'छूट 87A', $res['rebate_87a']),
            $r('Surcharge', 'सरचार्ज', $res['surcharge']),
            $r('Health & education cess @4%', 'स्वास्थ्य व शिक्षा सेस @4%', $res['cess']),
            $r('Gross tax liability', 'सकल टैक्स देनदारी', $res['gross_tax_liability']),
            $res['relief_89'] ? $r('Relief u/s 89', 'राहत 89', $res['relief_89']) : null,
            $r('Interest u/s 234A', 'ब्याज 234A', $I['234A']['amount']),
            $r('Interest u/s 234B', 'ब्याज 234B', $I['234B']['amount']),
            $r('Interest u/s 234C', 'ब्याज 234C', $I['234C']['amount']),
            $r('Fee u/s 234F', 'फीस 234F', $res['fee_234f']),
            $r('Total tax, interest & fee', 'कुल टैक्स, ब्याज व फीस', $res['total_tax_and_interest']),
            $r('TDS', 'TDS', $T['tds']),
            $r('TCS', 'TCS', $T['tcs']),
            $r('Advance tax', 'एडवांस टैक्स', $T['advance_tax']),
            $r('Self-assessment tax', 'सेल्फ-असेसमेंट टैक्स', $T['self_assessment']),
            $r('Total taxes paid', 'कुल भुगतान किया टैक्स', $T['total']),
            $res['balance'] >= 0 ? $r('Amount payable (rounded u/s 288B)', 'देय राशि (288B अनुसार पूर्णांकित)', $res['payable']) : $r('Refund (rounded u/s 288B)', 'रिफंड (288B अनुसार पूर्णांकित)', $res['refund']),
        ]);

        $bank = (array) ($p['bank'] ?? []);
        $acc = (string) ($bank['accountNo'] ?? ($p['accountNo'] ?? ''));
        $sections[] = self::section('bank', 'Bank account (refund)', 'बैंक खाता (रिफंड)', [
            $r('Bank', 'बैंक', $bank['bankName'] ?? ''),
            $r('IFSC', 'IFSC', strtoupper((string) ($bank['ifsc'] ?? ($p['ifsc'] ?? '')))),
            $r('Account number', 'खाता संख्या', $acc !== '' ? str_repeat('X', max(0, strlen($acc) - 4)) . substr($acc, -4) : ''),
        ]);

        $sections[] = self::section('verification', 'Verification', 'सत्यापन', [
            $r('I, ' . ($p['name'] ?? '…') . ', solemnly declare that the information given in this return is correct and complete.', 'मैं, ' . ($p['name'] ?? '…') . ', सत्यनिष्ठा से घोषणा करता/करती हूँ कि इस रिटर्न में दी गई जानकारी सही और पूर्ण है।', null),
            $r('Place', 'स्थान', $p['city'] ?? ''),
        ]);

        return [
            'itr_form' => $itr['type'],
            'regime' => $res['regime'],
            'sections' => $sections,
            'headline' => [
                'total_income' => $res['total_income'],
                'tax' => $res['net_tax_liability'],
                'payable' => $res['payable'],
                'refund' => $res['refund'],
            ],
            'efiling' => ['available' => false, 'phase' => 2, 'message' => ['en' => 'Direct e-filing through ERI unlocks in Phase 2. For now download the JSON and upload it on incometax.gov.in → e-File → Income Tax Return → Offline mode.', 'hi' => 'ERI से सीधी ई-फाइलिंग फेज़ 2 में खुलेगी। अभी JSON डाउनलोड करें और incometax.gov.in → e-File → Income Tax Return → Offline मोड में अपलोड करें।']],
        ];
    }

    private static function financial(array $bz, string $key, string $en, string $hi): array
    {
        $v = fn (string $k) => N::r(N::pos($bz[$k] ?? 0));

        return self::section($key, $en, $hi, [
            self::row('Proprietor capital', 'मालिक की पूँजी', $v('capital')),
            self::row('Loans', 'ऋण', $v('loans')),
            self::row('Sundry creditors', 'लेनदार', $v('creditors')),
            self::row('Fixed assets', 'स्थायी संपत्ति', $v('fixedAssets')),
            self::row('Closing stock / inventory', 'अंतिम स्टॉक', $v('stock')),
            self::row('Sundry debtors', 'देनदार', $v('debtors')),
            self::row('Balance with banks', 'बैंक शेष', $v('bankBalance')),
            self::row('Cash in hand', 'नकद शेष', $v('cashInHand')),
        ]);
    }
}
