<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Filing;
use App\Services\FilingService;
use App\Support\Bi;
use App\Tax\BusinessCalculator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Step 3: income (auto-filled from documents, editable) + taxes paid. */
class IncomeController extends Controller
{
    private const MONEY = ['nullable', 'numeric', 'min:0', 'max:99999999999999'];

    public function __construct(private FilingService $filings)
    {
    }

    public function show(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);
        $cmp = $this->filings->compare($filing);
        $r = $cmp[$this->filings->chosenRegime($filing, $cmp)];

        return $this->ok([
            'income' => $filing->income,
            'field_sources' => $filing->field_sources ?? (object) [],
            'computed' => [
                'salary' => $r['salary'], 'house_property' => $r['house_property'], 'other_sources' => $r['other_sources'],
                'capital_gains' => $r['capital_gains'], 'business' => $r['business'], 'gross_total_income' => $r['gross_total_income'],
                'taxes_paid' => $r['taxes_paid'],
            ],
            'checks' => array_values(array_filter($filing->validation['checks'] ?? [], fn ($c) => $c['step'] === 3)),
        ]);
    }

    /** Partial update: send only the sections / fields that changed. */
    public function update(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);
        $this->filings->ensureUnlocked($filing, 3);
        $m = self::MONEY;
        $v = $request->validate([
            'salary' => ['sometimes', 'nullable', 'array'],
            'salary.employer' => ['sometimes', 'nullable', 'string', 'max:125'],
            'salary.employerTan' => ['sometimes', 'nullable', 'regex:/^[A-Za-z]{4}[0-9]{5}[A-Za-z]$/'],
            'salary.gross' => $m, 'salary.basic' => $m, 'salary.perquisites' => $m, 'salary.hraReceived' => $m,
            'salary.rentPaid' => $m, 'salary.profTax' => $m, 'salary.otherExemptAllowances' => $m, 'salary.entertainmentAllowance' => $m,
            'salary.metro' => ['sometimes', 'boolean'], 'salary.city' => ['sometimes', 'nullable', 'string', 'max:60'],
            'salary.landlordPan' => ['sometimes', 'nullable', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],

            'houseProperty' => ['sometimes', 'array'],
            'houseProperty.type' => ['sometimes', Rule::in(['none', 'self', 'let', 'deemed'])],
            'houseProperty.rent' => $m, 'houseProperty.municipalTax' => $m, 'houseProperty.interest' => $m,
            'houseProperty.preConstructionInterest' => $m, 'houseProperty.ownershipShare' => ['sometimes', 'numeric', 'min:1', 'max:100'],
            'houseProperties' => ['sometimes', 'array', 'max:20'],
            'houseProperties.*.type' => ['required', Rule::in(['self', 'let', 'deemed'])],
            'houseProperties.*.rent' => $m, 'houseProperties.*.municipalTax' => $m, 'houseProperties.*.interest' => $m,
            'houseProperties.*.preConstructionInterest' => $m, 'houseProperties.*.unrealisedRent' => $m, 'houseProperties.*.arrearsRent' => $m,
            'houseProperties.*.ownershipShare' => ['nullable', 'numeric', 'min:1', 'max:100'],
            'houseProperties.*.address' => ['nullable', 'string', 'max:200'],

            'otherSources' => ['sometimes', 'array'],
            'otherSources.savings' => $m, 'otherSources.fd' => $m, 'otherSources.dividend' => $m, 'otherSources.familyPension' => $m,
            'otherSources.other' => $m, 'otherSources.winnings' => $m, 'otherSources.agricultural' => $m,

            'capitalGains' => ['sometimes', 'array'],
            'capitalGains.stcg111A' => ['nullable', 'numeric'], 'capitalGains.ltcg112A' => ['nullable', 'numeric'],
            'capitalGains.ltcgOther' => ['nullable', 'numeric'], 'capitalGains.stcgOther' => ['nullable', 'numeric'], 'capitalGains.vda' => ['nullable', 'numeric'],

            'business' => ['sometimes', 'nullable', 'array'],
            'business.tradeName' => ['nullable', 'string', 'max:125'], 'business.nature' => ['nullable', 'string', 'max:200'],
            'business.natureCode' => ['nullable', 'string', 'max:10'],
            'business.gstin' => ['nullable', 'regex:/^[0-9]{2}[A-Za-z]{5}[0-9]{4}[A-Za-z][1-9A-Za-z][Zz][0-9A-Za-z]$/'],
            'business.adDigital' => $m, 'business.adCash' => $m, 'business.adDeclared' => $m,
            'business.adaReceipts' => $m, 'business.adaCash' => $m, 'business.adaDeclared' => $m,
            'business.aeVehicles' => ['nullable', 'integer', 'min:0', 'max:1000'], 'business.aeLightMonths' => ['nullable', 'integer', 'min:0'],
            'business.aeHeavyTonMonths' => ['nullable', 'numeric', 'min:0'], 'business.aeDeclared' => $m,
            'business.vehicles' => ['nullable', 'array', 'max:50'], 'business.vehicles.*.regNo' => ['nullable', 'string', 'max:20'],
            'business.vehicles.*.tonnage' => ['nullable', 'numeric', 'min:0', 'max:100'], 'business.vehicles.*.months' => ['nullable', 'integer', 'min:1', 'max:12'],
            'business.bookType' => ['nullable', Rule::in(['business', 'profession'])],
            'business.turnover' => $m, 'business.turnoverCash' => $m, 'business.otherIncome' => $m, 'business.expenses' => $m, 'business.depreciation' => $m,
            'business.debtors' => $m, 'business.creditors' => $m, 'business.stock' => $m, 'business.cashInHand' => $m,
            'business.capital' => ['nullable', 'numeric'], 'business.loans' => $m, 'business.fixedAssets' => $m, 'business.bankBalance' => ['nullable', 'numeric'],

            'custom' => ['sometimes', 'array', 'max:30'],
            'custom.*.head' => ['required', 'string', 'max:100'], 'custom.*.amount' => ['required', 'numeric', 'min:0'],

            'taxesPaid' => ['sometimes', 'array'],
            'taxesPaid.tdsSalary' => $m, 'taxesPaid.tdsOther' => $m, 'taxesPaid.tcs' => $m, 'taxesPaid.advanceTax' => $m, 'taxesPaid.selfAssessment' => $m,
            'taxesPaid.advanceTaxPayments' => ['sometimes', 'array', 'max:20'],
            'taxesPaid.advanceTaxPayments.*.date' => ['required', 'date'], 'taxesPaid.advanceTaxPayments.*.amount' => ['required', 'numeric', 'min:1'],
            'taxesPaid.advanceTaxPayments.*.bsrCode' => ['nullable', 'regex:/^[0-9]{7}$/'], 'taxesPaid.advanceTaxPayments.*.challanNo' => ['nullable', 'digits_between:1,5'],
            'taxesPaid.selfAssessmentPayments' => ['sometimes', 'array', 'max:20'],
            'taxesPaid.selfAssessmentPayments.*.date' => ['required', 'date'], 'taxesPaid.selfAssessmentPayments.*.amount' => ['required', 'numeric', 'min:1'],
            'taxesPaid.selfAssessmentPayments.*.bsrCode' => ['nullable', 'regex:/^[0-9]{7}$/'], 'taxesPaid.selfAssessmentPayments.*.challanNo' => ['nullable', 'digits_between:1,5'],
            'relief89' => $m,
        ]);

        $income = $filing->income ?? Filing::emptyIncome();
        $sources = $filing->field_sources ?? [];
        $prefix = ['salary' => 'salary', 'houseProperty' => 'hp', 'otherSources' => 'os', 'capitalGains' => 'cg', 'business' => 'b', 'taxesPaid' => 'tp'];
        foreach ($v as $section => $value) {
            if (is_array($value) && !array_is_list($value) && is_array($income[$section] ?? null)) {
                // assoc section → merge fields; lists inside (payments, vehicles) are replaced
                $income[$section] = array_merge($income[$section], $value);
                foreach (array_keys($value) as $field) {
                    unset($sources[($prefix[$section] ?? $section) . '.' . $field]);   // user-edited → no more ⚡ badge
                }
            } elseif ($section === 'business' && is_array($value)) {
                $income['business'] = array_merge(BusinessCalculator::empty(), $value);
            } else {
                $income[$section] = $value;
            }
        }
        $filing->income = $income;
        $filing->field_sources = $sources;
        $filing->save();
        $filing = $this->filings->refresh($filing);

        return $this->show($request, $filing)->setStatusCode(200);
    }

    public function addCustom(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);
        $this->filings->ensureUnlocked($filing, 3);
        $v = $request->validate(['head' => ['required', 'string', 'max:100'], 'amount' => ['required', 'numeric', 'min:1', 'max:99999999999999']]);
        $income = $filing->income ?? Filing::emptyIncome();
        $income['custom'][] = $v;
        $filing->income = $income;
        $filing->save();
        $this->filings->refresh($filing);

        return $this->ok($filing->income['custom'], Bi::t('Income head added.', 'आय का शीर्ष जोड़ा गया।'), 201);
    }

    public function removeCustom(Request $request, Filing $filing, int $index)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);
        $income = $filing->income ?? Filing::emptyIncome();
        abort_unless(isset($income['custom'][$index]), 404, 'Income head not found.');
        array_splice($income['custom'], $index, 1);
        $filing->income = $income;
        $filing->save();
        $this->filings->refresh($filing);

        return $this->ok($filing->income['custom'], Bi::t('Removed.', 'हटाया गया।'));
    }
}
