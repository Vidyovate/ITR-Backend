<?php

namespace App\Tax\Corporate;

/**
 * Who is filing (from the PAN) and the empty data of a company / firm return.
 *
 * 4th letter of the PAN: P individual, C company (ITR-6), F firm / LLP (ITR-5).
 * Other holder types (H HUF, A AOP, B BOI, T trust, G government, L local authority,
 * J artificial juridical person) are not supported in the MVP.
 */
class CorporateDefaults
{
    public const STEPS = [1 => 'profile', 2 => 'documents', 3 => 'financials', 4 => 'business', 5 => 'other', 6 => 'tax', 7 => 'validation', 8 => 'summary'];

    public const STEP_NAMES = [
        'profile' => ['en' => 'Business profile', 'hi' => 'बिज़नेस प्रोफ़ाइल'],
        'documents' => ['en' => 'Documents', 'hi' => 'दस्तावेज़'],
        'financials' => ['en' => 'Financial statements', 'hi' => 'वित्तीय विवरण'],
        'business' => ['en' => 'Business income', 'hi' => 'बिज़नेस आय'],
        'other' => ['en' => 'Other income, losses & deductions', 'hi' => 'अन्य आय, घाटे व कटौती'],
        'tax' => ['en' => 'Tax calculation', 'hi' => 'टैक्स गणना'],
        'validation' => ['en' => 'Validation', 'hi' => 'जाँच'],
        'summary' => ['en' => 'Summary & preview', 'hi' => 'सारांश व प्रीव्यू'],
    ];

    /** individual | huf | company | firm | aop | boi | ajp | local | trust | null (not supported) */
    public static function kindFromPan(?string $pan): ?string
    {
        return \App\Tax\EntityKinds::fromPan($pan);
    }

    /** ITR-7 when the entity claims exemption (trust / institution / political party), ITR-6 for a company, ITR-5 otherwise. */
    public static function itrForm(string $kind, ?array $b = null): string
    {
        if (in_array($kind, \App\Tax\EntityKinds::ITR7_CAPABLE, true) && ($b['profile']['exemption'] ?? 'none') !== 'none') {
            return 'ITR-7';
        }

        return $kind === 'company' ? 'ITR-6' : 'ITR-5';
    }

    /** AOP / BOI / AJP / non-exempt trust: taxed at individual slab rates (115BAC by default) or at MMR. */
    public static function isPerson(string $kind): bool
    {
        return CorporateCalculator::isPerson($kind);
    }

