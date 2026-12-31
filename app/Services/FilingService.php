<?php

namespace App\Services;

use App\Models\Filing;
use App\Models\User;
use App\Support\Bi;
use App\Tax\Documents\Autofill;
use App\Tax\Documents\DocumentCatalog;
use App\Tax\ItrFormSelector;
use App\Tax\ReturnValidator;
use App\Tax\TaxCalculator;
use DateTimeImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Orchestrates a filing: recompute after every change, step gating, dashboard summary.
 */
class FilingService
{
    public function __construct(
        private TaxCalculator $calc,
        private ItrFormSelector $selector,
        private ReturnValidator $validator,
        private CorporateService $corp,
    ) {
    }

    public function corporate(): CorporateService
    {
        return $this->corp;
    }

    public function calc(): TaxCalculator
    {
        return $this->calc;
    }

    public function create(User $user, ?int $taxYear = null): Filing
    {
        $taxYear ??= $this->calc->years()->defaultYear();
        $filing = $user->filings()->withTrashed()->firstOrNew(['tax_year' => $taxYear]);
        if ($filing->exists && $filing->trashed()) {
            $filing->restore();
        }
        if (!$filing->exists) {
            $filing->fill(Filing::defaultsFor($user, $taxYear));
            $kind = $user->kind();
            $filing->kind = $kind;
            if ($kind === 'huf') {
                // HUF: personal flow without salary questions
                $a = (array) $filing->answers;
                $a['salary'] = false;
                $filing->answers = $a;
            }
            if (\App\Tax\EntityKinds::isCorporate($kind)) {
                // companies / firms / AOP / trusts…: own data block, no personal answers
                $filing->business = \App\Tax\Corporate\CorporateDefaults::empty($kind, [
                    'name' => $user->name, 'pan' => $user->pan, 'dob' => $user->dob?->format('Y-m-d'),
                    'email' => $user->email, 'mobile' => $user->mobile, 'cin' => $user->registration_no,
                ]);
                $filing->itr_form = \App\Tax\Corporate\CorporateDefaults::itrForm($kind);
            }
            $filing->save();
            $filing->log('created');
        }

        return $this->refresh($filing);
    }

    /** Recompute ITR form, both regimes and validation; cache them on the filing. */
    public function refresh(Filing $filing): Filing
    {
        if ($filing->isCorporate()) {
            return $this->corp->refresh($filing);
        }
        $f = $filing->engineData();
        $itr = $this->selector->select($f, $this->hasData($f));
        $f['itr_form'] = $itr['type'];
        $cmp = $this->calc->compare($f);
        $val = $this->validator->run($f);

        // A change after validation (step 6) means the return must be checked again:
        // steps 6 and 7 are re-opened instead of staying ✓ with stale figures.
        $inputHash = self::inputHash($filing->engineData());
        $prev = (array) ($filing->computation ?? []);
        $validatedHash = $prev['validated_hash'] ?? null;
        $done = $filing->completed_steps ?? [];
        if (in_array(6, $done, true) && $filing->status !== 'filed') {
            if ($validatedHash === null) {
                $validatedHash = $inputHash;            // validated before this check existed
            } elseif ($validatedHash !== $inputHash) {
                $filing->completed_steps = array_values(array_diff($done, [6, 7]));
                $filing->current_step = min((int) $filing->current_step, 6);
                $validatedHash = null;
                $filing->log('revalidation_needed');
            }
        }

        $filing->itr_form = $itr['type'];
        $filing->computation = [
            'input_hash' => $inputHash,
            'validated_hash' => $validatedHash,
            'itr' => $itr,
            'best' => $cmp['best'],
            'saving' => $cmp['saving'],
            'new' => self::summary($cmp['new']),
            'old' => self::summary($cmp['old']),
            'computed_at' => now()->toIso8601String(),
        ];
        $filing->validation = $val;
        $filing->health_score = $val['health_score'];
        if (!in_array($filing->status, ['filed'], true)) {
            $filing->status = $val['can_proceed'] && in_array(6, $filing->completed_steps ?? [], true) ? 'ready' : ($filing->status === 'draft' ? 'draft' : 'in_progress');
        }
        $filing->save();

        return $filing;
    }

    /** Stable fingerprint of everything the user entered (key order and number types ignored). */
    public static function inputHash(array $f): string
    {
        unset($f['itr_form']);
        $norm = function ($v) use (&$norm) {
            if (is_array($v)) {
                if (!array_is_list($v)) {
                    ksort($v);
                }

                return array_map($norm, $v);
            }
            if (is_bool($v) || $v === null) {
                return $v;
            }
            if (is_numeric($v)) {
                return round((float) $v, 2);
            }

            $v = trim((string) $v);

            return $v === '' ? null : $v;
        };

        return md5(json_encode($norm($f)));
    }

