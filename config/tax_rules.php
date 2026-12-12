<?php

/*
|--------------------------------------------------------------------------
| Tax rules, one entry per tax year (key = FY start year).
|--------------------------------------------------------------------------
| The engine (app/Tax) has NO hard-coded year or rate. Everything comes from
| here. New Budget = copy the latest entry, change what the Budget changed.
|
| Source for 2025 (FY 2025-26 / AY 2026-27): Income Tax Department Excel
| utilities ITR-1/2/3/4 AY 2026-27 (formulas + VBA extracted in the CA
| workbooks), CBDT press release 28-09-2026 (audit due date), Budget 2026.
| A tax professional must re-verify every value before production use.
*/

$base = [
    'act' => '1961',

    // Slabs: [upper limit (null = no limit), rate]
    'slabs' => [
        'new' => [[400000, 0.0], [800000, 0.05], [1200000, 0.10], [1600000, 0.15], [2000000, 0.20], [2400000, 0.25], [null, 0.30]],
        'old' => [[250000, 0.0], [500000, 0.05], [1000000, 0.20], [null, 0.30]],
    ],
    // Old-regime basic exemption by age (resident individuals only)
    'old_basic_exemption' => ['normal' => 250000, 'senior' => 300000, 'super_senior' => 500000],
    'senior_age' => 60,
    'super_senior_age' => 80,

    'standard_deduction' => ['new' => 75000, 'old' => 50000],          // sec 16(ia)
    'family_pension_deduction' => ['new' => 25000, 'old' => 15000],    // sec 57(iia): 1/3rd, capped
    'professional_tax_max' => 2500,                                     // sec 16(iii), old regime only
    'entertainment_allowance_max' => 5000,                              // sec 16(ii), govt employees, old regime

    'rebate_87a' => [
        'new' => ['limit' => 1200000, 'max' => 60000, 'marginal_relief' => true],
        'old' => ['limit' => 500000, 'max' => 12500, 'marginal_relief' => false],
    ],

    // Surcharge on total income: [threshold above which the rate applies, rate]
    'surcharge' => [[5000000, 0.10], [10000000, 0.15], [20000000, 0.25], [50000000, 0.37]],
    'surcharge_max_new_regime' => 0.25,
    'surcharge_max_special_income' => 0.15,   // 111A / 112A / 112 / dividend portion
    'cess' => 0.04,

    'special_rates' => [
        'stcg_111a' => 0.20,
        'ltcg_112a' => 0.125,
        'ltcg_112' => 0.125,     // other LTCG (no indexation, transfers after 23-07-2024)
        'winnings' => 0.30,      // 115BB
        'vda' => 0.30,           // 115BBH crypto / VDA
    ],
    'ltcg_112a_exemption' => 125000,

    'house_property' => [
        'standard_deduction_rate' => 0.30,
        'self_occupied_interest_cap' => 200000,   // old regime, aggregate of self-occupied houses
        'loss_setoff_cap' => 200000,              // old regime, HP loss vs other heads
        'max_self_occupied' => 2,
    ],

    'deductions' => [
        '80C_aggregate' => 150000,              // 80C + 80CCC + 80CCD(1)
        '80CCD1_salary_rate' => 0.10,           // employee: 10% of salary
        '80CCD1_self_employed_rate' => 0.20,    // self-employed: 20% of GTI
        '80CCD1B' => 50000,
        '80CCD2_rate' => ['new' => 0.14, 'old_private' => 0.10, 'old_government' => 0.14],
        '80D' => ['self' => 25000, 'self_senior' => 50000, 'parents' => 25000, 'parents_senior' => 50000, 'preventive' => 5000],
        '80DD' => ['normal' => 75000, 'severe' => 125000],
        '80U' => ['normal' => 75000, 'severe' => 125000],
        '80DDB' => ['normal' => 40000, 'senior' => 100000],
        '80EE' => 50000,
        '80EEA' => 150000,
        '80EEB' => 150000,
        '80G_qualifying_rate' => 0.10,          // 10% of adjusted GTI for "with qualifying limit" donations
        '80G_cash_limit' => 2000,
        '80GG' => ['monthly' => 5000, 'annual' => 60000, 'ati_rate' => 0.25],
        '80TTA' => 10000,
        '80TTB' => 50000,
        // Deductions allowed in the new regime (115BAC)
        'new_regime_allowed' => ['80CCD(2)', '80CCH', '80JJAA'],
    ],

    'hra' => [
        'metro_rate' => 0.50,
        'non_metro_rate' => 0.40,
        'rent_excess_rate' => 0.10,
        'metro_cities' => ['mumbai', 'delhi', 'new delhi', 'kolkata', 'chennai'],
        'landlord_pan_rent_limit' => 100000,
    ],

    'presumptive' => [
        '44AD_digital_rate' => 0.06,
        '44AD_cash_rate' => 0.08,
        '44AD_limit' => 20000000,               // Rs 2 Cr
        '44AD_limit_digital' => 30000000,       // Rs 3 Cr if cash receipts <= 5%
        '44ADA_rate' => 0.50,
        '44ADA_limit' => 5000000,               // Rs 50 L
        '44ADA_limit_digital' => 7500000,       // Rs 75 L if cash receipts <= 5%
        '44AE_per_vehicle_month' => 7500,       // up to 12 MT GVW
        '44AE_per_ton_month' => 1000,           // heavy goods vehicle (> 12 MT)
        '44AE_heavy_tonnage' => 12,
        '44AE_max_vehicles' => 10,
        'cash_share_for_higher_limit' => 0.05,
    ],
    'audit_44ab' => [
        'business' => 10000000,                 // Rs 1 Cr
        'business_digital' => 100000000,        // Rs 10 Cr if cash <= 5%
        'profession' => 5000000,                // Rs 50 L
    ],

    'itr_limits' => [
        'itr1_max_income' => 5000000,
        'itr4_max_income' => 5000000,
        'agri_max' => 5000,
        'ltcg_112a_in_itr1_itr4' => 125000,
    ],

    'interest' => [
        'rate_per_month' => 0.01,
        'advance_tax_threshold' => 10000,       // sec 208
        '234b_paid_ratio' => 0.90,
        // 234C instalments: due MM-DD (in FY), cumulative %, safe-harbour %, months of interest
        '234c' => [
            ['due' => '06-15', 'pct' => 0.15, 'safe' => 0.12, 'months' => 3],
            ['due' => '09-15', 'pct' => 0.45, 'safe' => 0.36, 'months' => 3],
            ['due' => '12-15', 'pct' => 0.75, 'safe' => 0.75, 'months' => 3],
            ['due' => '03-15', 'pct' => 1.00, 'safe' => 1.00, 'months' => 1],
        ],
    ],
    'fee_234f' => ['default' => 5000, 'small' => 1000, 'small_income_limit' => 500000],

    'refund_or_payable_rounding' => 10,   // sec 288B
    'total_income_rounding' => 10,        // sec 288A
];

