<?php

/*
| Tax rules for companies (ITR-6) and firms / LLPs (ITR-5), keyed by the first year of the
| financial year (2025 = FY 2025-26 = AY 2026-27).
|
| Source: the Income Tax Department's own Excel utilities for AY 2026-27
|   ITR-6 v1.2 — sheet "Tax" (B4, H11, E31, D50…), "MAT", "MATC", "DPM_DOA"
|   ITR-5 v1.6 — sheet "Tax" (J2, C14…), "AMT"
| Everything here can be changed without touching code.
*/

$base = [
    'company' => [
        // Domestic company: 25% if turnover / gross receipts of the year before last (FY 2023-24 for
        // AY 2026-27) is up to ₹400 crore, otherwise 30%. Foreign company 35%.
        'rates' => ['domestic_small' => 0.25, 'domestic' => 0.30, 'foreign' => 0.35, '115BA' => 0.25, '115BAA' => 0.22, '115BAB' => 0.15, '115BAB_other' => 0.22],
        'small_turnover_limit' => 4000000000,        // ₹400 crore
        // surcharge on income-tax: [above ₹1 cr, above ₹10 cr]
        'surcharge' => ['domestic' => [0.07, 0.12], 'foreign' => [0.02, 0.05]],
        'surcharge_115BAA' => 0.10,                  // flat, whatever the income (115BAA / 115BAB)
        'mat_rate' => 0.15,                          // 115JB on book profit (9% for IFSC units — not in MVP)
        'mat_credit_years' => 15,
    ],
    'firm' => [
        'rate' => 0.30,
        'surcharge' => [0.12, 0.12],                 // 12% above ₹1 crore
        'amt_rate' => 0.185,                         // 115JC (only when Chapter VI-A "C" / 10AA / 35AD deductions are claimed)
        'amt_credit_years' => 15,
        // section 40(b): partners' interest and remuneration
        'partner_interest_max_rate' => 0.12,         // simple interest on capital
        'remuneration' => ['first_slab' => 600000, 'first_min' => 300000, 'first_pct' => 0.90, 'rest_pct' => 0.60],
    ],
    'surcharge_thresholds' => [10000000, 100000000],  // ₹1 crore, ₹10 crore
    'cess' => 0.04,
    'special_rates' => ['stcg111A' => 0.20, 'ltcg112A' => 0.125, 'ltcg112A_exempt' => 125000, 'ltcgOther' => 0.125, 'winnings' => 0.30, 'vda' => 0.30],
    'hp_standard_deduction' => 0.30,
    'hp_loss_setoff_limit' => 200000,
    'business_loss_years' => 8,
    'speculative_loss_years' => 4,
    'cash_payment_limit' => 10000,                   // 40A(3)
    'tds_default_disallow_pct' => 0.30,              // 40(a)(ia)
    // depreciation blocks (rule 5, Appendix I) — rate in %, half rate for assets used < 180 days
    'depreciation_blocks' => [
        'pm15' => ['rate' => 15, 'group' => 'Plant & machinery', 'label' => ['en' => 'Plant & machinery (general)', 'hi' => 'प्लांट व मशीनरी (सामान्य)'], 'additional' => true],
        'pm30' => ['rate' => 30, 'group' => 'Plant & machinery', 'label' => ['en' => 'Motor vehicles used in hiring business', 'hi' => 'किराये के कारोबार के वाहन'], 'additional' => false],
        'pm40' => ['rate' => 40, 'group' => 'Plant & machinery', 'label' => ['en' => 'Computers, software, energy-saving devices', 'hi' => 'कंप्यूटर, सॉफ़्टवेयर, ऊर्जा बचत उपकरण'], 'additional' => true],
        'b5' => ['rate' => 5, 'group' => 'Building', 'label' => ['en' => 'Building — residential', 'hi' => 'भवन — आवासीय'], 'additional' => false],
        'b10' => ['rate' => 10, 'group' => 'Building', 'label' => ['en' => 'Building — office / factory', 'hi' => 'भवन — ऑफ़िस / फ़ैक्टरी'], 'additional' => false],
        'b40' => ['rate' => 40, 'group' => 'Building', 'label' => ['en' => 'Temporary structures', 'hi' => 'अस्थायी ढाँचे'], 'additional' => false],
        'f10' => ['rate' => 10, 'group' => 'Furniture', 'label' => ['en' => 'Furniture & fittings', 'hi' => 'फ़र्नीचर व फिटिंग'], 'additional' => false],
        'i25' => ['rate' => 25, 'group' => 'Intangible', 'label' => ['en' => 'Intangible assets (patents, licences, know-how)', 'hi' => 'अमूर्त संपत्ति (पेटेंट, लाइसेंस)'], 'additional' => false],
        's20' => ['rate' => 20, 'group' => 'Ships', 'label' => ['en' => 'Ships', 'hi' => 'जहाज़'], 'additional' => false],
    ],
    'additional_depreciation_rate' => 20,            // 32(1)(iia) on new plant & machinery (manufacturing)
    'max_depreciation_rate_new_regime' => 40,        // 115BA/BAA/BAB: rates above 40% restricted, no additional depreciation
    // Chapter VI-A deductions a company / firm may claim, and which survive 115BAA / 115BAB
    'deductions' => [
        '80G' => ['company' => true, 'firm' => true, 'new_regime' => false],
        '80GGB' => ['company' => true, 'firm' => false, 'new_regime' => false],
        '80GGC' => ['company' => false, 'firm' => true, 'new_regime' => false],
        '80IAC' => ['company' => true, 'firm' => true, 'new_regime' => false, 'amt' => true],
        '80JJAA' => ['company' => true, 'firm' => true, 'new_regime' => true, 'amt' => true],
        '80M' => ['company' => true, 'firm' => false, 'new_regime' => true],
    ],
    'g80_qualifying_limit' => 0.10,                  // 10% of adjusted gross total income for "limited" donations
];

return [
    'years' => [
        2025 => $base,
        2026 => $base,
    ],
];
