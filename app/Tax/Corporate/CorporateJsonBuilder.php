<?php

namespace App\Tax\Corporate;

use App\Tax\ItrJsonBuilder;
use App\Tax\Num as N;

/**
 * ITR-6 / ITR-5 JSON. Key names follow the department's AY 2026-27 utilities
 * (GenerateJson macro: CreationInfo, Form_ITR6, PartA_GEN1, CorpScheduleBP, ScheduleDPM,
 * ScheduleCYLA/BFLA/CFL, ScheduleVIA, ScheduleMAT/MATC, PartB-TI, PartB_TTI, ScheduleIT,
 * ScheduleTDS2, Verification). Schedules the MVP does not collect are left out; the
 * department's offline utility can import the file and complete them before upload.
 */
class CorporateJsonBuilder
{
    public static function build(array $b, array $res, array $meta): array
    {
        $p = (array) $b['profile'];
        $kind = $res['kind'];
        $company = $kind === 'company';
        $firm = !$company;                  // every non-company return here is ITR-5
        $isFirm = $kind === 'firm';
        $form = $company ? 'ITR6' : 'ITR5';
        // ITR-5 status codes (utility: 1 firm, 2 local authority, 14 AOP/BOI, 9 AJP) and sub-status
        $status = ['firm' => '1', 'local' => '2', 'aop' => '14', 'boi' => '14', 'trust' => '14', 'ajp' => '9'][$kind] ?? null;
        $sub = match (true) {
            $isFirm => (($p['entityType'] ?? '') === 'llp' ? '5' : '10'),
            $kind === 'trust' => '13',
            $kind === 'aop' && ($p['entityType'] ?? '') === 'society' => '11',
            in_array($kind, ['aop', 'boi'], true) => '8',
            $kind === 'ajp' => ['estate_deceased' => '12', 'estate_insolvent' => '18'][$p['entityType'] ?? ''] ?? '19',
            default => null,
        };
        $ay = (int) $meta['fy_start'] + 1;
        $late = ($meta['filing_status'] ?? '') === 'belated';
        $i = fn ($v) => N::r((float) $v);
        $state = ItrJsonBuilder::STATE_CODES[strtolower(trim((string) ($p['state'] ?? '')))] ?? '99';
        $n = $res['normal'];
        $so = $res['set_off'];
        $cg = $res['capital_gains'];
        $os = $res['other_sources'];
        $alt = $res['alternate'];

        $address = [
            'ResidenceNo' => (string) ($p['flatNo'] ?? ''), 'ResidenceName' => '', 'RoadOrStreet' => (string) ($p['address'] ?? ''),
            'LocalityOrArea' => (string) ($p['locality'] ?? ''), 'CityOrTownOrDistrict' => (string) ($p['city'] ?? ''),
            'StateCode' => $state, 'CountryCode' => '91', 'PinCode' => (int) ($p['pincode'] ?? 0),
            'CountryCodeMobile' => 91, 'MobileNo' => (int) ($p['mobile'] ?? 0), 'EmailAddress' => (string) ($p['email'] ?? ''),
        ];
        $gen = [
            'OrgFirmInfo' => [
                'AssesseeName' => ['SurNameOrOrgName' => (string) ($p['name'] ?? '')],
                'PAN' => strtoupper((string) ($p['pan'] ?? '')),
                ($company ? 'CINissuedByMCA' : 'LLPINissuedByMCA') => $company || ($p['entityType'] ?? '') === 'llp' ? (string) ($p['registrationNo'] ?? '') : '',
                'Address' => $address,
                'DateOFFormOrIncorp' => (string) ($p['incorporationDate'] ?? ''),
                'DateofBusCommencement' => (string) ($p['commencementDate'] ?? ''),
            ] + ($company ? [] : array_filter(['StatusOrCompanyType' => $status, 'SubStatus' => $sub])),
            'FilingStatus' => [
                'ReturnFileSec' => $late ? 12 : 11,              // 11 = 139(1), 12 = 139(4)
                'ResidentialStatus' => ($p['domestic'] ?? true) ? 'RES' : 'NRI',
                'ItrFilingDueDate' => (string) ($meta['due_date'] ?? ''),
            ],
        ];
        if (CorporateCalculator::isPerson($kind)) {
            $gen['FilingStatus']['OptOutNewTaxRegime'] = $res['regime'] === 'old' ? 'Y' : 'N';
        }
        if (!$firm) {
            $gen['FilingStatus'] += [
                'DomesticCompFlg' => ($p['domestic'] ?? true) ? 'Y' : 'N',
                'Section115BA' => $res['regime'] !== 'normal' ? 'Y' : 'N',
                'SectionCurrAY' => $res['regime'] !== 'normal' ? $res['regime'] : 'N',
                'Section115CurrAYRecNo' => (string) ($p['regimeFormAck'] ?? ''),
                'Section115CurrAYDate' => (string) ($p['regimeFormDate'] ?? ''),
                'GrossReceipt' => !empty($p['turnoverAbove400cr']) ? 'Y' : 'N',
                'StartUpDPIITFlag' => !empty($p['startupDpiit']) ? 'Y' : 'N',
                'ifMSME' => !empty($p['msme']) ? 'Y' : 'N',
            ];
        }
        $audit = (array) ($p['audit'] ?? []);
        $gen['AuditInfo'] = [
            'LiableSec44ABflg' => !empty($audit['liable']) ? 'Y' : 'N',
            'AuditReportFurnishDate' => (string) ($audit['reportFiledDate'] ?? ''),
            'AuditorName' => (string) ($audit['auditorName'] ?? ''),
            'AuditorMemNo' => (string) ($audit['membershipNo'] ?? ''),
            'AudFrmName' => (string) ($audit['firmName'] ?? ''),
            'AudFrmRegNo' => (string) ($audit['firmRegNo'] ?? ''),
            'AudFrmPAN' => strtoupper((string) ($audit['auditorPan'] ?? '')),
            'AuditDate' => (string) ($audit['reportDate'] ?? ''),
            'AcknowledgementNo' => (string) ($audit['ackNo'] ?? ''),
            'UDIN' => (string) ($audit['udin'] ?? ''),
        ];

        $bp = $res['business'];
        $bpJson = [
            'ProfBfrTaxPL' => $bp['pbt'],
            'IncRecCredPLOthHeadDtls' => ['OtherSources' => $bp['other_heads_removed']],
            'TotExempInc' => $bp['exempt_removed'],
            'TotExpDebPL' => $bp['expenses_added'],
            'DepreciationDebPLCosAct' => $bp['book_depreciation'],
            'TotDeprAllowITAct' => $bp['tax_depreciation'],
            'AmtDebPLDisallowUs36' => $bp['disallowances']['s36'],
            'AmtDebPLDisallowUs37' => $bp['disallowances']['s37'],
            'AmtDebPLDisallowUs40' => $bp['disallowances']['s40a'],
            'AmtDebPLDisallowUs40A' => $bp['disallowances']['s40A2b'] + $bp['disallowances']['s40A3'],
            'AmtDebPLDisallowUs43B' => $bp['disallowances']['s43B'],
            'InterestDisAllowUs23SMEAct' => $bp['disallowances']['msme'],
            'DeemIncUs41' => $bp['disallowances']['s41'],
            'OthItemDisallowUs28To44DA' => $bp['disallowances']['other'],
            'AmtDisallUs40NowAllow' => $bp['allowances']['s40_allowed'],
            'AmtDisallUs43BNowAllow' => $bp['allowances']['s43B_paid'],
            'DebPLUs35ExcessAmt' => $bp['allowances']['s35'],
            'AnyOthAmtAllDeduct' => $bp['allowances']['other'],
            'BusinessIncOthThanSpec' => $bp['income'],
            'IncChrgUnHdProftGain' => max(0, $bp['income']),
        ];
        if ($firm && $bp['partners']) {
            $bpJson['SalaryExpDisallowPL'] = $bp['partners']['remuneration_disallowed'];
            $bpJson['InterestExpDisallowPL'] = $bp['partners']['interest_disallowed'];
        }

        $dep = [];
        foreach ($res['depreciation']['blocks'] as $d) {
            $dep[] = [
                'Block' => $d['key'], 'Rate' => $d['rate'],
                'WDVFirstDay' => $d['opening'], 'AdditionsGrThan180Days' => $d['add180'], 'AdditionsLessThan180Days' => $d['addLess180'],
                'RealizationTotalPeriod' => $d['sale'], 'FullRateDeprAmt' => $d['full_base'], 'HalfRateDeprAmt' => $d['half_base'],
                'DepreciationAtFullRate' => $d['full'], 'DepreciationAtHalfRate' => $d['half'], 'AddlnDeprDuringYearAdditions' => $d['additional'],
                'TotalDepreciation' => $d['depreciation'], 'CapGainUs50' => $d['stcg_50'], 'WDVLastDay' => $d['closing_wdv'],
            ];
        }

        $via = $res['deductions']['by_section'];
        $json = [
            'CreationInfo' => [
                'SWVersionNo' => '1.0', 'SWCreatedBy' => (string) ($meta['software_id'] ?? 'SW00000000'),
                'JSONCreatedBy' => (string) ($meta['software_id'] ?? 'SW00000000'), 'JSONCreationDate' => date('Y-m-d'),
                'IntermediaryCity' => 'Delhi', 'Digest' => '-',
            ],
            'Form_' . $form => ['FormName' => $company ? 'ITR-6' : 'ITR-5', 'Description' => !$company ? 'For persons other than individual, HUF, company and person filing ITR-7' : 'For Companies other than companies claiming exemption under section 11', 'AssessmentYear' => (string) $ay, 'SchemaVer' => 'Ver1.0', 'FormVer' => 'Ver1.0'],
            'PartA_GEN1' => $gen,
            'CorpScheduleBP' => $bpJson,
            'ScheduleDPM' => ['DepreciationDetail' => $dep, 'TotalDepreciation' => $res['depreciation']['total']],
            'ScheduleHP' => ['PropertyDetails' => $res['house_property']['properties'], 'TotalIncomeChargeableUnHP' => $res['house_property']['income']],
            'ScheduleCGFor23' => ['ShortTermCapGainFor23' => ['ShortTerm15Per' => $i($cg['stcg111A']), 'ShortTermAppRate' => $i($cg['stcgOther'])], 'LongTermCapGain23' => ['LongTerm12_5Per' => $i($cg['ltcg112A'] + $cg['ltcgOther'])], 'CapGains30Per115BBH' => $i($cg['vda'])],
            'ScheduleOS' => ['IncOthThanOwnRaceHorse' => ['InterestGross' => $i($os['interest']), 'DividendGross' => $i($os['dividend']), 'AnyOtherIncome' => $i($os['other'])], 'IncChargeableSpecialRates' => ['LtryPzzlChrgblUs115BB' => $i($os['winnings'])], 'IncChargeableFrmOthSrc' => $i($os['normal_total'] + $os['winnings'])],
            'ScheduleCYLA' => ['TotBusLossSetoff' => $so['current']['business_set_off'], 'TotHPlossCurYrSetoff' => $so['current']['hp_set_off'], 'LossRemAftSetOff' => ['BalBusLossAftSetoff' => max(0, $so['current']['business_loss'] - $so['current']['business_set_off'])]],
            'ScheduleBFLA' => ['TotBFLossSetoff' => $so['brought_forward']['business_set_off'], 'TotUnabsorbedDeprSetoff' => $so['brought_forward']['unabsorbed_set_off'], 'IncomeOfCurrYrAftCYLABFLA' => $res['gross_total_income']],
            'ScheduleCFL' => ['CurrentAYloss' => ['BusLossOthThanSpecLossCF' => $so['carry_forward']['business_current']], 'TotalLossCFSummary' => ['BusLossOthThanSpecLossCF' => $so['carry_forward']['business_current'] + $so['carry_forward']['business_bf']], 'UnabsorbedDepreciationCF' => $so['carry_forward']['unabsorbed_depreciation']],
            'ScheduleVIA' => ['DeductUndChapVIA' => array_filter([
                'Section80G' => $via['80G'] ?? 0, 'Section80GGB' => $via['80GGB'] ?? 0, 'Section80GGC' => $via['80GGC'] ?? 0,
                'Section80IAC' => $via['80IAC'] ?? 0, 'Section80JJAA' => $via['80JJAA'] ?? 0, 'Section80M' => $via['80M'] ?? 0,
            ]) + ['TotalChapVIADeductions' => $res['deductions']['total']]],
            'PartB-TI' => [
                'IncomeFromHP' => $so['heads']['hp'],
                'ProfBusGain' => ['ProfGainNoSpecBus' => $so['heads']['business'], 'TotProfBusGain' => $so['heads']['business']],
                'CapGain' => ['ShortTerm' => ['ShortTerm15Per' => $so['heads']['stcg111A'], 'ShortTermAppRate' => $so['heads']['stcgOther']], 'LongTerm' => ['LongTerm12_5Per' => $so['heads']['ltcg112A'] + $so['heads']['ltcgOther']], 'CapGains30Per115BBH' => $i($cg['vda'])],
                'IncFromOS' => ['OtherSrcThanOwnRaceHorse' => $so['heads']['os'], 'IncChargblSplRate' => $i($os['winnings']), 'TotIncFromOS' => $so['heads']['os'] + $i($os['winnings'])],
                'GrossTotalIncome' => $res['gross_total_income'],
                'DeductionsUndSchVIADtl' => ['TotDeductUndSchVIA' => $res['deductions']['total']],
                'TotalIncome' => $res['total_income'],
                'IncChargeableTaxSplRates' => $i(array_sum($res['special_income'])),
                'IncChargeableTaxNormalRates' => $n['income_at_normal_rate'],
                'DeemedTotIncSec115JB' => $firm ? 0 : (int) ($alt['book_profit'] ?? 0),
            ],
            'PartB_TTI' => [
                'TaxPayableOnDeemedTI' => $firm ? null : ['TaxDeemedTISec115JB' => $alt['tax'] ?? 0, 'Surcharge' => $alt['surcharge'] ?? 0, 'EducationCess' => $alt['cess'] ?? 0, 'TotalTax' => $alt['total'] ?? 0],
                'ComputationOfTaxLiability' => [
                    'TaxPayableOnTI' => ['TaxAtNormalRates' => $n['tax_normal'], 'TaxAtSpecialRates' => $n['tax_special'], 'TaxPayableOnTotInc' => $n['tax'], 'SurchargeOnTaxPayable' => $n['surcharge'], 'EducationCess' => $n['cess'], 'GrossTaxLiability' => $n['total']],
                    'GrossTaxPayable' => $res['tax_liability'],
                    ($firm ? 'CredUs115JD' : 'CredUs115JAATaxPaid') => $res['credit_used'],
                    'NetTaxLiability' => $res['net_tax_liability'],
                    'IntrstPay' => ['IntrstPayUs234A' => $res['interest']['234A']['amount'], 'IntrstPayUs234B' => $res['interest']['234B']['amount'], 'IntrstPayUs234C' => $res['interest']['234C']['amount'], 'LateFilingFee234F' => $res['fee_234f']],
                    'AggregateTaxInterestLiability' => $res['net_tax_liability'] + $res['interest']['total_interest'] + $res['fee_234f'],
                ],
                'TaxPaid' => ['TaxesPaid' => ['AdvanceTax' => $res['taxes_paid']['advance'], 'TDS' => $res['taxes_paid']['tds'], 'TCS' => $res['taxes_paid']['tcs'], 'SelfAssessmentTax' => $res['taxes_paid']['self_assessment'], 'TotalTaxesPaid' => $res['taxes_paid']['total']], 'BalTaxPayable' => $res['payable']],
                'Refund' => ['RefundDue' => $res['refund'], 'BankAccountDtls' => ['AddtnlBankDetails' => [[
                    'IFSCCode' => strtoupper((string) ($p['bank']['ifsc'] ?? '')), 'BankName' => (string) ($p['bank']['bankName'] ?? ''),
                    'BankAccountNo' => (string) ($p['bank']['accountNo'] ?? ''), 'AccountType' => (string) ($p['bank']['accountType'] ?? 'CA'), 'UseForRefund' => 'true',
                ]]]],
            ],
            'ScheduleIT' => ['TaxPayment' => array_values(array_map(fn ($x) => ['BSRCode' => (string) ($x['bsr'] ?? ''), 'DateDep' => (string) ($x['date'] ?? ''), 'SrlNoOfChaln' => (int) ($x['challan'] ?? 0), 'Amt' => $i($x['amount'] ?? 0)], array_merge((array) ($b['taxes']['advance'] ?? []), (array) ($b['taxes']['selfAssessment'] ?? [])))), 'TotalTaxPayments' => $res['taxes_paid']['advance'] + $res['taxes_paid']['self_assessment']],
            'ScheduleTDS2' => ['TotalTDSonOthThanSals' => $res['taxes_paid']['tds']],
            'Verification' => [
                'Declaration' => ['AssesseeVerName' => (string) ($p['principalOfficer']['name'] ?? ''), 'AssesseeVerPAN' => strtoupper((string) ($p['principalOfficer']['pan'] ?? ''))],
                'Capacity' => $company ? 'D' : ($isFirm ? 'P' : 'R'),   // D director, P partner, R principal officer / representative
                'Place' => (string) ($p['city'] ?? ''),
                'Date' => date('Y-m-d'),
            ],
        ];
        if (!$firm && ($alt['type'] ?? '') === 'MAT' && empty($alt['reason'])) {
            $json['ScheduleMAT'] = ['ProfAfterTaxPLAcnt' => $alt['pat'] ?? 0, 'TotAdditions' => array_sum($alt['additions'] ?? []), 'TotDeducts' => array_sum($alt['deductions'] ?? []), 'BookProfUs115JB' => $alt['book_profit'], 'DeemedTotalIncUs115JB' => $alt['book_profit'], 'TaxPayableUs115JB' => $alt['tax']];
            $json['ScheduleMATC'] = ['TaxUs115JBCurrAssYr' => $alt['total'], 'TaxOthProvCurrAssYr' => $n['total'], 'AmtTaxCredUs115JAA' => $alt['credit_used'], 'AmtMATLiabAllAssYrAvailSubseqYr' => $alt['credit_carry_forward']];
        }
        if ($isFirm) {
            $json['PartA_GEN2'] = ['PartnerOrMemberInfo' => array_map(fn ($x) => ['Name' => $x['name'], 'PAN' => $x['pan'], 'PercentShare' => $x['share']], $bp['partners']['partners'] ?? [])];
        } elseif (in_array($kind, ['aop', 'boi'], true)) {
            $json['PartA_GEN2'] = ['PartnerOrMemberInfo' => array_values(array_map(fn ($x) => ['Name' => (string) ($x['name'] ?? ''), 'PAN' => strtoupper((string) ($x['pan'] ?? '')), 'PercentShare' => (float) ($x['share'] ?? 0)], array_filter((array) ($p['members'] ?? []), 'is_array'))),
                'SharesDeterminate' => ($p['sharesDeterminate'] ?? true) ? 'Y' : 'N'];
        } elseif ($b['shareholders'] ?? []) {
            $json['ScheduleSH'] = ['ShareHolderDtls' => array_map(fn ($x) => ['Name' => (string) ($x['name'] ?? ''), 'PAN' => strtoupper((string) ($x['pan'] ?? '')), 'NumOfShares' => (int) ($x['shares'] ?? 0), 'PercentHolding' => (float) ($x['percent'] ?? 0)], (array) $b['shareholders'])];
        }

        return ['ITR' => [$form => array_filter($json, fn ($v) => $v !== null)]];
    }
}
