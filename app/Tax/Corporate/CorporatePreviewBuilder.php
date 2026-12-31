<?php

namespace App\Tax\Corporate;

use App\Tax\Num as N;

/**
 * ITR-6 / ITR-5 style preview: same shape as App\Tax\ReturnPreviewBuilder
 * (sections → rows of label / value) so the Summary screen and the PDF work unchanged.
 */
class CorporatePreviewBuilder
{
    private static function row(string $en, string $hi, mixed $value, ?string $code = null): ?array
    {
        return ['label' => ['en' => $en, 'hi' => $hi], 'value' => $value, 'code' => $code];
    }

    private static function section(string $key, string $en, string $hi, array $rows): array
    {
        return ['key' => $key, 'title' => ['en' => $en, 'hi' => $hi], 'rows' => array_values(array_filter($rows))];
    }

    public static function build(array $b, array $res, array $validation, array $year): array
    {
        $p = (array) $b['profile'];
        $kind = $res['kind'];
        $firm = $kind !== 'company';        // ITR-5 entities
        $isFirm = $kind === 'firm';
        $person = CorporateCalculator::isPerson($kind);
        $form = $firm ? 'ITR-5' : 'ITR-6';
        $statusText = match ($kind) {
            'company' => (($p['domestic'] ?? true) ? 'Domestic company' : 'Foreign company') . (($p['entityType'] ?? '') === 'public' ? ' (public)' : ' (private)'),
            'firm' => ($p['entityType'] ?? '') === 'llp' ? 'Limited Liability Partnership' : 'Partnership firm',
            'aop' => ($p['entityType'] ?? '') === 'society' ? 'AOP – registered society' : 'Association of persons (AOP)',
            'boi' => 'Body of individuals (BOI)',
            'ajp' => 'Artificial juridical person',
            'local' => 'Local authority',
            'trust' => 'Trust (not claiming exemption)',
            default => $kind,
        };
        $r = fn (string $en, string $hi, mixed $v, ?string $c = null) => self::row($en, $hi, $v, $c);
        $nz = fn (string $en, string $hi, mixed $v, ?string $c = null) => (is_numeric($v) && (float) $v == 0) ? null : self::row($en, $hi, $v, $c);
        $late = ($validation['filing_status'] ?? '') === 'belated';
        $S = [];

        $regimeText = ['normal' => 'Normal provisions', '115BAA' => 'Section 115BAA (22%)', '115BAB' => 'Section 115BAB (15%)', '115BA' => 'Section 115BA (25%)',
            'new' => 'New tax regime (115BAC)', 'old' => 'Old tax regime (opted out of 115BAC)'][$res['regime']] ?? $res['regime'];
        $S[] = self::section('part_a', 'Part A – General', 'भाग A – सामान्य', [
            $r('Name', 'नाम', $p['name'] ?? ''),
            $r('PAN', 'PAN', strtoupper((string) ($p['pan'] ?? ''))),
            $r(!$firm ? 'CIN' : ($isFirm ? 'LLPIN (if LLP)' : 'Registration number'), !$firm ? 'CIN' : ($isFirm ? 'LLPIN (LLP हो तो)' : 'पंजीकरण संख्या'), $p['registrationNo'] ?? ''),
            $r($firm ? 'Date of formation' : 'Date of incorporation', $firm ? 'गठन की तारीख' : 'निगमन की तारीख', $p['incorporationDate'] ?? ''),
            $r('Status', 'स्थिति', $statusText),
            $r('Address', 'पता', trim(implode(', ', array_filter(array_map(fn ($v) => trim((string) $v), [$p['flatNo'] ?? '', $p['address'] ?? '', $p['locality'] ?? '', $p['city'] ?? '', $p['state'] ?? '', $p['pincode'] ?? '']))))),
            $r('Email / mobile', 'ईमेल / मोबाइल', trim(($p['email'] ?? '') . ' / ' . ($p['mobile'] ?? ''), ' /')),
            $r('ITR form', 'ITR फ़ॉर्म', $form),
            $r('Assessment / tax year', 'कर निर्धारण / कर वर्ष', $year['label']),
            $r('Filed under section', 'धारा', $late ? '139(4) – Belated' : '139(1) – On or before due date'),
            ($isFirm || $kind === 'local') ? null : $r('Tax regime', 'टैक्स व्यवस्था', $regimeText),
            $r('Due date', 'देय तिथि', $validation['due_date'] ?? ''),
            $r('Liable to tax audit (44AB)', 'टैक्स ऑडिट (44AB)', !empty($p['audit']['liable']) ? 'Yes' : 'No'),
            !empty($p['audit']['liable']) ? $r('Audit report date / acknowledgement', 'ऑडिट रिपोर्ट तारीख / पावती', trim(($p['audit']['reportDate'] ?? '') . ' / ' . ($p['audit']['ackNo'] ?? ''), ' /')) : null,
        ]);

        $pl = (array) $b['pl'];
        $S[] = self::section('pl', 'Part A – Profit & Loss (summary)', 'भाग A – लाभ-हानि (सारांश)', [
            $r('Revenue from operations', 'संचालन से आय', N::r(N::n($pl['revenue'] ?? 0))),
            $nz('Other income', 'अन्य आय', N::r(CorporateCalculator::otherIncome($pl))),
            $nz('Cost of materials / purchases / inventory change', 'सामग्री / खरीद / स्टॉक बदलाव', N::r(N::n($pl['materials'] ?? 0) + N::n($pl['purchases'] ?? 0) + N::n($pl['inventoryChange'] ?? 0))),
            $nz('Employee benefits expense', 'कर्मचारी खर्च', N::r(N::n($pl['employee'] ?? 0))),
            $nz('Finance costs', 'वित्त लागत', N::r(N::n($pl['finance'] ?? 0))),
            $nz('Depreciation and amortisation', 'डेप्रिसिएशन', N::r(N::n($pl['depreciation'] ?? 0))),
            $nz('Other expenses', 'अन्य खर्च', N::r(N::n($pl['otherExpenses'] ?? 0))),
            $firm ? $nz('Partners\' remuneration / interest', 'पार्टनर पारिश्रमिक / ब्याज', N::r(N::n($pl['partnerRemuneration'] ?? 0) + N::n($pl['partnerInterest'] ?? 0))) : null,
            $r('Profit before tax', 'कर-पूर्व लाभ', N::r(CorporateCalculator::pbt($pl))),
            $nz('Tax expense (current + deferred)', 'टैक्स खर्च', N::r(N::n($pl['taxCurrent'] ?? 0) + N::n($pl['taxDeferred'] ?? 0))),
            $r('Profit after tax', 'कर-पश्चात लाभ', N::r(CorporateCalculator::pat($pl))),
        ]);

        $bp = $res['business'];
        $rows = array_map(fn ($l) => $r($l['label']['en'], $l['label']['hi'], $l['amount']), $bp['lines']);
        $rows[] = $r('Income chargeable under "Profits and gains of business"', '"बिज़नेस के लाभ" के तहत आय', $bp['income']);
        $S[] = self::section('schedule_bp', 'Schedule BP – Business income', 'शेड्यूल BP – बिज़नेस आय', $rows);

        if ($res['depreciation']['blocks']) {
            $rows = [];
            foreach ($res['depreciation']['blocks'] as $d) {
                $rows[] = $r($d['label']['en'] . " ({$d['rate']}%)", $d['label']['hi'] . " ({$d['rate']}%)", $d['depreciation']);
            }
            $rows[] = $r('Total depreciation allowable', 'कुल स्वीकार्य डेप्रिसिएशन', $res['depreciation']['total']);
            $rows[] = $nz('Short-term capital gain u/s 50 (block ceased)', 'धारा 50 STCG', $res['depreciation']['stcg_50']);
            $S[] = self::section('schedule_dep', 'Schedule DPM / DOA – Depreciation', 'शेड्यूल DPM / DOA – डेप्रिसिएशन', $rows);
        }

        if (in_array($kind, ['aop', 'boi'], true)) {
            $rows = [];
            foreach (array_filter((array) ($p['members'] ?? []), 'is_array') as $m) {
                $rows[] = $r(($m['name'] ?? '') . (!empty($m['pan']) ? ' (' . strtoupper($m['pan']) . ')' : ''), (string) ($m['name'] ?? ''), (float) ($m['share'] ?? 0) . '%' . (!empty($m['incomeAboveExemption']) ? ' · MMR' : ''));
            }
            $mmr = $res['normal']['mmr'] ?? null;
            $rows[] = $r('Shares of members fixed', 'सदस्यों के हिस्से तय', ($p['sharesDeterminate'] ?? true) ? 'Yes' : 'No');
            if ($mmr) {
                $rows[] = $nz('Income taxed at maximum marginal rate (167B)', 'अधिकतम सीमांत दर पर आय (167B)', $mmr['income_at_mmr']);
                $rows[] = $nz('Income taxed at slab rates', 'स्लैब दरों पर आय', $mmr['income_at_slab']);
            }
            $S[] = self::section('members', 'Members (Part A-GEN 2)', 'सदस्य (भाग A-GEN 2)', $rows);
        }

        if ($isFirm && !empty($bp['partners']['partners'])) {
            $pt = $bp['partners'];
            $rows = [];
            foreach ($pt['partners'] as $x) {
                $rows[] = $r($x['name'] . ($x['pan'] ? " ({$x['pan']})" : '') . " — {$x['share']}%", $x['name'] . " — {$x['share']}%", $x['remuneration'] + $x['interest_paid']);
            }
            $rows[] = $r('Book profit for 40(b)', '40(b) के लिए बुक प्रॉफ़िट', $pt['book_profit']);
            $rows[] = $r('Remuneration allowed (limit ' . N::inr($pt['remuneration_limit']) . ')', 'मान्य पारिश्रमिक', $pt['remuneration_allowed']);
            $rows[] = $r('Interest allowed (max 12%)', 'मान्य ब्याज (अधिकतम 12%)', $pt['interest_allowed']);
            $S[] = self::section('partners', 'Partners and section 40(b)', 'पार्टनर और धारा 40(b)', $rows);
        }

        $cg = $res['capital_gains'];
        $os = $res['other_sources'];
        $S[] = self::section('other_heads', 'Other heads of income', 'आय की अन्य मदें', [
            $nz('Income from house property', 'हाउस प्रॉपर्टी से आय', $res['house_property']['income']),
            $nz('STCG u/s 111A (@20%)', 'STCG 111A (@20%)', N::r($cg['stcg111A'])),
            $nz('LTCG u/s 112A (@12.5% above ₹1.25 lakh)', 'LTCG 112A', N::r($cg['ltcg112A'])),
            $nz('Other LTCG (@12.5%)', 'अन्य LTCG (@12.5%)', N::r($cg['ltcgOther'])),
            $nz('Other STCG (normal rate)', 'अन्य STCG (सामान्य दर)', N::r($cg['stcgOther'])),
            $nz('Interest', 'ब्याज', N::r($os['interest'])),
            $nz('Dividend', 'डिविडेंड', N::r($os['dividend'])),
            $nz('Other income', 'अन्य आय', N::r($os['other'])),
            $nz('Winnings (@30%)', 'जीत (@30%)', N::r($os['winnings'])),
            $nz('Virtual digital assets (@30%)', 'वर्चुअल डिजिटल एसेट (@30%)', N::r($cg['vda'])),
        ]);

        $so = $res['set_off'];
        $cf = $so['carry_forward'];
        $S[] = self::section('losses', 'Schedule CYLA / BFLA / CFL – Losses', 'शेड्यूल CYLA / BFLA / CFL – घाटे', [
            $nz('Current-year losses set off', 'इस साल के घाटे का सेट-ऑफ़', $so['current']['business_set_off'] + $so['current']['hp_set_off']),
            $nz('Brought-forward business loss set off', 'पिछला बिज़नेस घाटा सेट-ऑफ़', $so['brought_forward']['business_set_off']),
            $nz('Unabsorbed depreciation set off', 'अनएब्ज़ॉर्ब्ड डेप्रिसिएशन सेट-ऑफ़', $so['brought_forward']['unabsorbed_set_off']),
            $nz('Business loss carried forward', 'आगे जाने वाला बिज़नेस घाटा', $cf['business_current'] + $cf['business_bf']),
            $nz('Unabsorbed depreciation carried forward', 'आगे जाने वाला अनएब्ज़ॉर्ब्ड डेप्रिसिएशन', $cf['unabsorbed_depreciation']),
            $nz('Loss lost because the return is belated', 'देरी के कारण खत्म हुआ घाटा', $cf['lost_due_to_late']),
        ] ?: [$r('No losses', 'कोई घाटा नहीं', 0)]);

        $rows = [];
        foreach ($res['deductions']['by_section'] as $sec => $v) {
            $rows[] = $nz("Section $sec", "धारा $sec", $v);
        }
        $rows[] = $r('Total Chapter VI-A deductions', 'कुल अध्याय VI-A कटौती', $res['deductions']['total']);
        $S[] = self::section('via', 'Schedule VI-A – Deductions', 'शेड्यूल VI-A – कटौतियाँ', $rows);

        $n = $res['normal'];
        $S[] = self::section('part_b_ti', 'Part B-TI – Total income', 'भाग B-TI – कुल आय', [
            $r('Profits and gains of business', 'बिज़नेस आय', $so['heads']['business']),
            $nz('House property', 'हाउस प्रॉपर्टी', $so['heads']['hp']),
            $nz('Capital gains', 'पूँजीगत लाभ', $so['heads']['stcgOther'] + $so['heads']['stcg111A'] + $so['heads']['ltcgOther'] + $so['heads']['ltcg112A'] + N::r($cg['vda'])),
            $nz('Other sources', 'अन्य स्रोत', $so['heads']['os'] + N::r($os['winnings'])),
            $r('Gross total income', 'सकल कुल आय', $res['gross_total_income']),
            $r('Deductions under Chapter VI-A', 'अध्याय VI-A कटौतियाँ', $res['deductions']['total']),
            $r('Total income (rounded u/s 288A)', 'कुल आय (288A)', $res['total_income']),
            $nz('Income at special rates', 'विशेष दर वाली आय', array_sum($res['special_income'])),
        ]);

        $alt = $res['alternate'];
        $S[] = self::section('part_b_tti', 'Part B-TTI – Tax computation', 'भाग B-TTI – टैक्स गणना', [
            ($person && $n['rate'] == 0)
                ? $r('Tax at slab rates' . (!empty($n['mmr']['share']) ? ' / maximum marginal rate' : ''), 'स्लैब दरों पर टैक्स', $n['tax_normal'])
                : $r('Tax at normal rate (' . round($n['rate'] * 100, 2) . '%)', 'सामान्य दर पर टैक्स (' . round($n['rate'] * 100, 2) . '%)', $n['tax_normal']),
            $nz('Tax at special rates', 'विशेष दरों पर टैक्स', $n['tax_special']),
            $r('Surcharge' . ($n['surcharge_rate'] ? ' (' . round($n['surcharge_rate'] * 100) . '%)' : ''), 'सरचार्ज', $n['surcharge']),
            $nz('Marginal relief', 'मार्जिनल रिलीफ़', $n['marginal_relief']),
            $r('Health & education cess @4%', 'स्वास्थ्य व शिक्षा सेस @4%', $n['cess']),
            $r('Tax under normal provisions', 'सामान्य प्रावधानों में टैक्स', $n['total']),
            $firm ? null : $r('Book profit u/s 115JB', '115JB बुक प्रॉफ़िट', $alt['book_profit'] ?? 0),
            ($alt['total'] ?? 0) > 0 ? $r(($firm ? 'AMT u/s 115JC' : 'MAT u/s 115JB') . ' incl. surcharge & cess', ($firm ? 'AMT 115JC' : 'MAT 115JB') . ' (सरचार्ज व सेस सहित)', $alt['total']) : null,
            $r('Tax liability (higher of the two)', 'टैक्स देनदारी (दोनों में ज़्यादा)', $res['tax_liability']),
            $nz(($firm ? 'AMT' : 'MAT') . ' credit utilised', ($firm ? 'AMT' : 'MAT') . ' क्रेडिट उपयोग', $res['credit_used']),
            $nz(($firm ? 'AMT' : 'MAT') . ' credit created this year', 'इस साल बना क्रेडिट', $alt['credit_created'] ?? 0),
            $r('Net tax liability', 'शुद्ध टैक्स देनदारी', $res['net_tax_liability']),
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
            $r('Declaration', 'घोषणा', 'I declare that the information given in this return is correct and complete.'),
        ]);

        return [
            'itr_form' => $form,
            'regime' => $res['regime'],
            'sections' => $S,
            'headline' => ['total_income' => $res['total_income'], 'tax' => $res['net_tax_liability'], 'payable' => $res['payable'], 'refund' => $res['refund']],
            'efiling' => ['available' => false, 'phase' => 2, 'message' => [
                'en' => 'Direct e-filing through ERI unlocks in Phase 2. Download the JSON and upload it on incometax.gov.in → e-File → Income Tax Return → Offline mode. A company / LLP return is verified with a digital signature (DSC).',
                'hi' => 'ERI से सीधी ई-फाइलिंग फेज़ 2 में खुलेगी। JSON डाउनलोड करके incometax.gov.in → e-File → Income Tax Return → Offline मोड में अपलोड करें। कंपनी / LLP का रिटर्न डिजिटल सिग्नेचर (DSC) से सत्यापित होता है।',
            ]],
        ];
    }
}
