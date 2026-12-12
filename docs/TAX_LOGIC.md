# Tax logic — what is implemented, where it comes from, what a CA must verify

Sources:
- The four CA workbooks `ITR1/2/3/4_AY26-27_Simplified.xlsx`. These are the **Income Tax Department's
  AY 2026-27 Excel utilities** with the macros removed. They include `_Tax_Calc_Logic`, `_Formula_Inventory` and `_Validation_Rules`.
- Due dates: AY 2026-27 calendar, plus the CBDT press release of 28-09-2026 (audit cases → 21-11-2026).
  Budget 2026: ITR-3/ITR-4 non-audit cases → 31 Aug, and the revised-return window becomes 31 March from tax year 2026-27.
- All values are in `config/tax_rules.php`. Unit tests are in `tests/Unit/TaxCalculatorTest.php`; every expected value there was worked out by hand.

## Implemented (FY 2025-26 / AY 2026-27)

| Area | Rule | Utility reference |
|---|---|---|
| New-regime slabs | 0–4 L nil, 4–8 L 5%, 8–12 L 10%, 12–16 L 15%, 16–20 L 20%, 20–24 L 25%, > 24 L 30% | CALC-011 `calcTaxPayableOnTINTR` |
| Old-regime slabs | 2.5 L / 3 L (60+) / 5 L (80+) basic exemption (for residents only), then 5% / 20% / 30% | CALC-005, CALC-012 |
| Age | Age on 31 March; a person born on 1 April counts as a year older | `calculateAge` |
| 87A | New: total income ≤ 12 L → rebate up to 60,000; marginal relief above 12 L; no rebate on special-rate tax. Old: ≤ 5 L → up to 12,500 (no rebate on 112A). Residents only | Income Details AO177 |
| Standard deduction | 75,000 (new) / 50,000 (old); family pension 1/3 capped at 25,000 / 15,000 | AO73, AZ110 |
| Salary | HRA 10(13A) = least of three (old only); professional tax 16(iii) and entertainment 16(ii) (old only) | AO71–AO76 |
| House property | NAV − 30% − interest; self-occupied interest capped at 2 L in old, nil in new; HP loss set-off capped at 2 L in old, not allowed in new (carried forward) | AO80–AO82, HP K76 |
| Capital gains | 111A @20%, 112A @12.5% above 1.25 L, 112 @12.5%, VDA @30%, winnings @30%; unused basic exemption is used against 111A/112A/112 (residents only) | AO175, Tax Calculated |
| Business | 44AD 6% / 8% (limit 2 Cr, or 3 Cr if cash ≤ 5%); 44ADA 50% (50 L / 75 L); 44AE ₹7,500 per vehicle-month and ₹1,000 per ton-month above 12 MT (max 10 vehicles); books P&L; business loss is not set off against salary | BP O26, O42, N54/O54, VBA-0085/0090 |
| 44AB audit | Business 1 Cr (10 Cr if cash ≤ 5%), profession 50 L, and the lower-than-presumptive-profit case → due date changes to the audit date | `audit_44ab` |
| VI-A | 80C + 80CCC + 80CCD(1) together ≤ 1.5 L; 80CCD(1B) 50 k; 80CCD(2): 14% in new, 10% / 14% (govt) in old; 80D 25 k / 50 k + parents 25 k / 50 k, 5 k preventive within the limit; 80DD / 80U 75 k / 1.25 L; 80DDB 40 k / 1 L; 80E; 80EE 50 k; 80EEA / 80EEB 1.5 L; 80G 100% / 50% with the 10% ATI qualifying limit and no cash above 2,000; 80GG min(60 k, 25% ATI, rent − 10% ATI), not allowed with HRA; 80TTA 10 k / 80TTB 50 k (60+ residents); 80GGC. Total VI-A ≤ GTI excluding special-rate income. New regime allows only 80CCD(2) and 80CCH | AN115–AN161 |
| Agricultural income | Partial integration when agri income > 5,000 and normal income > the basic exemption | `NetAgricultureIncomeOrOtherIncomeForRate` |
| Surcharge | 10% / 15% / 25% / 37% above 50 L / 1 Cr / 2 Cr / 5 Cr (new regime capped at 25%); 15% cap on 111A/112A/112 tax; marginal relief at every threshold | Tax Calculated B51–B60, F111 |
| Cess | 4% of tax + surcharge | AO180 |
| Rounding | Total income to the nearest ₹10 (288A); payable / refund to the nearest ₹10 (288B); interest principal floored to ₹100 | AO164, CALC-033 |
| 234A | 1% per month or part, from the day after the due date until filing, on tax − TDS − TCS − advance tax − SAT paid by the due date | CALC-024 |
| 234B | If advance tax < 90% of assessed tax (≥ 10,000): 1% per month from 1 April until filing; principal reduced by SAT payments month by month | CALC-032, CALC-036 |
| 234C | 15/45/75/100% instalments with the 12% and 36% safe harbours; 44AD/44ADA → only 15 March; senior citizens without business income are exempt | CALC-030 |
| 234F | Filed after the due date and GTI above the basic exemption → ₹5,000 (₹1,000 if total income ≤ 5 L) | CALC-034 |

## Bugs in the React prototype that are fixed in the backend
1. Surcharge had no marginal relief, and the 15% cap on 111A/112A was not applied.
2. 80CCD(2) had no cap. It is now 14% of basic + DA in the new regime, and 10% / 14% in the old regime.
3. Interest u/s 234A / 234B / 234C and the 234F fee were missing. They are now computed from the challan dates.
4. Old-regime 87A also gave rebate on 112A tax. Now 112A is excluded.
5. Senior-citizen slabs were also given to NRIs. Now they are for residents only.
6. A business loss was dropped completely. Now it is set off against non-salary income and the rest is carried forward.
7. Total income and refund / payable were not rounded as per sections 288A / 288B.
8. Family-pension deduction, agricultural partial integration, multiple house properties, 80G categories and the cash limit, 80GG, 80DD / 80U / 80DDB, 80EE / EEA / EEB were all missing. They are added now.
9. The due date for ITR-3/ITR-4 non-audit cases is now 31 August, and for audit cases it is 21 November 2026 (as extended).

## Simplifications in the MVP (tell the user / CA)
- Capital losses are not set off within the CG head (no STCL vs LTCG etc.). A negative CG is treated as nil and noted as carry-forward. Brought-forward losses (CFL / BFLA) are not supported, so such cases go to ITR-2/3 with a warning.
- The exemption on 234C shortfalls caused by capital gains or dividends arising after an instalment date is not applied.
- Section 89 relief is taken as an input (no Form 10E computation).
- Foreign assets (Schedule FA), AMT, clubbing, DTAA, ESOP deferral and specified-business rules are not computed. They only change the ITR form selection.
- The ITR-2/ITR-3 JSON has the main schedules only. Validate it against the official schema before you upload.
- The `_Validation_Rules` sheets have 1,100–2,900 field-format rules each. The MVP implements the rules that affect correctness (PAN, TAN, IFSC, GSTIN, PIN, mobile, limits, mismatches). The official schema validation catches the rest.

## Checklist for the CA
- [ ] Every value in `config/tax_rules.php` for 2025 and 2026
- [ ] 80D: senior status of self/spouse vs parents; preventive check-up is within the limit
- [ ] The 15% surcharge cap on dividend income (currently applied only to 111A/112A/112)
- [ ] 234C on presumptive income combined with salary
- [ ] The section 115BAC(6) / Form 10-IEA wording for business cases
