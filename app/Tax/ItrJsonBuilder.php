<?php

namespace App\Tax;

use App\Tax\Num as N;

/**
 * Builds the offline-upload JSON (ITR-1 / ITR-4 follow the department's schema
 * structure and key names; ITR-2 / ITR-3 produce the main schedules).
 *
 * IMPORTANT: the department publishes a JSON schema per form per year. Put it in
 * storage/app/itr-schemas/ (e.g. ITR-1_2026.json) — App\Services\ItrSchemaValidator
 * then validates every export against it before download.
 */
class ItrJsonBuilder
{
    public const STATE_CODES = [
        'andaman and nicobar islands' => '01', 'andhra pradesh' => '02', 'arunachal pradesh' => '03', 'assam' => '04', 'bihar' => '05',
        'chandigarh' => '06', 'dadra and nagar haveli and daman and diu' => '07', 'delhi' => '09', 'goa' => '10', 'gujarat' => '11',
        'haryana' => '12', 'himachal pradesh' => '13', 'jammu and kashmir' => '14', 'karnataka' => '15', 'kerala' => '16',
        'lakshadweep' => '17', 'madhya pradesh' => '18', 'maharashtra' => '19', 'manipur' => '20', 'meghalaya' => '21',
        'mizoram' => '22', 'nagaland' => '23', 'odisha' => '24', 'puducherry' => '25', 'punjab' => '26', 'rajasthan' => '27',
        'sikkim' => '28', 'tamil nadu' => '29', 'tripura' => '30', 'uttar pradesh' => '31', 'west bengal' => '32',
        'chhattisgarh' => '33', 'uttarakhand' => '34', 'jharkhand' => '35', 'telangana' => '36', 'ladakh' => '37',
    ];