    private function hasData(array $f): bool
    {
        return !empty($f['docs']) || in_array(3, $f['completed_steps'] ?? [], true)
            || (float) ($f['income']['salary']['gross'] ?? 0) > 0
            || (float) ($f['income']['otherSources']['fd'] ?? 0) > 0
            || !empty($f['income']['business']);
    }

    public static function summary(array $r): array
    {
        return [
            'regime' => $r['regime'],
            'gross_total_income' => $r['gross_total_income'],
            'deductions' => $r['deductions'],
            'total_income' => $r['total_income'],
            'tax_before_rebate' => $r['tax_before_rebate'],
            'rebate_87a' => $r['rebate_87a'],
            'surcharge' => $r['surcharge'],
            'cess' => $r['cess'],
            'net_tax_liability' => $r['net_tax_liability'],
            'interest' => $r['interest']['total_interest'],
            'fee_234f' => $r['fee_234f'],
            'taxes_paid' => $r['taxes_paid']['total'],
            'balance' => $r['balance'],
            'payable' => $r['payable'],
            'refund' => $r['refund'],
        ];
    }

    /** Full computation (both regimes, all working). */
    public function compare(Filing $filing, array $overrides = []): array
    {
        $f = array_replace_recursive($filing->engineData(), $overrides);
        $f['itr_form'] = $filing->itr_form ?? $this->selector->select($f)['type'];

        return $this->calc->compare($f);
    }

    public function chosenRegime(Filing $filing, ?array $cmp = null): string
    {
        $cmp ??= $this->compare($filing);

        return in_array($filing->regime_choice, ['new', 'old'], true) ? $filing->regime_choice : $cmp['best'];
    }

    // ------------------------------------------------------------------
    // Steps
    // ------------------------------------------------------------------

    /** Throw 423 if a step is still locked. */
    public function ensureUnlocked(Filing $filing, int $step): void
    {
        if (!config('taxsaathi.enforce_step_order') || $step <= 1) {
            return;
        }
        if ((int) $filing->current_step < $step) {
            $prev = $step - 1;
            $name = $filing->steps()[$prev] ?? (string) $prev;
            throw new HttpResponseException(response()->json([
                'success' => false,
                'message' => Bi::t("Please complete step $prev ($name) first.", "कृपया पहले चरण $prev ($name) पूरा करें।"),
                'current_step' => (int) $filing->current_step,
            ], 423));
        }
    }

    /**
     * Complete a step: returns [ok, blocking checks]. Moves current_step forward on success.
     */
    public function completeStep(Filing $filing, int $step): array
    {
        $this->ensureUnlocked($filing, $step);
        if ($filing->isCorporate()) {
            return $this->corp->completeStep($filing, $step);
        }
        if ($step === 2) {
            $this->autofill($filing, false);   // documents done → fill income & deductions
        }
        $filing = $this->refresh($filing);
        $checks = $filing->validation['checks'] ?? [];
        $blocking = array_values(array_filter($checks, function ($c) use ($step) {
            if ($c['status'] !== 'error') {
                return false;
            }

            // step 6 = everything; other steps = their own errors (window errors only block at 6/7)
            return $step >= 6 ? true : ($c['step'] === $step && $c['id'] !== 'window');
        }));
        if ($blocking) {
            return [false, $blocking];
        }
        $filing->markStep($step);
        if ($step === 6) {
            $filing->status = 'ready';
            $comp = (array) $filing->computation;
            $comp['validated_hash'] = $comp['input_hash'] ?? self::inputHash($filing->engineData());
            $filing->computation = $comp;
        }
        $filing->save();
        $filing->log('step_completed', ['step' => $step]);

        return [true, []];
    }