return [
    // Years not listed fall back to the latest one (with a warning in the API)
    'years' => [
        // FY 2025-26 · AY 2026-27 (Budget 2025 rates)
        2025 => array_replace_recursive($base, [
            'act' => '1961',
            'due_dates' => [
                'ITR-1' => '2026-07-31',
                'ITR-2' => '2026-07-31',
                'ITR-3' => '2026-08-31',   // non-audit business/profession (Budget 2026 change)
                'ITR-4' => '2026-08-31',
                'audit' => '2026-11-21',   // extended by CBDT press release 28-09-2026
            ],
            'belated_date' => '2026-12-31',
            'revised_date' => '2026-12-31',
        ]),

        // Tax year 2026-27 (Income-tax Act 2025; Budget 2026: slabs unchanged)
        2026 => array_replace_recursive($base, [
            'act' => '2025',
            'due_dates' => [
                'ITR-1' => '2027-07-31',
                'ITR-2' => '2027-07-31',
                'ITR-3' => '2027-08-31',
                'ITR-4' => '2027-08-31',
                'audit' => '2027-10-31',
            ],
            'belated_date' => '2027-12-31',
            'revised_date' => '2028-03-31',   // Budget 2026: revised return up to 31 March (fee after 31 Dec)
        ]),
    ],
];
