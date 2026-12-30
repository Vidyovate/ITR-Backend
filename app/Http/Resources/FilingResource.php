<?php

namespace App\Http\Resources;

use App\Models\Filing;
use App\Tax\TaxYears;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Filing */
class FilingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $years = new TaxYears(config('tax_rules.years'));
        $info = $years->info((int) $this->tax_year);
        $val = $this->validation ?? [];

        return [
            'id' => $this->id,
            'tax_year' => (int) $this->tax_year,
            'year' => [
                'label' => $info['label'], 'fy' => $info['fy'], 'ay' => $info['ay'], 'short' => $info['short'],
                'due_date' => $val['due_date'] ?? null, 'belated_date' => $info['belated_date'],
                'status' => $val['filing_status'] ?? null,
                'status_text' => isset($val['filing_status']) ? TaxYears::statusText($val['filing_status']) : null,
                'rules_known' => $info['rules_known'],
            ],
            'itr_form' => $this->itr_form,
            'itr' => $this->computation['itr'] ?? null,
            'regime_choice' => $this->regime_choice,
            'status' => $this->status,
            'current_step' => (int) $this->current_step,
            'completed_steps' => $this->completed_steps ?? [],
            'kind' => $this->kind ?? 'individual',
            'steps' => $this->resource->steps(),
            'business' => $this->resource->isCorporate() ? app(\App\Services\CorporateService::class)->data($this->resource) : null,
            'health_score' => $this->health_score,
            'personal' => $this->personal,
            'answers' => $this->answers,
            'income' => $this->income,
            'deductions' => $this->deductions,
            'field_sources' => $this->field_sources ?? (object) [],
            'computation' => $this->computation,
            'validation_summary' => [
                'errors' => $val['errors'] ?? 0, 'warnings' => $val['warnings'] ?? 0, 'passed' => $val['passed'] ?? 0,
                'can_proceed' => $val['can_proceed'] ?? false,
            ],
            'documents' => DocumentResource::collection($this->whenLoaded('documents')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