    public static function empty(string $kind, array $user = []): array
    {
        $firm = $kind === 'firm';
        $person = self::isPerson($kind);

        return [
            'profile' => [
                'name' => (string) ($user['name'] ?? ''),
                'pan' => strtoupper((string) ($user['pan'] ?? '')),
                'registrationNo' => (string) ($user['cin'] ?? ''),        // CIN (company) / LLPIN (LLP)
                'entityType' => match ($kind) { 'firm' => 'firm', 'company' => 'private', 'aop' => 'aop', 'trust' => 'private_trust', default => $kind },
                // company: private | public ; firm: firm | llp ; aop: aop | society | cooperative ; trust: private_trust | public_trust
                'incorporationDate' => (string) ($user['dob'] ?? ''),
                'commencementDate' => '',
                'email' => (string) ($user['email'] ?? ''),
                'mobile' => (string) ($user['mobile'] ?? ''),
                'flatNo' => '', 'address' => '', 'locality' => '', 'city' => '', 'state' => '', 'pincode' => '',
                'domestic' => true,
                'natureOfBusiness' => '',
                'manufacturing' => false,
                // companies only
                'regime' => $person ? 'new' : 'normal', // company: normal | 115BAA | 115BAB | 115BA ; AOP / BOI / AJP / trust: new | old
                'regimeOptedEarlier' => false,         // 115BAA option, once exercised, cannot be withdrawn
                'regimeFormAck' => '', 'regimeFormDate' => '',
                'turnoverAbove400cr' => false,
                'babNonManufacturingIncome' => 0,
                'unlisted' => true,
                'startupDpiit' => false, 'startupNo' => '',
                'msme' => false, 'msmeNo' => '',
                // AOP / BOI: members and how their shares are fixed (section 167B)
                'sharesDeterminate' => true,
                'allMembersCompanies' => false,
                'members' => [],                       // name, pan, share %, incomeAboveExemption, isCompany
                // ITR-7: exemption claimed — none | sec11 (12A / 12AA / 12AB trust or institution) | sec10_23C | sec13A (political party)
                'exemption' => 'none',
                'registration' => ['section' => '12AB', 'number' => '', 'date' => '', 'validFrom' => '', 'validTo' => '', 'g80' => false, 'g80Number' => ''],
                'objects' => 'charitable',             // charitable | religious | both
                'audit' => [
                    'liable' => $kind === 'company', 'auditorName' => '', 'membershipNo' => '', 'firmName' => '', 'firmRegNo' => '',
                    'auditorPan' => '', 'reportDate' => '', 'reportFiledDate' => '', 'ackNo' => '', 'udin' => '',
                ],
                'principalOfficer' => ['name' => '', 'pan' => '', 'designation' => $firm ? 'Partner' : 'Director'],
                'bank' => ['bankName' => '', 'accountNo' => '', 'ifsc' => '', 'accountType' => 'CA'],
            ],
            'pl' => [
                'revenue' => 0, 'otherIncomeInterest' => 0, 'otherIncomeDividend' => 0, 'otherIncomeRent' => 0,
                'otherIncomeGains' => 0, 'otherIncomeExempt' => 0, 'otherIncomeBusiness' => 0,
                'materials' => 0, 'purchases' => 0, 'inventoryChange' => 0, 'employee' => 0, 'finance' => 0,
                'depreciation' => 0, 'otherExpenses' => 0, 'exceptional' => 0,
                'partnerRemuneration' => 0, 'partnerInterest' => 0,
                'taxCurrent' => 0, 'taxDeferred' => 0,
            ],
            'bs' => [
                'shareCapital' => 0, 'reserves' => 0, 'ltBorrowings' => 0, 'stBorrowings' => 0, 'tradePayables' => 0,
                'otherLiabilities' => 0, 'provisions' => 0,
                'ppe' => 0, 'cwip' => 0, 'intangibles' => 0, 'investments' => 0, 'inventories' => 0, 'receivables' => 0,
                'cash' => 0, 'loansAdvances' => 0, 'otherAssets' => 0,
            ],
            'adjustments' => [
                'expOtherHeads' => 0, 'disallow14A' => 0,
                'disallow36' => 0, 'disallow37' => 0, 'csr' => 0, 'disallow40a' => 0, 'tdsDefaultExpense' => 0,
                'disallow40A2b' => 0, 'cashPaymentsOverLimit' => 0, 'unpaid43B' => 0, 'msmeInterest' => 0, 'deemed41' => 0,
                'otherAdditions' => 0,
                'paid43BEarlier' => 0, 'allowed40Earlier' => 0, 'excess35' => 0, 'otherDeductions' => 0,
            ],
            'depreciation' => ['blocks' => []],
            'partners' => [],                       // firms: name, pan, share %, capital, interest, remuneration, working, authorised
            'other' => [
                'hp' => [],
                'cg' => ['stcg111A' => 0, 'ltcg112A' => 0, 'ltcgOther' => 0, 'stcgOther' => 0, 'vda' => 0],
                'os' => ['interest' => 0, 'dividend' => 0, 'other' => 0, 'winnings' => 0],
            ],
            'losses' => ['business' => [], 'houseProperty' => 0, 'unabsorbedDepreciation' => 0, 'matCredit' => [], 'amtCredit' => []],
            'deductions' => ['donations' => [], 'd80GGB' => 0, 'd80GGC' => 0, 'd80IAC' => 0, 'additionalEmployeeCost' => 0, 'dividendDistributed' => 0],
            'mat' => ['reserves' => 0, 'unascertained' => 0, 'dividend' => 0, 'exemptExpenses' => 0, 'revaluationDep' => 0, 'otherAdditions' => 0,
                'reserveWithdrawn' => 0, 'lowerOfLossOrDepreciation' => 0, 'otherDeductions' => 0],
            'taxes' => ['tds' => 0, 'tcs' => 0, 'advance' => [], 'selfAssessment' => []],
            // ITR-7 (trusts / institutions / political parties)
            'exempt' => [
                'receipts' => ['voluntary' => 0, 'corpus' => 0, 'corpusNotInvested' => 0, 'anonymous' => 0, 'foreign' => 0,
                    'grants' => 0, 'fees' => 0, 'interest' => 0, 'dividend' => 0, 'rent' => 0, 'businessIncidental' => 0,
                    'capitalGains' => 0, 'other' => 0, 'agricultural' => 0],
                'application' => ['revenue' => 0, 'capital' => 0, 'donationsToTrusts' => 0, 'donationsToTrustsCorpus' => 0,
                    'fromCorpus' => 0, 'fromLoans' => 0, 'loanRepaid' => 0, 'corpusRestored' => 0, 'depreciation' => 0,
                    'tdsDefault' => 0, 'cashOver10000' => 0, 'outsideIndia' => 0],
                'deemed9A' => ['amount' => 0, 'filedDate' => '', 'ackNo' => ''],
                'accumulation' => ['amount' => 0, 'form10Date' => '', 'ackNo' => '', 'purpose' => '', 'years' => 5],
                'priorAccumulations' => [],      // ay, amount, utilised, taxedEarlier
                'violation13' => 0,              // income not exempt because of section 13(1)(c) / (d)
                'party' => ['booksMaintained' => false, 'audited' => false, 'contributionReportFiled' => false, 'reportDate' => '', 'cashDonationsAbove2000' => 0],
            ],
            'shareholders' => [],                   // unlisted companies: name, pan, shares, percent
            'directors' => [],                      // name, din, pan, designation
        ];
    }

    /** Merge stored data over the empty shape so new keys always exist. */
    public static function normalise(?array $b, string $kind, array $user = []): array
    {
        $base = self::empty($kind, $user);
        $b = (array) ($b ?? []);
        foreach ($base as $k => $v) {
            if (!array_key_exists($k, $b)) {
                $b[$k] = $v;
            } elseif (is_array($v) && !array_is_list($v) && is_array($b[$k])) {
                $b[$k] = array_replace_recursive($v, $b[$k]);
                foreach ($v as $kk => $vv) {          // lists stay lists (not merged index by index)
                    if (is_array($vv) && array_is_list($vv) && isset($b[$k][$kk]) && is_array($b[$k][$kk])) {
                        $b[$k][$kk] = array_values($b[$k][$kk]);
                    }
                }
            }
        }

        return $b;
    }
}
