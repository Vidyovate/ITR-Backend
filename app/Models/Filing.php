<?php

namespace App\Models;

use App\Tax\BusinessCalculator;
use App\Tax\Documents\DocumentCatalog;
use App\Tax\ItrFormSelector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Filing extends Model
{
    use SoftDeletes;

    public const STEPS = [1 => 'personal', 2 => 'documents', 3 => 'income', 4 => 'deductions', 5 => 'tax', 6 => 'validation', 7 => 'summary'];

    protected $fillable = [
        'user_id', 'kind', 'business', 'tax_year', 'itr_form', 'regime_choice', 'status', 'current_step', 'completed_steps',
        'personal', 'answers', 'income', 'deductions', 'field_sources', 'computation', 'validation',
        'health_score', 'planned_filing_date', 'acknowledgement_no', 'filed_at',
    ];

    protected function casts(): array
    {
        return [
            'tax_year' => 'integer',
            'current_step' => 'integer',
            'health_score' => 'integer',
            'completed_steps' => 'array',
            'personal' => 'encrypted:array',      // encrypted at rest (APP_KEY)
            'answers' => 'array',
            'income' => 'encrypted:array',
            'deductions' => 'encrypted:array',
            'business' => 'encrypted:array',      // company / firm return data
            'field_sources' => 'array',
            'computation' => 'array',
            'validation' => 'array',
            'planned_filing_date' => 'date:Y-m-d',
            'filed_at' => 'datetime',
        ];
    }

    public function isCorporate(): bool
    {
        return \App\Tax\EntityKinds::isCorporate($this->kind);
    }

    /** Step list for this kind of return (individual 7 steps, company / firm 8). */
    public function steps(): array
    {
        return $this->isCorporate() ? \App\Tax\Corporate\CorporateDefaults::STEPS : self::STEPS;
    }

    public function lastStep(): int
    {
        return max(array_keys($this->steps()));
    }

    /** What the document checklist needs to know. */
    public function docAnswers(): array
    {
        if (!$this->isCorporate()) {
            return ($this->answers ?? []) + ($this->kind === 'huf' ? ['_kind' => 'huf'] : []);
        }

        $b = (array) ($this->business ?? []);

        return ['_kind' => $this->kind, 'audit' => !empty($b['profile']['audit']['liable']),
            '_itr' => \App\Tax\Corporate\CorporateDefaults::itrForm((string) $this->kind, $b), '_exemption' => $b['profile']['exemption'] ?? 'none'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function chatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(FilingActivity::class);
    }

    /** Fresh filing pre-filled from the user's account. */
    public static function defaultsFor(User $user, int $taxYear): array
    {
        return [
            'tax_year' => $taxYear,
            'status' => 'draft',
            'current_step' => 1,
            'completed_steps' => [],
            'personal' => [
                'name' => $user->name, 'pan' => $user->pan, 'dob' => $user->dob?->format('Y-m-d'),
                'mobile' => $user->mobile, 'email' => $user->email,
                'fatherName' => '', 'gender' => '', 'aadhaar' => '',
                'kartaName' => '', 'kartaPan' => '', 'kartaFatherName' => '',   // HUF only
                'flatNo' => '', 'address' => '', 'locality' => '', 'city' => '', 'state' => '', 'pincode' => '',
                'residency' => 'resident', 'employer_category' => 'private',
                'bank' => ['bankName' => '', 'accountNo' => '', 'ifsc' => '', 'accountType' => 'SB'],
            ],
            'answers' => ItrFormSelector::emptyAnswers(),
            'income' => self::emptyIncome(),
            'deductions' => self::emptyDeductions(),
            'field_sources' => [],
        ];
    }

    public static function emptyIncome(): array
    {
        return [
            'salary' => ['employer' => '', 'employerTan' => '', 'gross' => 0, 'basic' => 0, 'perquisites' => 0, 'hraReceived' => 0, 'rentPaid' => 0, 'city' => '', 'metro' => false, 'landlordPan' => '', 'profTax' => 0, 'otherExemptAllowances' => 0, 'entertainmentAllowance' => 0],
            'houseProperty' => ['type' => 'none', 'rent' => 0, 'municipalTax' => 0, 'interest' => 0],
            'houseProperties' => [],
            'otherSources' => ['savings' => 0, 'fd' => 0, 'dividend' => 0, 'familyPension' => 0, 'other' => 0, 'winnings' => 0, 'agricultural' => 0],
            'capitalGains' => ['stcg111A' => 0, 'ltcg112A' => 0, 'ltcgOther' => 0, 'stcgOther' => 0, 'vda' => 0],
            'business' => null,
            'custom' => [],
            'taxesPaid' => ['tdsSalary' => 0, 'tdsOther' => 0, 'tcs' => 0, 'advanceTax' => 0, 'selfAssessment' => 0, 'advanceTaxPayments' => [], 'selfAssessmentPayments' => []],
            'relief89' => 0,
        ];
    }

    public static function emptyDeductions(): array
    {
        return [
            'epf' => 0, 'ppf' => 0, 'elss' => 0, 'lic' => 0, 'homeLoanPrincipal' => 0, 'tuitionFees' => 0, 'nsc' => 0, 'ssy' => 0, 'fd5yr' => 0, 'other80C' => 0,
            'ccc80' => 0, 'ccd1' => 0, 'ccd1b' => 0, 'ccd2' => 0, 'cch80' => 0,
            'd80Self' => 0, 'd80Parents' => 0, 'd80PreventiveSelf' => 0, 'd80PreventiveParents' => 0, 'parentsSenior' => false, 'spouseSenior' => false, 'd80PaidInCash' => false,
            'dd80' => ['amount' => 0, 'severe' => false], 'u80' => ['claim' => false, 'severe' => false], 'ddb80' => ['amount' => 0, 'senior' => false],
            'e80' => 0, 'ee80' => 0, 'eea80' => 0, 'eeb80' => 0,
            'donations80G' => [], 'ggc80' => 0, 'gg80Rent' => 0,
        ];
    }

    /** Plain array for the tax engine (App\Tax). */
    /** Documents combined by type (e.g. two Form 16s, 12 salary slips). */
    public function aggregatedDocs(): array
    {
        $byType = [];
        foreach ($this->documents()->orderBy('id')->get() as $d) {
            $byType[$d->type][] = ['id' => $d->id, 'status' => $d->status, 'data' => $d->confirmed_data ?? $d->extracted_data ?? []];
        }
        $docs = [];
        foreach ($byType as $type => $list) {
            if ($agg = DocumentCatalog::aggregate($type, $list)) {
                $docs[$type] = $agg;
            }
        }

        return $docs;
    }

    public function engineData(): array
    {
        $docs = $this->aggregatedDocs();
        if ($this->isCorporate()) {
            return [
                'tax_year' => (int) $this->tax_year,
                'kind' => $this->kind,
                'business' => $this->business ?? [],
                'docs' => $docs,
                'filing_date' => $this->planned_filing_date?->format('Y-m-d'),
            ];
        }
        $income = $this->income ?? self::emptyIncome();
        if (($this->answers['business'] ?? 'none') !== 'none' && empty($income['business'])) {
            $income['business'] = BusinessCalculator::empty();
        }

        return [
            'tax_year' => (int) $this->tax_year,
            'kind' => $this->kind ?: 'individual',
            'personal' => $this->personal ?? [],
            'answers' => $this->answers ?? ItrFormSelector::emptyAnswers(),
            'income' => $income,
            'deductions' => $this->deductions ?? self::emptyDeductions(),
            'docs' => $docs,
            'regime_choice' => $this->regime_choice,
            'itr_form' => $this->itr_form,
            'filing_date' => $this->planned_filing_date?->format('Y-m-d'),
        ];
    }

    public function markStep(int $step): void
    {
        $done = collect($this->completed_steps ?? [])->push($step)->unique()->sort()->values()->all();
        $this->completed_steps = $done;
        $this->current_step = max((int) $this->current_step, min($this->lastStep(), $step + 1));
        if ($this->status === 'draft') {
            $this->status = 'in_progress';
        }
    }

    public function log(string $action, array $meta = []): void
    {
        $this->activities()->create(['user_id' => $this->user_id, 'action' => $action, 'meta' => $meta]);
    }
}