    public static function build(array $f, array $res, string $itr, array $meta = []): array
    {
        $p = (array) ($f['personal'] ?? []);
        $inc = (array) ($f['income'] ?? []);
        $ay = (string) ((int) ($f['tax_year'] ?? date('Y')) + 1);
        $late = ($meta['filing_status'] ?? 'open') === 'belated';
        $isNew = $res['regime'] === 'new';
        $i = fn ($v) => (int) N::r((float) $v);
        $nameParts = preg_split('/\s+/', trim((string) ($p['name'] ?? ''))) ?: [''];
        $sur = count($nameParts) > 1 ? array_pop($nameParts) : ($nameParts[0] ?? '');
        $first = count($nameParts) ? implode(' ', $nameParts) : '';
        $bank = (array) ($p['bank'] ?? []);
        $dob = !empty($p['dob']) && strtotime((string) $p['dob']) ? date('Y-m-d', strtotime((string) $p['dob'])) : null;
        $S = $res['salary'];
        $hp = $res['house_property'];
        $O = $res['other_sources'];
        $T = $res['taxes_paid'];
        $I = $res['interest'];
        $D = $res['deduction_detail']['by_section'];
        $ded = fn (string $sec) => $i($D[$sec]['allowed'] ?? 0);
        $hp1 = $hp['properties'][0] ?? null;

        $huf = ($f['kind'] ?? 'individual') === 'huf';
        if ($huf) {
            // an HUF's name goes in full as the organisation name
            [$first, $sur] = ['', trim((string) ($p['name'] ?? ''))];
        }
        $personal = [
            'AssesseeName' => ['FirstName' => $first, 'SurNameOrOrgName' => $sur],
            'PAN' => strtoupper((string) ($p['pan'] ?? '')),
            'Address' => [
                'ResidenceNo' => (string) ($p['flatNo'] ?? ''),
                'RoadOrStreet' => (string) ($p['address'] ?? ''),
                'LocalityOrArea' => (string) ($p['locality'] ?? ($p['address'] ?? '')),
                'CityOrTownOrDistrict' => (string) ($p['city'] ?? ''),
                'StateCode' => self::STATE_CODES[strtolower(trim((string) ($p['state'] ?? '')))] ?? '99',
                'CountryCode' => '91',
                'PinCode' => (int) ($p['pincode'] ?? 0),
                'CountryCodeMobile' => 91,
                'MobileNo' => (int) preg_replace('/\D/', '', substr(preg_replace('/\D/', '', (string) ($p['mobile'] ?? '')), -10)),
                'EmailAddress' => (string) ($p['email'] ?? ''),
            ],
            'DOB' => $dob,
            'EmployerCategory' => ['central_govt' => 'CGOV', 'state_govt' => 'SGOV', 'psu' => 'PSU', 'pensioner' => 'PE', 'private' => 'OTH', 'other' => 'OTH', 'none' => 'NA'][$p['employer_category'] ?? 'private'] ?? 'OTH',
            'AadhaarCardNo' => (string) ($p['aadhaar'] ?? ''),
        ];
        if ($huf) {
            unset($personal['AadhaarCardNo']);
            $personal['EmployerCategory'] = 'NA';
        }
        if ($huf) {
            $personal['Status'] = 'H';
        }
        $filingStatus = [
            'ReturnFileSec' => $late ? 12 : 11,              // 11 = 139(1), 12 = 139(4)
            'OptOutNewTaxRegime' => $isNew ? 'N' : 'Y',
            'SeventhProvisio139' => 'N',
            'ItrFilingDueDate' => $res['due_date'],
        ];
        $taxComp = [
            'TotalTaxPayable' => $i($res['tax_before_rebate']),
            'Rebate87A' => $i($res['rebate_87a']),
            'TaxPayableOnRebate' => $i($res['tax_after_rebate']),
            'SurchargeOnTaxPayable' => $i($res['surcharge']),
            'EducationCess' => $i($res['cess']),
            'GrossTaxLiability' => $i($res['gross_tax_liability']),
            'Section89' => $i($res['relief_89']),
            'NetTaxLiability' => $i($res['net_tax_liability']),
            'TotalIntrstPay' => $i($I['total_interest'] + $res['fee_234f']),
            'IntrstPay' => [
                'IntrstPayUs234A' => $i($I['234A']['amount']),
                'IntrstPayUs234B' => $i($I['234B']['amount']),
                'IntrstPayUs234C' => $i($I['234C']['amount']),
                'LateFilingFee234F' => $i($res['fee_234f']),
            ],
            'TotTaxPlusIntrstPay' => $i($res['total_tax_and_interest']),
        ];
        $taxPaid = [
            'TaxesPaid' => ['AdvanceTax' => $i($T['advance_tax']), 'TDS' => $i($T['tds']), 'TCS' => $i($T['tcs']), 'SelfAssessmentTax' => $i($T['self_assessment']), 'TotalTaxesPaid' => $i($T['total'])],
            'BalTaxPayable' => $i($res['payable']),
        ];
        $refund = [
            'RefundDue' => $i($res['refund']),
            'BankAccountDtls' => ['AddtnlBankDetails' => [[
                'IFSCCode' => strtoupper((string) ($bank['ifsc'] ?? ($p['ifsc'] ?? ''))),
                'BankName' => (string) ($bank['bankName'] ?? ''),
                'BankAccountNo' => (string) ($bank['accountNo'] ?? ($p['accountNo'] ?? '')),
                'AccountType' => strtoupper((string) ($bank['accountType'] ?? 'SB')),
                'UseForRefund' => 'true',
            ]]],
        ];
        $viaUser = [
            'Section80C' => $i(($D['80C']['claimed'] ?? 0)), 'Section80CCC' => $i($D['80CCC']['claimed'] ?? 0),
            'Section80CCDEmployeeOrSE' => $i($D['80CCD(1)']['claimed'] ?? 0), 'Section80CCD1B' => $i($D['80CCD(1B)']['claimed'] ?? 0),
            'Section80CCDEmployer' => $i($D['80CCD(2)']['claimed'] ?? 0), 'Section80D' => $i($D['80D']['claimed'] ?? 0),
            'Section80DD' => $i($D['80DD']['claimed'] ?? 0), 'Section80DDB' => $i($D['80DDB']['claimed'] ?? 0),
            'Section80E' => $i($D['80E']['claimed'] ?? 0), 'Section80EE' => $i($D['80EE']['claimed'] ?? 0),
            'Section80EEA' => $i($D['80EEA']['claimed'] ?? 0), 'Section80EEB' => $i($D['80EEB']['claimed'] ?? 0),
            'Section80G' => $i($D['80G']['claimed'] ?? 0), 'Section80GG' => $i($D['80GG']['claimed'] ?? 0),
            'Section80GGC' => $i($D['80GGC']['claimed'] ?? 0), 'Section80U' => $i($D['80U']['claimed'] ?? 0),
            'Section80TTA' => $i($D['80TTA']['claimed'] ?? 0), 'Section80TTB' => $i($D['80TTB']['claimed'] ?? 0),
            'Section80CCH' => $i($D['80CCH']['claimed'] ?? 0),
        ];
        $via = [
            'Section80C' => $ded('80C'), 'Section80CCC' => $ded('80CCC'), 'Section80CCDEmployeeOrSE' => $ded('80CCD(1)'),
            'Section80CCD1B' => $ded('80CCD(1B)'), 'Section80CCDEmployer' => $ded('80CCD(2)'), 'Section80D' => $ded('80D'),
            'Section80DD' => $ded('80DD'), 'Section80DDB' => $ded('80DDB'), 'Section80E' => $ded('80E'), 'Section80EE' => $ded('80EE'),
            'Section80EEA' => $ded('80EEA'), 'Section80EEB' => $ded('80EEB'), 'Section80G' => $ded('80G'), 'Section80GG' => $ded('80GG'),
            'Section80GGC' => $ded('80GGC'), 'Section80U' => $ded('80U'), 'Section80TTA' => $ded('80TTA'), 'Section80TTB' => $ded('80TTB'),
            'Section80CCH' => $ded('80CCH'),
            'TotalChapVIADeductions' => $i($res['deductions']),
        ];
        $incomeDed = [
            'GrossSalary' => $i($S['gross']),
            'Salary' => $i(max(0, $S['gross'] - N::pos($inc['salary']['perquisites'] ?? 0))),
            'PerquisitesValue' => $i(N::pos($inc['salary']['perquisites'] ?? 0)),
            'ProfitsInSalary' => 0,
            'AllwncExemptUs10' => ['TotalAllwncExemptUs10' => $i($S['exempt_10'])],
            'NetSalary' => $i($S['net_salary']),
            'DeductionUs16' => $i($S['standard_deduction'] + $S['professional_tax'] + $S['entertainment']),
            'DeductionUs16ia' => $i($S['standard_deduction']),
            'EntertainmentAlw16ii' => $i($S['entertainment']),
            'ProfessionalTaxUs16iii' => $i($S['professional_tax']),
            'IncomeFromSal' => $i($S['income']),
            'TypeOfHP' => $hp1 ? ['self' => 'S', 'let' => 'L', 'deemed' => 'D'][$hp1['type']] : null,
            'GrossRentReceived' => $i($hp1['gross_rent'] ?? 0),
            'TaxPaidlocalAuth' => $i($hp1['municipal_tax'] ?? 0),
            'AnnualValue' => $i($hp1['nav'] ?? 0),
            'StandardDeduction' => $i($hp1['standard_deduction'] ?? 0),
            'InterestPayable' => $i($hp1['interest'] ?? 0),
            'TotalIncomeOfHP' => $i($hp['setoff_income']),
            'IncomeOthSrc' => $i($O['income']),
            'OthersInc' => ['OthersIncDtlsOthSrc' => array_values(array_filter([
                $O['savings'] ? ['OthSrcNatureDesc' => 'SAV', 'OthSrcNatureDescription' => 'Interest from Saving Account', 'OthSrcOthAmount' => $i($O['savings'])] : null,
                $O['fd'] ? ['OthSrcNatureDesc' => 'IFD', 'OthSrcNatureDescription' => 'Interest from Deposit(Bank/Post Office/Cooperative Society)', 'OthSrcOthAmount' => $i($O['fd'])] : null,
                $O['dividend'] ? ['OthSrcNatureDesc' => 'DIV', 'OthSrcNatureDescription' => 'Dividend', 'OthSrcOthAmount' => $i($O['dividend'])] : null,
                $O['family_pension'] ? ['OthSrcNatureDesc' => 'FAP', 'OthSrcNatureDescription' => 'Family pension', 'OthSrcOthAmount' => $i($O['family_pension'])] : null,
                ($O['other'] + $O['custom']) ? ['OthSrcNatureDesc' => 'OTH', 'OthSrcNatureDescription' => 'Any Other', 'OthSrcOthAmount' => $i($O['other'] + $O['custom'])] : null,
            ]))],
            'DeductionUs57iia' => $i($O['family_pension_deduction']),
            'GrossTotIncome' => $i($res['gross_total_income'] - $res['capital_gains']['ltcg_112a']),
            'GrossTotIncomeIncLTCG112A' => $i($res['gross_total_income']),
            'UsrDeductUndChapVIA' => $viaUser,
            'DeductUndChapVIA' => $via,
            'TotalIncome' => $i($res['total_income']),
        ];
        $tdsSal = [];
        $emps = array_values(array_filter((array) ($inc['salary']['employers'] ?? []), fn ($e) => is_array($e) && N::pos($e['tds'] ?? 0) > 0));
        if (count($emps) > 1) {
            foreach ($emps as $e) {
                $tdsSal[] = ['EmployerOrDeductorOrCollectDetl' => ['TAN' => strtoupper((string) ($e['tan'] ?? '')), 'EmployerOrDeductorOrCollecterName' => (string) ($e['employer'] ?? '')], 'IncChrgSal' => $i($e['gross'] ?? 0), 'TotalTDSSal' => $i($e['tds'])];
            }
        } elseif ($T['tds'] > 0 && N::pos($inc['taxesPaid']['tdsSalary'] ?? 0) > 0) {
            $tdsSal[] = ['EmployerOrDeductorOrCollectDetl' => ['TAN' => strtoupper((string) ($inc['salary']['employerTan'] ?? '')), 'EmployerOrDeductorOrCollecterName' => (string) ($inc['salary']['employer'] ?? '')], 'IncChrgSal' => $i($S['income']), 'TotalTDSSal' => $i(N::pos($inc['taxesPaid']['tdsSalary']))];
        }
        $payments = [];
        foreach ((array) ($inc['taxesPaid']['advanceTaxPayments'] ?? []) as $pay) {
            if (is_array($pay) && N::pos($pay['amount'] ?? 0) > 0) {
                $payments[] = ['BSRCode' => (string) ($pay['bsrCode'] ?? ''), 'DateDep' => (string) ($pay['date'] ?? ''), 'SrlNoOfChaln' => (int) ($pay['challanNo'] ?? 0), 'Amt' => $i($pay['amount'])];
            }
        }
        foreach ((array) ($inc['taxesPaid']['selfAssessmentPayments'] ?? []) as $pay) {
            if (is_array($pay) && N::pos($pay['amount'] ?? 0) > 0) {
                $payments[] = ['BSRCode' => (string) ($pay['bsrCode'] ?? ''), 'DateDep' => (string) ($pay['date'] ?? ''), 'SrlNoOfChaln' => (int) ($pay['challanNo'] ?? 0), 'Amt' => $i($pay['amount'])];
            }
        }
        $verification = [
            'Declaration' => $huf
                ? ['AssesseeVerName' => (string) ($p['kartaName'] ?? ''), 'FatherName' => (string) ($p['kartaFatherName'] ?? ''), 'AssesseeVerPAN' => strtoupper((string) ($p['kartaPan'] ?? ''))]
                : ['AssesseeVerName' => (string) ($p['name'] ?? ''), 'FatherName' => (string) ($p['fatherName'] ?? ''), 'AssesseeVerPAN' => strtoupper((string) ($p['pan'] ?? ''))],
            'Capacity' => $huf ? 'K' : 'S',
            'Place' => (string) ($p['city'] ?? ''),
        ];
        $creation = [
            'SWVersionNo' => '1.0', 'SWCreatedBy' => $meta['software_id'] ?? 'SW00000000', 'JSONCreatedBy' => $meta['software_id'] ?? 'SW00000000',
            'JSONCreationDate' => date('Y-m-d'), 'IntermediaryCity' => 'Delhi', 'Digest' => '-',
        ];

        $formNo = str_replace('-', '', $itr);   // ITR1 / ITR2 / ITR3 / ITR4
        $body = [
            'CreationInfo' => $creation,
            "Form_$formNo" => ['FormName' => $itr, 'AssessmentYear' => $ay, 'SchemaVer' => 'Ver1.0', 'FormVer' => 'Ver1.0'],
            'PersonalInfo' => $personal,
            'FilingStatus' => $filingStatus,
        ];

        if ($itr === 'ITR-1') {
            $incomeDed['LTCG112A'] = $i($res['capital_gains']['ltcg_112a']);
            $body['ITR1_IncomeDeductions'] = $incomeDed;
            $body['ITR1_TaxComputation'] = $taxComp;
        } elseif ($itr === 'ITR-4') {
            $B = $res['business'];
            $bz = (array) ($inc['business'] ?? []);
            $incomeDed['IncomeFromBusinessProf'] = $i($B['total']);
            $incomeDed['LTCG112A'] = $i($res['capital_gains']['ltcg_112a']);
            $body['IncomeDeductions'] = $incomeDed;
            $body['TaxComputation'] = $taxComp;
            $body['ScheduleBP'] = [
                'NatOfBus44AD' => $B['ad_turnover'] ? [['NameOfBusiness' => (string) ($bz['tradeName'] ?? ''), 'CodeAD' => (string) ($bz['natureCode'] ?? ''), 'Description' => (string) ($bz['nature'] ?? '')]] : [],
                'PersumptiveInc44AD' => [
                    'GrsTrnOverBank' => $i(N::pos($bz['adDigital'] ?? 0)),
                    'GrsTrnOverAnyOthMode' => $i(N::pos($bz['adCash'] ?? 0)),
                    'GrsTotalTrnOver' => $i($B['ad_turnover']),
                    'PersumptiveInc44AD6Per' => $i(N::pos($bz['adDigital'] ?? 0) * 0.06),
                    'PersumptiveInc44AD8Per' => $i(N::pos($bz['adCash'] ?? 0) * 0.08),
                    'TotPersumptiveInc44AD' => $i($B['ad_income']),
                ],
                'NatOfBus44ADA' => $B['ada_receipts'] ? [['NameOfBusiness' => (string) ($bz['tradeName'] ?? ''), 'CodeADA' => (string) ($bz['natureCode'] ?? ''), 'Description' => (string) ($bz['nature'] ?? '')]] : [],
                'PersumptiveInc44ADA' => ['GrsReceipt' => $i($B['ada_receipts']), 'TotPersumptiveInc44ADA' => $i($B['ada_income'])],
                'PersumptiveInc44AE' => ['TotPersumInc44AE' => $i($B['ae_income'])],
                'TotalPersumptiveInc' => $i($B['total']),
                'FinanclPartclrOfBusiness' => [
                    'PartnerMemOwnCapital' => $i(N::pos($bz['capital'] ?? 0)), 'SecuredLoans' => $i(N::pos($bz['loans'] ?? 0)),
                    'SundryCreditors' => $i(N::pos($bz['creditors'] ?? 0)), 'FixedAssets' => $i(N::pos($bz['fixedAssets'] ?? 0)),
                    'Inventories' => $i(N::pos($bz['stock'] ?? 0)), 'SundryDebtors' => $i(N::pos($bz['debtors'] ?? 0)),
                    'BalWithBanks' => $i(N::pos($bz['bankBalance'] ?? 0)), 'CashInHand' => $i(N::pos($bz['cashInHand'] ?? 0)),
                ],
                'GSTINNo' => (string) ($bz['gstin'] ?? ''),
            ];
        } else {
            // ITR-2 / ITR-3: main schedules (validate against the official schema before upload)
            $body['PartB-TI'] = [
                'Salaries' => $i($S['income']), 'IncomeFromHP' => $i($hp['setoff_income']),
                'ProfBusGain' => $i($res['business']['total']),
                'CapGain' => ['ShortTerm111A' => $i($res['capital_gains']['stcg_111a']), 'LongTerm112A' => $i($res['capital_gains']['ltcg_112a']), 'LongTerm112' => $i($res['capital_gains']['ltcg_112']), 'ShortTermAppRate' => $i($res['capital_gains']['stcg_slab']), 'VDA115BBH' => $i($res['capital_gains']['vda'])],
                'IncFromOS' => $i($O['income'] + $O['winnings']),
                'GrossTotalIncome' => $i($res['gross_total_income']),
                'DeductionsUnderScheduleVIA' => $i($res['deductions']),
                'TotalIncome' => $i($res['total_income']),
                'IncChargeableTaxSplRates' => $i($res['special_income']),
                'NetAgricultureIncomeOrOtherIncomeForRate' => $i($O['agricultural']),
            ];
            $body['PartB_TTI'] = $taxComp + ['TaxPaid' => $taxPaid];
            $body['ScheduleS'] = $incomeDed;
            $body['ScheduleHP'] = $hp['properties'];
            $body['ScheduleVIA'] = ['UsrDeductUndChapVIA' => $viaUser, 'DeductUndChapVIA' => $via];
            if ($itr === 'ITR-3') {
                $bz = (array) ($inc['business'] ?? []);
                $body['ScheduleBP'] = ['BusinessIncOthThanSpec' => ['NetPLFromBusiness' => $i($res['business']['net'])], 'TotalBP' => $i($res['business']['total'])];
                $body['PARTA_PL'] = ['GrossTurnover' => $i(N::pos($bz['turnover'] ?? 0)), 'OtherIncome' => $i(N::pos($bz['otherIncome'] ?? 0)), 'Expenses' => $i(N::pos($bz['expenses'] ?? 0)), 'Depreciation' => $i(N::pos($bz['depreciation'] ?? 0)), 'NetProfit' => $i($res['business']['net'])];
                $body['PARTA_BS'] = ['PropCap' => $i(N::pos($bz['capital'] ?? 0)), 'Loans' => $i(N::pos($bz['loans'] ?? 0)), 'SundryCred' => $i(N::pos($bz['creditors'] ?? 0)), 'FixedAssets' => $i(N::pos($bz['fixedAssets'] ?? 0)), 'Inventories' => $i(N::pos($bz['stock'] ?? 0)), 'SundryDebtors' => $i(N::pos($bz['debtors'] ?? 0)), 'BankBal' => $i(N::pos($bz['bankBalance'] ?? 0)), 'CashinHand' => $i(N::pos($bz['cashInHand'] ?? 0))];
            }
        }
        if ($itr === 'ITR-1' || $itr === 'ITR-4') {
            $body['TaxPaid'] = $taxPaid;
        }
        $body['Refund'] = $refund;
        $body['TDSonSalaries'] = ['TDSonSalary' => $tdsSal, 'TotalTDSonSalaries' => $i(array_sum(array_column($tdsSal, 'TotalTDSSal')))];
        $body['TaxPayments'] = ['TaxPayment' => $payments, 'TotalTaxPayments' => $i(array_sum(array_column($payments, 'Amt')))];
        $body['Verification'] = $verification;

        return ['ITR' => [$formNo => $body]];
    }
}
