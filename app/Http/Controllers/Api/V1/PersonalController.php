<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Filing;
use App\Services\FilingService;
use App\Support\Bi;
use App\Tax\ItrFormSelector;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Step 1: personal details, bank, residential status, 8 questions → ITR form. */
class PersonalController extends Controller
{
    public function __construct(private FilingService $filings, private ItrFormSelector $selector)
    {
    }

    public function show(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);

        return $this->ok([
            'personal' => $filing->personal,
            'answers' => $filing->answers,
            'questions' => ItrFormSelector::QUESTIONS,
            'unanswered' => ItrFormSelector::unanswered($filing->answers ?? []),
            'itr' => $filing->computation['itr'] ?? null,
            'checks' => $this->stepChecks($filing),
        ]);
    }

    public function update(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);
        if ($request->filled('pan')) {
            $request->merge(['pan' => strtoupper(trim((string) $request->input('pan')))]);
        }
        if ($request->filled('kartaPan')) {
            $request->merge(['kartaPan' => strtoupper(trim((string) $request->input('kartaPan')))]);
        }
        $huf = $filing->kind === 'huf';
        if ($request->filled('bank.ifsc')) {
            $bank = (array) $request->input('bank');
            $bank['ifsc'] = strtoupper(trim((string) $bank['ifsc']));
            $request->merge(['bank' => $bank]);
        }
        $v = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:125', $huf ? 'regex:/^[\pL0-9 .,&()\'\/-]+$/u' : 'regex:/^[\pL .\'-]+$/u'],
            'fatherName' => ['sometimes', 'nullable', 'string', 'max:125', 'regex:/^[\pL .\'-]*$/u'],
            'pan' => ['sometimes', $huf ? 'regex:/^[A-Z]{3}H[A-Z][0-9]{4}[A-Z]$/' : 'regex:/^[A-Z]{3}P[A-Z][0-9]{4}[A-Z]$/'],
            // HUF: the karta (manager) verifies the return
            'kartaName' => ['sometimes', 'nullable', 'string', 'max:125', 'regex:/^[\pL .\'-]*$/u'],
            'kartaPan' => ['sometimes', 'nullable', 'regex:/^[A-Z]{3}P[A-Z][0-9]{4}[A-Z]$/'],
            'kartaFatherName' => ['sometimes', 'nullable', 'string', 'max:125', 'regex:/^[\pL .\'-]*$/u'],
            'aadhaar' => ['sometimes', 'nullable', 'regex:/^[2-9][0-9]{11}$/'],
            'dob' => ['sometimes', 'date', 'before:today'],
            'gender' => ['sometimes', 'nullable', Rule::in(['M', 'F', 'O', ''])],
            'mobile' => ['sometimes', 'regex:/^[6-9][0-9]{9}$/'],
            'email' => ['sometimes', 'email', 'max:190'],
            'flatNo' => ['sometimes', 'nullable', 'string', 'max:50'],
            'address' => ['sometimes', 'nullable', 'string', 'max:200'],
            'locality' => ['sometimes', 'nullable', 'string', 'max:100'],
            'city' => ['sometimes', 'nullable', 'string', 'max:60'],
            'state' => ['sometimes', 'nullable', 'string', 'max:60'],
            'pincode' => ['sometimes', 'nullable', 'regex:/^[1-9][0-9]{5}$/'],
            'residency' => ['sometimes', Rule::in(['resident', 'rnor', 'nri'])],
            'employer_category' => ['sometimes', Rule::in(['central_govt', 'state_govt', 'psu', 'pensioner', 'private', 'other', 'none'])],
            'bank' => ['sometimes', 'array'],
            'bank.bankName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'bank.accountNo' => ['sometimes', 'nullable', 'regex:/^[0-9]{9,18}$/'],
            'bank.ifsc' => ['sometimes', 'nullable', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'],
            'bank.accountType' => ['sometimes', Rule::in(['SB', 'CA', 'CC', 'OD', 'NRO', 'OTH'])],
        ], [
            'pan.regex' => 'PAN must look like ABCPE1234F.',
            'kartaPan.regex' => 'Karta PAN must be an individual PAN (4th letter P), e.g. ABCPE1234F.',
            'name.regex' => 'Name can contain only letters, spaces, dots and hyphens.',
            'fatherName.regex' => 'Name can contain only letters, spaces, dots and hyphens.',
            'bank.ifsc.regex' => 'IFSC must be 11 characters like SBIN0001234.',
            'bank.accountNo.regex' => 'Account number must be 9–18 digits.',
            'pincode.regex' => 'PIN code must be 6 digits.',
        ]);
        // the return can only be for the account holder's own PAN (documents are checked against it)
        $accountPan = strtoupper((string) $request->user()->pan);
        if (isset($v['pan']) && $accountPan !== '' && $v['pan'] !== $accountPan) {
            throw \Illuminate\Validation\ValidationException::withMessages(['pan' => ['PAN must be the PAN of your account (' . $accountPan . '). You can only file your own return.']]);
        }
        $p = $filing->personal ?? [];
        if (isset($v['bank'])) {
            $v['bank'] = array_merge($p['bank'] ?? [], $v['bank']);
        }
        $filing->personal = array_merge($p, $v);
        $filing->save();
        $filing = $this->filings->refresh($filing);

        return $this->ok(['personal' => $filing->personal, 'itr' => $filing->computation['itr'] ?? null, 'checks' => $this->stepChecks($filing)], Bi::t('Saved.', 'सेव हो गया।'));
    }

    /** The 8 questions. Any subset can be sent. */
    public function answers(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);
        $v = $request->validate([
            'salary' => ['sometimes', 'nullable', 'boolean'],
            'houseProperty' => ['sometimes', 'nullable', Rule::in(['none', 'one', 'multiple'])],
            'capitalGains' => ['sometimes', 'nullable', 'boolean'],
            'business' => ['sometimes', 'nullable', Rule::in(['none', 'presumptive', 'regular'])],
            'foreignAssets' => ['sometimes', 'nullable', 'boolean'],
            'director' => ['sometimes', 'nullable', 'boolean'],
            'agri' => ['sometimes', 'nullable', 'boolean'],
            'highIncome' => ['sometimes', 'nullable', 'boolean'],
            'esopDeferred' => ['sometimes', 'nullable', 'boolean'],
            'broughtForwardLoss' => ['sometimes', 'nullable', 'boolean'],
            'tds194N' => ['sometimes', 'nullable', 'boolean'],
        ]);
        $filing->answers = array_merge($filing->answers ?? ItrFormSelector::emptyAnswers(), $v);
        $filing->save();
        $filing = $this->filings->refresh($filing);

        return $this->ok([
            'answers' => $filing->answers,
            'unanswered' => ItrFormSelector::unanswered($filing->answers),
            'itr' => $filing->computation['itr'],
            'itr_from_questions' => $this->selector->select($filing->engineData(), false),
        ], Bi::t('Answers saved. ITR form updated.', 'जवाब सेव हुए। ITR फ़ॉर्म अपडेट हुआ।'));
    }

    public function itrForm(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->individualOnly($filing);
        $f = $filing->engineData();

        return $this->ok([
            'recommended' => $this->selector->select($f, true),
            'from_questions' => $this->selector->select($f, false),
        ]);
    }

    private function stepChecks(Filing $filing): array
    {
        return array_values(array_filter($filing->validation['checks'] ?? [], fn ($c) => $c['step'] === 1));
    }
}
