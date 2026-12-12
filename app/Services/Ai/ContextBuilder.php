<?php

namespace App\Services\Ai;

use App\Models\Filing;
use App\Services\FilingService;
use App\Tax\Documents\DocumentCatalog;
use App\Tax\ItrFormSelector;

/** Compact, privacy-aware snapshot of a filing for the AI CA (no PAN / account numbers). */
class ContextBuilder
{
    public function __construct(private FilingService $filings)
    {
    }

    public function build(?Filing $filing, ?string $step = null): array
    {
        if (!$filing) {
            return ['step' => $step];
        }
        $years = $this->filings->calc()->years();
        $info = $years->info((int) $filing->tax_year);
        $comp = $filing->computation ?? [];
        $val = $filing->validation ?? [];
        $cmp = $this->filings->compare($filing);
        $regime = $this->filings->chosenRegime($filing, $cmp);
        $res = $cmp[$regime];
        $answers = $filing->answers ?? [];
        $docs = $filing->documents()->get(['type', 'status'])->groupBy('type');
        $missing = [];
        foreach (DocumentCatalog::ids() as $id) {
            $st = $docs->has($id) ? $docs->get($id)->pluck('status')->all() : [];
            if (DocumentCatalog::required($id, $answers) && !array_intersect($st, ['extracted', 'confirmed', 'not_applicable'])) {
                $missing[] = DocumentCatalog::get($id)['name'];
            }
        }

        return [
            'step' => $step,
            'year_label' => $info['label'],
            'due_date' => $val['due_date'] ?? $years->dueDate((int) $filing->tax_year, $filing->itr_form ?? 'ITR-1'),
            'audit_due_date' => $info['due_dates']['audit'],
            'belated_date' => $info['belated_date'],
            'filing_status' => $val['filing_status'] ?? null,
            'itr' => $comp['itr'] ?? null,
            'answers' => $answers,
            'unanswered' => ItrFormSelector::unanswered($answers),
            'age' => $res['age'],
            'residency' => $res['residency'],
            'comparison' => ['best' => $cmp['best'], 'saving' => $cmp['saving'], 'new' => FilingService::summary($cmp['new']), 'old' => FilingService::summary($cmp['old'])],
            'regime' => $regime,
            'result' => FilingService::summary($res),
            'income_heads' => [
                'salary' => $res['salary']['income'], 'house_property' => $res['house_property']['setoff_income'],
                'business' => $res['business']['total'], 'other_sources' => $res['other_sources']['income'],
                'capital_gains' => $res['capital_gains'],
            ],
            'business' => $res['business'],
            'unused' => $cmp['old']['deduction_detail']['unused'] ?? [],
            'deductions_old' => array_map(fn ($i) => ['section' => $i['section'], 'claimed' => $i['claimed'], 'allowed' => $i['eligible']], $cmp['old']['deduction_detail']['items']),
            'interest' => $res['interest'],
            'checks' => $val['checks'] ?? [],
            'health_score' => $filing->health_score,
            'missing_documents' => $missing,
            'documents' => $docs->map(fn ($g) => $g->last()->status)->all(),
        ];
    }

    /** Short text version for the LLM prompt. */
    public static function toPrompt(array $ctx): string
    {
        if (count($ctx) <= 1) {
            return 'No return started yet.';
        }
        $checks = array_map(fn ($c) => "[{$c['status']}] {$c['title']['en']}: {$c['detail']['en']}", array_filter($ctx['checks'], fn ($c) => $c['status'] !== 'pass'));
        $slim = $ctx;
        unset($slim['checks'], $slim['business']['checks']);

        return "USER'S RETURN (live numbers, rupees):\n" . json_encode($slim, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
            . "\n\nOPEN VALIDATION ISSUES:\n" . ($checks ? implode("\n", $checks) : 'none');
    }
}
