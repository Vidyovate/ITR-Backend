<?php

namespace App\Tax\Exempt;

use App\Tax\EntityKinds;
use App\Tax\Num as N;

/** ITR-7 preview, same shape as the other preview builders (sections → rows). */
class ExemptPreviewBuilder
{
    private static function row(string $en, string $hi, mixed $value): ?array
    {
        return ['label' => ['en' => $en, 'hi' => $hi], 'value' => $value, 'code' => null];
    }

    private static function section(string $key, string $en, string $hi, array $rows): array
    {
        return ['key' => $key, 'title' => ['en' => $en, 'hi' => $hi], 'rows' => array_values(array_filter($rows))];
    }

    public static function build(array $b, array $res, array $validation, array $year): array
    {
        $p = (array) $b['profile'];
        $e = (array) $res['exempt'];
        $x = (array) ($b['exempt'] ?? []);
        $r = fn (string $en, string $hi, mixed $v) => self::row($en, $hi, $v);
        $nz = fn (string $en, string $hi, mixed $v) => (is_numeric($v) && (float) $v == 0) ? null : self::row($en, $hi, $v);
        $late = ($validation['filing_status'] ?? '') === 'belated';
        $party = ($p['exemption'] ?? '') === 'sec13A';
        $claim = ['sec11' => 'Sections 11 and 12 (registered u/s 12AB)', 'sec10_23C' => 'Section 10(23C)', 'sec13A' => 'Section 13A (political party)'][$p['exemption'] ?? 'sec11'] ?? '';
        $S = [];

        $reg = (array) ($p['registration'] ?? []);
        $S[] = self::section('part_a', 'Part A – General', 'भाग A – सामान्य', [
            $r('Name', 'नाम', $p['name'] ?? ''),
            $r('PAN', 'PAN', strtoupper((string) ($p['pan'] ?? ''))),
            $r('Status', 'स्थिति', (EntityKinds::LABELS[$res['kind']] ?? ['en' => ''])['en']),
            $r('Date of formation', 'गठन की तारीख', $p['incorporationDate'] ?? ''),
            $r('Address', 'पता', trim(implode(', ', array_filter(array_map(fn ($v) => trim((string) $v), [$p['flatNo'] ?? '', $p['address'] ?? '', $p['locality'] ?? '', $p['city'] ?? '', $p['state'] ?? '', $p['pincode'] ?? '']))))),
            $r('ITR form', 'ITR फ़ॉर्म', 'ITR-7'),
            $r('Assessment / tax year', 'कर निर्धारण / कर वर्ष', $year['label']),
            $r('Filed under section', 'धारा', $party ? '139(4B)' : '139(4A)' . ($late ? ' – after the due date' : '')),
            $r('Exemption claimed', 'दावा की गई छूट', $claim),
            $party ? null : $r('Objects', 'उद्देश्य', ['charitable' => 'Charitable', 'religious' => 'Religious', 'both' => 'Charitable and religious'][$p['objects'] ?? 'charitable'] ?? ''),
            $party ? null : $r('Registration number', 'पंजीकरण संख्या', $reg['number'] ?? ''),
            $party ? null : $r('Valid from / to', 'वैधता', trim(($reg['validFrom'] ?? '') . ' – ' . ($reg['validTo'] ?? ''), ' –')),
            $r('Due date', 'देय तिथि', $validation['due_date'] ?? ''),
            $party ? null : $r('Audit report (10B / 10BB) date / acknowledgement', 'ऑडिट रिपोर्ट (10B / 10BB)', trim(($p['audit']['reportDate'] ?? '') . ' / ' . ($p['audit']['ackNo'] ?? ''), ' /')),
        ]);

        if ($party) {
            $pc = (array) ($x['party'] ?? []);
            $S[] = self::section('sec13a', 'Section 13A conditions', 'धारा 13A की शर्तें', [
                $r('Books of account maintained', 'खाते रखे गए', !empty($pc['booksMaintained']) ? 'Yes' : 'No'),
                $r('Accounts audited by a CA', 'CA से ऑडिट', !empty($pc['audited']) ? 'Yes' : 'No'),
                $r('Contribution report given to the Election Commission', 'चुनाव आयोग को योगदान रिपोर्ट', !empty($pc['contributionReportFiled']) ? 'Yes' . (!empty($pc['reportDate']) ? ' (' . $pc['reportDate'] . ')' : '') : 'No'),
                $r('Cash donations above ₹2,000', '₹2,000 से अधिक नकद दान', N::pos($pc['cashDonationsAbove2000'] ?? 0)),
                $r('Total receipts', 'कुल प्राप्तियाँ', $e['gross_receipts']),
                $r('Exempt u/s 13A', '13A में कर-मुक्त', $e['exempt_income']),
            ]);
        } else {
            $rc = (array) ($x['receipts'] ?? []);
            $S[] = self::section('schedule_vc', 'Schedule VC / AI – Receipts', 'शेड्यूल VC / AI – प्राप्तियाँ', [
                $nz('Voluntary contributions (other than corpus)', 'स्वैच्छिक योगदान (कॉर्पस छोड़कर)', $e['voluntary']),
                $nz('Corpus donations', 'कॉर्पस दान', $e['corpus']),
                $nz('— of which not invested in 11(5) modes', '— जिसमें 11(5) में निवेश नहीं', $e['corpus_not_invested']),
                $nz('Anonymous donations', 'गुमनाम दान', $e['anonymous']),
                $nz('Grants', 'अनुदान', N::pos($rc['grants'] ?? 0)),
                $nz('Fees / charges for services', 'सेवाओं की फ़ीस', N::pos($rc['fees'] ?? 0)),
                $nz('Interest', 'ब्याज', N::pos($rc['interest'] ?? 0)),
                $nz('Dividend', 'डिविडेंड', N::pos($rc['dividend'] ?? 0)),
                $nz('Rent', 'किराया', N::pos($rc['rent'] ?? 0)),
                $nz('Business income incidental to objects', 'उद्देश्यों से जुड़ी बिज़नेस आय', N::pos($rc['businessIncidental'] ?? 0)),
                $nz('Capital gains', 'कैपिटल गेन', N::n($rc['capitalGains'] ?? 0)),
                $nz('Other income', 'अन्य आय', N::pos($rc['other'] ?? 0)),
                $r('Income to be applied', 'उपयोग की जाने वाली आय', $e['income_to_apply']),
            ]);
            $ad = (array) $e['applied_detail'];
            $S[] = self::section('schedule_er_ec', 'Schedule ER / EC – Application of income', 'शेड्यूल ER / EC – आय का उपयोग', [
                $nz('Revenue application', 'राजस्व उपयोग', $ad['revenue']),
                $nz('Capital application', 'पूँजीगत उपयोग', $ad['capital']),
                $nz('Less: out of corpus', 'घटाएँ: कॉर्पस से', -$ad['from_corpus']),
                $nz('Less: out of borrowed funds', 'घटाएँ: कर्ज़ से', -$ad['from_loans']),
                $nz('Less: 30% of expenses without TDS', 'घटाएँ: बिना TDS खर्च का 30%', -$ad['tds_default_disallowed']),
                $nz('Less: cash payments above ₹10,000', 'घटाएँ: ₹10,000 से अधिक नकद', -$ad['cash_disallowed']),
                $nz('Less: applied outside India', 'घटाएँ: भारत से बाहर', -$ad['outside_india']),
                $nz('Donations to other trusts (85% of ' . N::inr($ad['donations_to_trusts']) . ')', 'दूसरे ट्रस्टों को दान (85%)', $ad['donations_counted_85']),
                $nz('Repayment of loan', 'कर्ज़ की वापसी', $ad['loan_repaid']),
                $nz('Corpus restored', 'कॉर्पस वापस भरा', $ad['corpus_restored']),
                $nz('Depreciation', 'डेप्रिसिएशन', $ad['depreciation']),
                $r('Total application', 'कुल उपयोग', $e['applied']),
                $nz('Deemed application (Form 9A)', 'मानित उपयोग (फॉर्म 9A)', $e['deemed_9a']),
                $r('15% set apart', '15% अलग रखी', $e['set_apart_15']),
                $nz('Accumulated u/s 11(2) (Form 10)', '11(2) में संचित (फॉर्म 10)', $e['accumulated']),
                $r('Applied %', 'उपयोग %', $e['applied_pct'] . '%'),
            ]);
            $rows = [];
            foreach ((array) $e['prior_accumulations'] as $row) {
                $rows[] = $r('AY ' . $row['ay'] . ' accumulation (use by AY ' . $row['last_ay'] . ')', 'AY ' . $row['ay'] . ' का संचय', N::inr($row['amount']) . ' · used ' . N::inr($row['utilised']) . ' · left ' . N::inr($row['balance']));
            }
            if ($rows) {
                $S[] = self::section('schedule_i', 'Schedule I – Earlier accumulations', 'शेड्यूल I – पुराने संचय', $rows);
            }
            $S[] = self::section('schedule_115bbi', 'Schedule 115BBI / 115BBC – Income taxed at 30%', 'शेड्यूल 115BBI / 115BBC – 30% पर कर योग्य आय', [
                $r('Income not applied beyond 15%', '15% से अधिक बिना उपयोग आय', $e['shortfall']),
                $nz('Unused earlier accumulation (11(3))', 'पुराना बिना उपयोग संचय (11(3))', $e['lapsed_11_3']),
                $nz('Not exempt due to 13(1)(c) / (d)', '13(1)(c) / (d) के कारण छूट नहीं', $e['violation_13']),
                $r('Specified income u/s 115BBI', '115BBI की निर्दिष्ट आय', $e['specified_income_115BBI']),
                $nz('Anonymous donations taxable u/s 115BBC', '115BBC में कर योग्य गुमनाम दान', $e['anonymous_taxable']),
            ]);
        }

        $n = $res['normal'];
        $S[] = self::section('part_b_tti', 'Part B-TI / TTI – Tax', 'भाग B-TI / TTI – टैक्स', [
            $r('Gross receipts', 'सकल प्राप्तियाँ', $res['gross_total_income']),
            $r('Total income (rounded u/s 288A)', 'कुल आय (288A)', $res['total_income']),
            $r('Tax', 'टैक्स', $n['tax']),
            $nz('Surcharge', 'सरचार्ज', $n['surcharge']),
            $r('Health & education cess @4%', 'स्वास्थ्य व शिक्षा सेस @4%', $n['cess']),
            $r('Tax liability', 'टैक्स देनदारी', $res['net_tax_liability']),
            $r('Interest u/s 234A', 'धारा 234A ब्याज', $res['interest']['234A']['amount']),
            $r('Interest u/s 234B', 'धारा 234B ब्याज', $res['interest']['234B']['amount']),
            $r('Interest u/s 234C', 'धारा 234C ब्याज', $res['interest']['234C']['amount']),
            $r('Fee u/s 234F', 'धारा 234F फीस', $res['fee_234f']),
            $r('TDS', 'TDS', $res['taxes_paid']['tds']),
            $nz('TCS', 'TCS', $res['taxes_paid']['tcs']),
            $r('Advance tax', 'एडवांस टैक्स', $res['taxes_paid']['advance']),
            $r('Self-assessment tax', 'सेल्फ-असेसमेंट टैक्स', $res['taxes_paid']['self_assessment']),
            $res['refund'] > 0 ? $r('Refund (rounded u/s 288B)', 'रिफंड (288B)', $res['refund']) : $r('Tax payable (rounded u/s 288B)', 'देय टैक्स (288B)', $res['payable']),
        ]);

        $bank = (array) ($p['bank'] ?? []);
        $S[] = self::section('bank', 'Bank account (refund)', 'बैंक खाता (रिफंड)', [
            $r('Bank', 'बैंक', $bank['bankName'] ?? ''),
            $r('IFSC', 'IFSC', strtoupper((string) ($bank['ifsc'] ?? ''))),
            $r('Account number', 'खाता संख्या', ($bank['accountNo'] ?? '') !== '' ? str_repeat('X', max(0, strlen((string) $bank['accountNo']) - 4)) . substr((string) $bank['accountNo'], -4) : ''),
        ]);
        $po = (array) ($p['principalOfficer'] ?? []);
        $S[] = self::section('verification', 'Verification', 'सत्यापन', [
            $r('Signed by', 'हस्ताक्षरकर्ता', trim(($po['name'] ?? '') . ' (' . ($po['designation'] ?? '') . ')', ' ()')),
            $r('PAN of the signatory', 'हस्ताक्षरकर्ता का PAN', strtoupper((string) ($po['pan'] ?? ''))),
        ]);

        return [
            'itr_form' => 'ITR-7',
            'regime' => 'exempt',
            'sections' => $S,
            'headline' => ['total_income' => $res['total_income'], 'tax' => $res['net_tax_liability'], 'payable' => $res['payable'], 'refund' => $res['refund']],
            'efiling' => ['available' => false, 'phase' => 2, 'message' => [
                'en' => 'Download the JSON and upload it on incometax.gov.in → e-File → Income Tax Return → Offline mode. An ITR-7 is verified with a digital signature (DSC) of the principal officer / trustee, or EVC where allowed.',
                'hi' => 'JSON डाउनलोड करके incometax.gov.in → e-File → Income Tax Return → Offline मोड में अपलोड करें। ITR-7 प्रधान अधिकारी / ट्रस्टी के डिजिटल सिग्नेचर (DSC) या जहाँ अनुमति हो EVC से सत्यापित होता है।',
            ]],
        ];
    }
}
