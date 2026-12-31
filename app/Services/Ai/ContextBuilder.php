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
        if ($filing->isCorporate()) {
            return $this->corporate($filing, $step);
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
            'kind' => $filing->kind ?: 'individual',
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

    /** Company / firm return snapshot (ITR-6 / ITR-5). */
    private function corporate(Filing $filing, ?string $step): array
    {
        $corp = $this->filings->corporate();
        $b = $corp->data($filing);
        $res = $corp->compute($filing, null, $b);
        $info = $corp->years()->info((int) $filing->tax_year);
        $val = $filing->validation ?? [];
        $answers = $filing->docAnswers();
        $docs = $filing->documents()->get(['type', 'status'])->groupBy('type');
        $missing = [];
        foreach (DocumentCatalog::ids() as $id) {
            $st = $docs->has($id) ? $docs->get($id)->pluck('status')->all() : [];
            if (DocumentCatalog::required($id, $answers) && !array_intersect($st, ['extracted', 'confirmed', 'not_applicable'])) {
                $missing[] = DocumentCatalog::get($id)['name'];
            }
        }
        $baa = $corp->compare115BAA($filing, $b);
        $sum = \App\Services\CorporateService::summary($res);

        return [
            'step' => $step,
            'kind' => $filing->kind,
            'year_label' => $info['label'],
            'due_date' => $corp->dueDate($filing, $b),
            'audit_due_date' => $info['due_dates']['audit'],
            'belated_date' => $info['belated_date'],
            'filing_status' => $val['filing_status'] ?? null,
            'itr' => $filing->computation['itr'] ?? null,
            'answers' => [],
            'unanswered' => [],
            'comparison' => null,
            'regime' => $res['regime'],
            'result' => $sum + ['taxes_paid' => $res['taxes_paid']['total'], 'interest' => $res['interest']['total_interest']],
            'corporate' => [
                'form' => $res['form'] ?? $filing->itr_form,
                'exempt' => $res['exempt'] ?? null,
                'mmr' => $res['normal']['mmr'] ?? null,
                'shares_determinate' => $b['profile']['sharesDeterminate'] ?? null,
                'profit_before_tax' => $res['business']['pbt'] ?? 0,
                'business_income' => $res['business']['income'] ?? 0,
                'tax_depreciation' => $res['depreciation']['total'] ?? 0,
                'book_depreciation' => $res['business']['book_depreciation'] ?? 0,
                'disallowances' => $res['business']['disallowances_total'] ?? 0,
                'partners_40b' => !empty($res['business']['partners']) ? array_diff_key($res['business']['partners'], ['partners' => 1]) : null,
                'normal_tax' => $res['normal']['total'],
                'rate' => $res['normal']['rate'],
                'alternate' => array_intersect_key($res['alternate'], array_flip(['type', 'applicable', 'book_profit', 'adjusted_total_income', 'total', 'credit_created', 'credit_used', 'credit_carry_forward'])),
                'baa_tax' => $baa ? $baa['net_tax_liability'] : null,
                'carry_forward' => $res['set_off']['carry_forward'] ?? [],
            ],
            'business' => null,
            'unused' => [],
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
