<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Filing;
use App\Services\Ai\RuleBasedCa;
use App\Tax\Documents\DocumentCatalog;
use App\Tax\ItrFormSelector;
use App\Tax\ItrJsonBuilder;
use App\Tax\TaxCalculator;
use Illuminate\Http\Request;

class MetaController extends Controller
{
    public function __construct(private TaxCalculator $calc)
    {
    }

    /** Everything a front-end needs to render the flow (public). */
    public function index(Request $request)
    {
        return $this->ok([
            'steps' => collect(Filing::STEPS)->map(fn ($k, $n) => ['step' => $n, 'key' => $k])->values(),
            'questions' => ItrFormSelector::QUESTIONS,
            'itr_forms' => ItrFormSelector::NAMES,
            'documents' => array_map(fn ($id) => DocumentCatalog::describe($id), DocumentCatalog::ids()),
            'tax_years' => $this->calc->years()->available(),
            'default_tax_year' => $this->calc->years()->defaultYear(),
            'regimes' => [
                'new' => ['en' => 'New regime (default, u/s 115BAC)', 'hi' => 'नई व्यवस्था (डिफ़ॉल्ट, 115BAC)'],
                'old' => ['en' => 'Old regime (with deductions)', 'hi' => 'पुरानी व्यवस्था (कटौतियों के साथ)'],
            ],
            'residency' => [
                'resident' => ['en' => 'Resident (ROR)', 'hi' => 'निवासी'],
                'rnor' => ['en' => 'Resident but not ordinarily resident', 'hi' => 'निवासी पर सामान्य निवासी नहीं'],
                'nri' => ['en' => 'Non-resident (NRI)', 'hi' => 'अनिवासी (NRI)'],
            ],
            'employer_categories' => [
                'central_govt' => ['en' => 'Central Government', 'hi' => 'केंद्र सरकार'], 'state_govt' => ['en' => 'State Government', 'hi' => 'राज्य सरकार'],
                'psu' => ['en' => 'Public sector undertaking', 'hi' => 'सार्वजनिक उपक्रम'], 'pensioner' => ['en' => 'Pensioner', 'hi' => 'पेंशनभोगी'],
                'private' => ['en' => 'Private / others', 'hi' => 'निजी / अन्य'], 'none' => ['en' => 'Not applicable', 'hi' => 'लागू नहीं'],
            ],
            'states' => array_map('ucwords', array_keys(ItrJsonBuilder::STATE_CODES)),
            'donation_categories' => [
                '100_no_limit' => ['en' => '100% without limit (PM CARES, PMNRF…)', 'hi' => '100% बिना सीमा (PM CARES, PMNRF…)'],
                '50_no_limit' => ['en' => '50% without limit (PM Drought Relief…)', 'hi' => '50% बिना सीमा'],
                '100_limit' => ['en' => '100% subject to 10% limit (family planning…)', 'hi' => '100% 10% सीमा के अधीन'],
                '50_limit' => ['en' => '50% subject to 10% limit (most trusts)', 'hi' => '50% 10% सीमा के अधीन (ज़्यादातर ट्रस्ट)'],
            ],
            'chat_suggestions' => collect(RuleBasedCa::SUGGESTIONS)->map(fn ($l) => array_map(fn ($s) => ['en' => $s[0], 'hi' => $s[1]], $l)),
            'languages' => ['en' => 'English', 'hi' => 'हिंदी'],
            'step_lock' => (bool) config('taxsaathi.enforce_step_order'),
        ]);
    }

    public function taxYears()
    {
        return $this->ok([
            'years' => $this->calc->years()->available(),
            'default' => $this->calc->years()->defaultYear(),
        ]);
    }

    /** Public calculator: quick tax estimate without an account (landing page). */
    public function quickEstimate(Request $request)
    {
        $v = $request->validate([
            'tax_year' => ['nullable', 'integer', 'min:2024', 'max:2035'],
            'age' => ['nullable', 'integer', 'min:0', 'max:120'],
            'salary' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'other_income' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'deductions_80c' => ['nullable', 'numeric', 'min:0'],
            'deductions_80d' => ['nullable', 'numeric', 'min:0'],
            'home_loan_interest' => ['nullable', 'numeric', 'min:0'],
        ]);
        $age = (int) ($v['age'] ?? 30);
        $fy = (int) ($v['tax_year'] ?? $this->calc->years()->defaultYear());
        $dob = sprintf('%d-01-01', $fy + 1 - $age - 1);
        $f = [
            'tax_year' => $fy,
            'personal' => ['dob' => $dob, 'residency' => 'resident'],
            'answers' => ['salary' => ($v['salary'] ?? 0) > 0, 'business' => 'none'],
            'income' => [
                'salary' => ['gross' => $v['salary'] ?? 0],
                'otherSources' => ['other' => $v['other_income'] ?? 0],
                'houseProperty' => ($v['home_loan_interest'] ?? 0) > 0 ? ['type' => 'self', 'interest' => $v['home_loan_interest']] : ['type' => 'none'],
            ],
            'deductions' => ['other80C' => $v['deductions_80c'] ?? 0, 'd80Self' => $v['deductions_80d'] ?? 0],
        ];
        $cmp = $this->calc->compare($f, ['filing_date' => date('Y-m-d')]);
        $pick = fn ($r) => ['total_income' => $r['total_income'], 'tax' => $r['net_tax_liability'], 'rebate_87a' => $r['rebate_87a'], 'slab_rows' => $r['slab_rows']];

        return $this->ok(['new' => $pick($cmp['new']), 'old' => $pick($cmp['old']), 'best' => $cmp['best'], 'saving' => $cmp['saving']]);
    }
}
