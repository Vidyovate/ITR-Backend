<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Filing;
use App\Services\FilingService;
use App\Services\ItrSchemaValidator;
use App\Support\Bi;
use App\Tax\Corporate\CorporateJsonBuilder;
use App\Tax\Corporate\CorporatePreviewBuilder;
use App\Tax\ItrJsonBuilder;
use App\Tax\ReturnPreviewBuilder;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/** Step 7: ITR-style preview, JSON download (for portal upload), PDF, e-filing (Phase 2). */
class SummaryController extends Controller
{
    public function __construct(private FilingService $filings, private ItrSchemaValidator $schema)
    {
    }

    private function build(Filing $filing): array
    {
        $filing = $this->filings->refresh($filing);
        if ($filing->isCorporate()) {
            $corp = $this->filings->corporate();
            $b = $corp->data($filing);
            $res = $corp->compute($filing, null, $b);
            $info = $corp->years()->info((int) $filing->tax_year);
            $preview = ($res['form'] ?? null) === 'ITR-7'
                ? \App\Tax\Exempt\ExemptPreviewBuilder::build($b, $res, $filing->validation, $info)
                : CorporatePreviewBuilder::build($b, $res, $filing->validation, $info);

            return [$filing, $b, $res, $preview, $info];
        }
        $f = $filing->engineData();
        $f['itr_form'] = $filing->itr_form;
        $cmp = $this->filings->compare($filing);
        $regime = $this->filings->chosenRegime($filing, $cmp);
        $res = $cmp[$regime];
        $info = $this->filings->calc()->years()->info((int) $filing->tax_year);
        $preview = ReturnPreviewBuilder::build($f, $res, $filing->computation['itr'], $filing->validation, $info);

        return [$filing, $f, $res, $preview, $info];
    }

    public function show(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        [$filing, , , $preview] = $this->build($filing);
        $val = $filing->validation;

        return $this->ok($preview + [
            'can_export' => $val['can_proceed'],
            'blocking' => array_values(array_filter($val['checks'], fn ($c) => $c['status'] === 'error')),
            'health_score' => $filing->health_score,
        ]);
    }

    /** JSON for upload on incometax.gov.in (offline mode). Blocked while errors exist. */
    public function exportJson(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        [$filing, $f, $res, , $info] = $this->build($filing);
        if ($blocked = $this->blocked($filing)) {
            return $blocked;
        }
        $json = $filing->isCorporate()
            ? (($res['form'] ?? null) === 'ITR-7'
                ? \App\Tax\Exempt\ExemptJsonBuilder::build($f, $res, ['fy_start' => (int) $filing->tax_year, 'filing_status' => $filing->validation['filing_status'], 'due_date' => $filing->validation['due_date'] ?? '', 'software_id' => config('taxsaathi.itr.software_id')])
                : CorporateJsonBuilder::build($f, $res, ['fy_start' => (int) $filing->tax_year, 'filing_status' => $filing->validation['filing_status'], 'due_date' => $filing->validation['due_date'] ?? '', 'software_id' => config('taxsaathi.itr.software_id')]))
            : ItrJsonBuilder::build($f, $res, $filing->itr_form, ['filing_status' => $filing->validation['filing_status'], 'software_id' => config('taxsaathi.itr.software_id')]);
        $schema = $this->schema->validate($json, $filing->itr_form, (int) $filing->tax_year + 1);
        $filing->log('export_json', ['itr' => $filing->itr_form, 'schema_valid' => $schema['valid']]);
        $pan = $filing->isCorporate() ? ($f['profile']['pan'] ?? 'PAN') : ($filing->personal['pan'] ?? 'PAN');
        $name = sprintf('%s_%s_AY%d.json', $filing->itr_form, strtoupper((string) $pan), (int) $filing->tax_year + 1);

        if ($request->boolean('download')) {
            return response()->streamDownload(fn () => print(json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)), $name, ['Content-Type' => 'application/json']);
        }

        return $this->ok(['file_name' => $name, 'schema_validation' => $schema, 'itr_json' => $json]);
    }

    public function exportPdf(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        [$filing, , , $preview, $info] = $this->build($filing);
        // dompdf cannot shape Devanagari: Hindi PDF needs a Devanagari font; English is the safe default.
        $lang = $request->query('lang') === 'hi' ? 'hi' : 'en';
        $warnings = array_values(array_filter($filing->validation['checks'], fn ($c) => $c['status'] !== 'pass'));
        $pdf = Pdf::loadView('pdf.return', ['filing' => $filing, 'preview' => $preview, 'year' => $info, 'lang' => $lang, 'warnings' => $warnings])->setPaper('a4');
        $filing->log('export_pdf');

        return $pdf->download(sprintf('%s_preview_%s.pdf', $filing->itr_form, $filing->tax_year));
    }

    /** Phase 2 — direct e-filing through ERI APIs. */
    public function efile(Request $request, Filing $filing)
    {
        $this->own($request, $filing);

        return $this->fail(Bi::t('Direct e-filing will be enabled after ERI approval (Phase 2). Please download the JSON and upload it on incometax.gov.in for now.', 'ERI मंज़ूरी के बाद सीधी ई-फाइलिंग शुरू होगी (फेज़ 2)। अभी JSON डाउनलोड करके incometax.gov.in पर अपलोड करें।'), 423, ['phase' => 2, 'locked' => true]);
    }

    private function blocked(Filing $filing)
    {
        $val = $filing->validation;
        $valStep = $filing->isCorporate() ? 7 : 6;
        $stepDone = !config('taxsaathi.enforce_step_order') || in_array($valStep, $filing->completed_steps ?? [], true);
        if ($val['can_proceed'] && $stepDone) {
            return null;
        }

        return $this->fail(
            $stepDone ? Bi::t('Fix the errors in validation before downloading the return.', 'रिटर्न डाउनलोड करने से पहले वैलिडेशन की गलतियाँ ठीक करें।')
                : Bi::t("Complete step $valStep (validation) first.", "पहले चरण $valStep (वैलिडेशन) पूरा करें।"),
            422,
            ['blocking' => array_values(array_filter($val['checks'], fn ($c) => $c['status'] === 'error'))]
        );
    }
}
