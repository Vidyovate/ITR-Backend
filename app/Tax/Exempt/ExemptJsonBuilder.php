<?php

namespace App\Tax\Exempt;

use App\Tax\ItrJsonBuilder;
use App\Tax\Num as N;

/**
 * Draft ITR-7 JSON following the key names of the AY 2026-27 utility (GenerateJSON macro:
 * CreationInfo, Form_ITR7, PartA_GEN1, ScheduleVC, ScheduleI, ScheduleAI, Schedule115BBI, PartB_TI,
 * PartB_TTI, ScheduleIT, ScheduleTDS2, Verification). It is not validated against the official
 * schema — test-upload on the portal before real use.
 */
class ExemptJsonBuilder
{
    public static function build(array $b, array $res, array $meta = []): array
    {
        $p = (array) $b['profile'];
        $e = (array) $res['exempt'];
        $x = (array) ($b['exempt'] ?? []);
        $rc = (array) ($x['receipts'] ?? []);
        $ay = (int) $meta['fy_start'] + 1;
        $late = ($meta['filing_status'] ?? '') === 'belated';
        $party = ($p['exemption'] ?? '') === 'sec13A';
        $i = fn ($v) => (int) N::r((float) $v);
        $state = ItrJsonBuilder::STATE_CODES[strtolower(trim((string) ($p['state'] ?? '')))] ?? '99';
        $reg = (array) ($p['registration'] ?? []);
        $n = $res['normal'];

        $json = [
            'CreationInfo' => ['SWVersionNo' => '1.0', 'SWCreatedBy' => $meta['software_id'] ?? 'SW00000000', 'JSONCreatedBy' => $meta['software_id'] ?? 'SW00000000', 'JSONCreationDate' => date('Y-m-d'), 'IntermediaryCity' => 'Delhi', 'Digest' => '-'],
            'Form_ITR7' => ['FormName' => 'ITR-7', 'Description' => 'For persons including companies required to furnish return under section 139(4A) or 139(4B) or 139(4C) or 139(4D)', 'AssessmentYear' => (string) $ay, 'SchemaVer' => 'Ver1.0', 'FormVer' => 'Ver1.0'],
            'PartA_GEN1' => [
                'OrgFirmInfo' => [
                    'AssesseeName' => ['SurNameOrOrgName' => (string) ($p['name'] ?? '')],
                    'PAN' => strtoupper((string) ($p['pan'] ?? '')),
                    'Address' => [
                        'ResidenceNo' => (string) ($p['flatNo'] ?? ''), 'RoadOrStreet' => (string) ($p['address'] ?? ''), 'LocalityOrArea' => (string) ($p['locality'] ?? ''),
                        'CityOrTownOrDistrict' => (string) ($p['city'] ?? ''), 'StateCode' => $state, 'CountryCode' => '91', 'PinCode' => (int) ($p['pincode'] ?? 0),
                        'CountryCodeMobile' => 91, 'MobileNo' => (int) ($p['mobile'] ?? 0), 'EmailAddress' => (string) ($p['email'] ?? ''),
                    ],
                    'DateOFFormOrIncorp' => (string) ($p['incorporationDate'] ?? ''),
                ],
                'FilingStatus' => [
                    'ReturnFileSec' => $late ? 12 : 11,
                    'SectionUnderWhichFiled' => $party ? '139(4B)' : '139(4A)',
                    'ExemptionClaimed' => ['sec11' => 'Section 11', 'sec10_23C' => 'Section 10(23C)', 'sec13A' => 'Section 13A'][$p['exemption'] ?? 'sec11'] ?? '',
                    'ItrFilingDueDate' => (string) ($meta['due_date'] ?? ''),
                ],
                'RegistrationDtls' => $party ? null : [[
                    'RegistrationNo' => (string) ($reg['number'] ?? ''), 'Section' => (string) ($reg['section'] ?? '12AB'),
                    'DateOfRegistration' => (string) ($reg['date'] ?? ''), 'ValidFrom' => (string) ($reg['validFrom'] ?? ''), 'ValidUpto' => (string) ($reg['validTo'] ?? ''),
                ]],
                'AuditInfo' => $party ? null : ['AuditReportDate' => (string) ($p['audit']['reportDate'] ?? ''), 'AcknowledgementNo' => (string) ($p['audit']['ackNo'] ?? ''), 'UDIN' => (string) ($p['audit']['udin'] ?? '')],
            ],
        ];
        if (!$party) {
            $json['ScheduleVC'] = [
                'Local' => ['CorpusFundDonation' => $i($e['corpus']), 'OtherDonation' => $i($e['voluntary'])],
                'AnonymousDonation' => $i($e['anonymous']),
                'TotalContribution' => $i($e['voluntary'] + $e['corpus'] + $e['anonymous']),
            ];
            $json['ScheduleAI'] = [
                'Grants' => $i($rc['grants'] ?? 0), 'Fees' => $i($rc['fees'] ?? 0), 'Interest' => $i($rc['interest'] ?? 0), 'Dividend' => $i($rc['dividend'] ?? 0),
                'Rent' => $i($rc['rent'] ?? 0), 'BusinessIncome' => $i($rc['businessIncidental'] ?? 0), 'CapitalGains' => $i($rc['capitalGains'] ?? 0), 'Other' => $i($rc['other'] ?? 0),
                'GrandTotal' => $i($e['other_income']),
            ];
            $json['ITRScheduleI'] = ['AccumulationCurrYr' => $i($e['accumulated']), 'Form10Date' => (string) ($x['accumulation']['form10Date'] ?? ''),
                'EarlierAccumulations' => array_map(fn ($r) => ['AssessmentYear' => (string) $r['ay'], 'AmountAccumulated' => $i($r['amount']), 'AmountApplied' => $i($r['utilised']), 'Balance' => $i($r['balance']), 'DeemedIncome11_3' => $i($r['taxed_now'])], (array) $e['prior_accumulations'])];
            $json['Schedule115BBI'] = ['DeemedIncome11_3' => $i($e['lapsed_11_3']), 'NotExempt13_1cd' => $i($e['violation_13']), 'AccumulatedInExcessOf15Pct' => $i($e['shortfall']), 'TotalSpecifiedIncome' => $i($e['specified_income_115BBI'])];
            $json['PartB_TI'] = [
                'VoluntaryContributions' => $i($e['voluntary'] + $e['anonymous']),
                'CorpusDonations' => $i($e['corpus']),
                'AggregateIncomeUs11And12' => $i($e['other_income']),
                'IncomeToBeApplied' => $i($e['income_to_apply']),
                'ApplicationOfIncome' => [
                    'AmtAppliedRevenue' => $i($e['applied_detail']['revenue']), 'AmtAppliedCapital' => $i($e['applied_detail']['capital']),
                    'RepaymentOfLoan' => $i($e['applied_detail']['loan_repaid']), 'CorpusDepositedBack' => $i($e['applied_detail']['corpus_restored']),
                    'DeemedApplication' => $i($e['deemed_9a']), 'AccumulatedUpto15Pct' => $i($e['set_apart_15']), 'AccumulatedUs11_2' => $i($e['accumulated']),
                    'TotalApplication' => $i($e['applied'] + $e['deemed_9a'] + $e['set_apart_15'] + $e['accumulated']),
                ],
                'IncChargeableUs115BBI' => $i($e['specified_income_115BBI']),
                'AnonymousDonationUs115BBC' => $i($e['anonymous_taxable']),
                'TotalIncome' => $i($res['total_income']),
            ];
        } else {
            $json['PartB_TI'] = ['GrossIncome' => $i($res['gross_total_income']), 'ExemptUs13A' => $i($e['exempt_income']), 'TotalIncome' => $i($res['total_income'])];
        }
        $json['PartB_TTI'] = [
            'TaxOnSpecifiedIncome115BBI' => $i($e['tax_115BBI'] ?? 0),
            'TaxOnAnonymousDonation115BBC' => $i($e['tax_115BBC'] ?? 0),
            'TaxPayableOnTotInc' => $i($n['tax']),
            'Surcharge' => $i($n['surcharge']),
            'EducationCess' => $i($n['cess']),
            'GrossTaxLiability' => $i($res['net_tax_liability']),
            'IntrstPay' => ['IntrstPayUs234A' => $res['interest']['234A']['amount'], 'IntrstPayUs234B' => $res['interest']['234B']['amount'], 'IntrstPayUs234C' => $res['interest']['234C']['amount'], 'LateFilingFee234F' => $res['fee_234f']],
            'TaxPaid' => ['TaxesPaid' => ['AdvanceTax' => $res['taxes_paid']['advance'], 'TDS' => $res['taxes_paid']['tds'], 'TCS' => $res['taxes_paid']['tcs'], 'SelfAssessmentTax' => $res['taxes_paid']['self_assessment'], 'TotalTaxesPaid' => $res['taxes_paid']['total']], 'BalTaxPayable' => $res['payable']],
            'Refund' => ['RefundDue' => $res['refund'], 'BankAccountDtls' => ['AddtnlBankDetails' => [[
                'IFSCCode' => strtoupper((string) ($p['bank']['ifsc'] ?? '')), 'BankName' => (string) ($p['bank']['bankName'] ?? ''),
                'BankAccountNo' => (string) ($p['bank']['accountNo'] ?? ''), 'AccountType' => (string) ($p['bank']['accountType'] ?? 'SB'), 'UseForRefund' => 'true',
            ]]]],
        ];
        $json['ScheduleIT'] = ['TaxPayment' => array_values(array_map(fn ($t) => ['BSRCode' => (string) ($t['bsr'] ?? ''), 'DateDep' => (string) ($t['date'] ?? ''), 'SrlNoOfChaln' => (int) ($t['challan'] ?? 0), 'Amt' => $i($t['amount'] ?? 0)], array_merge((array) ($b['taxes']['advance'] ?? []), (array) ($b['taxes']['selfAssessment'] ?? []))))];
        $json['ScheduleTDS2'] = ['TotalTDSonOthThanSals' => $res['taxes_paid']['tds']];
        $json['Verification'] = [
            'Declaration' => ['AssesseeVerName' => (string) ($p['principalOfficer']['name'] ?? ''), 'AssesseeVerPAN' => strtoupper((string) ($p['principalOfficer']['pan'] ?? ''))],
            'Capacity' => 'PO',
            'Place' => (string) ($p['city'] ?? ''),
            'Date' => date('Y-m-d'),
        ];

        $clean = function ($v) use (&$clean) {
            if (!is_array($v)) {
                return $v;
            }
            $out = array_map($clean, array_filter($v, fn ($x) => $x !== null));

            return $out;
        };

        return ['ITR' => ['ITR7' => $clean($json)]];
    }
}