    public function autofill(Filing $filing, bool $overwrite = false): array
    {
        if ($filing->isCorporate()) {
            return $this->corp->autofill($filing);
        }
        $f = $filing->engineData();
        $auto = Autofill::build($f);
        $income = $filing->income ?? Filing::emptyIncome();
        foreach ($auto['income'] as $k => $v) {
            $income[$k] = is_array($v) ? Autofill::merge($income[$k] ?? null, $v, $overwrite) : ($overwrite || empty($income[$k]) ? $v : $income[$k]);
        }
        $filing->income = $income;
        $deductions = Autofill::merge($filing->deductions ?? Filing::emptyDeductions(), $auto['deductions'], $overwrite);
        // Fields that were auto-filled earlier and not edited by the user follow the documents
        // (e.g. a second Form 16 or more salary slips raise the totals).
        $owned = $filing->field_sources ?? [];
        $sections = ['salary' => 'salary', 'hp' => 'houseProperty', 'os' => 'otherSources', 'cg' => 'capitalGains', 'tp' => 'taxesPaid', 'b' => 'business'];
        foreach ($auto['src'] as $key => $from) {
            if (!isset($owned[$key])) {
                continue;
            }
            [$prefix, $field] = explode('.', $key, 2);
            if ($prefix === 'd') {
                $deductions[$field] = $auto['deductions'][$field] ?? ($deductions[$field] ?? 0);
            } elseif (isset($sections[$prefix]) && is_array($auto['income'][$sections[$prefix]] ?? null) && is_array($income[$sections[$prefix]] ?? null)) {
                $income[$sections[$prefix]][$field] = $auto['income'][$sections[$prefix]][$field] ?? $income[$sections[$prefix]][$field];
            }
        }
        // Auto-filled fields whose document was removed go back to empty
        foreach (array_diff_key($owned, $auto['src']) as $key => $from) {
            [$prefix, $field] = explode('.', $key, 2) + [1 => ''];
            if ($prefix === 'd' && array_key_exists($field, $deductions)) {
                $deductions[$field] = is_array($deductions[$field]) ? [] : 0;
            } elseif (isset($sections[$prefix]) && is_array($income[$sections[$prefix]] ?? null) && array_key_exists($field, $income[$sections[$prefix]])) {
                $income[$sections[$prefix]][$field] = 0;
            } else {
                continue;
            }
            unset($owned[$key]);
        }
        $filing->income = $income;
        $filing->deductions = $deductions;
        $filing->field_sources = array_merge($owned, $auto['src']);
        $filing->save();
        $filing->log('autofill', ['fields' => count($auto['src']), 'overwrite' => $overwrite]);

        return $auto['src'];
    }

    // ------------------------------------------------------------------
    // Dashboard
    // ------------------------------------------------------------------

    public function dashboard(Filing $filing): array
    {
        if ($filing->isCorporate()) {
            return $this->corp->dashboard($filing);
        }
        $years = $this->calc->years();
        $info = $years->info((int) $filing->tax_year);
        $comp = $filing->computation ?? [];
        $val = $filing->validation ?? [];
        $regime = in_array($filing->regime_choice, ['new', 'old'], true) ? $filing->regime_choice : ($comp['best'] ?? 'new');
        $r = $comp[$regime] ?? null;
        $status = $val['filing_status'] ?? $years->status((int) $filing->tax_year);
        $docs = $filing->documents()->get(['type', 'status']);
        $answers = $filing->answers ?? [];
        $required = array_values(array_filter(DocumentCatalog::ids(), fn ($id) => DocumentCatalog::required($id, $answers)));
        $have = $docs->whereIn('status', ['extracted', 'confirmed', 'not_applicable'])->pluck('type')->unique()->values()->all();
        $completed = $filing->completed_steps ?? [];

        return [
            'filing_id' => $filing->id,
            'tax_year' => $info + ['status' => $status, 'status_text' => \App\Tax\TaxYears::statusText($status)],
            'progress' => [
                'current_step' => (int) $filing->current_step,
                'completed_steps' => $completed,
                'percent' => (int) round(count($completed) / 7 * 100),
                'steps' => collect(Filing::STEPS)->map(fn ($k, $n) => ['step' => $n, 'key' => $k, 'done' => in_array($n, $completed, true), 'unlocked' => !config('taxsaathi.enforce_step_order') || $n <= (int) $filing->current_step])->values(),
            ],
            'recommended_itr' => $comp['itr'] ?? null,
            'regime' => ['chosen' => $regime, 'best' => $comp['best'] ?? null, 'saving' => $comp['saving'] ?? 0, 'auto' => !in_array($filing->regime_choice, ['new', 'old'], true)],
            'tax' => $r,
            'refund' => $r['refund'] ?? 0,
            'payable' => $r['payable'] ?? 0,
            'health_score' => $filing->health_score,
            'errors' => $val['errors'] ?? 0,
            'warnings' => $val['warnings'] ?? 0,
            'documents' => ['required' => $required, 'available' => $have, 'missing' => array_values(array_diff($required, $have))],
            'due_date' => $val['due_date'] ?? null,
            'status' => $filing->status,
        ];
    }

    public function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today');
    }
}
