<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentResource;
use App\Jobs\ExtractDocumentJob;
use App\Models\Document;
use App\Models\Filing;
use App\Services\Extraction\ExtractionService;
use App\Services\FilingService;
use App\Services\Security\VirusScanner;
use App\Support\Bi;
use App\Support\SecureFiles;
use App\Tax\Documents\DocumentCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Step 2: documents — upload, AI extraction, review / confirm, auto-fill. */
class DocumentController extends Controller
{
    public function __construct(private FilingService $filings, private ExtractionService $extraction)
    {
    }

    /** Checklist for this filing (what to upload, required or optional, status) + uploaded documents. */
    public function index(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $answers = $filing->docAnswers();
        $docs = $filing->documents()->orderBy('id')->get();
        $checklist = [];
        foreach (DocumentCatalog::ids() as $id) {
            $d = DocumentCatalog::describe($id, $answers);
            if (!$d['visible'] && !$docs->where('type', $id)->count()) {
                continue;
            }
            $mine = $docs->where('type', $id)->values();
            $usable = $mine->whereIn('status', ['extracted', 'confirmed']);
            $d['status'] = $usable->isNotEmpty()
                ? ($usable->contains('status', 'extracted') ? 'extracted' : 'confirmed')
                : ($mine->last()?->status ?? 'pending');
            $d['count'] = $usable->count();
            $d['documents'] = DocumentResource::collection($mine);
            $checklist[] = $d;
        }
        // Salary slips can stand in for Form 16
        $slipsDone = collect($checklist)->firstWhere('type', 'salaryslip')['status'] ?? null;
        foreach ($checklist as &$c) {
            if ($c['type'] === 'form16' && in_array($slipsDone, ['extracted', 'confirmed'], true) && !in_array($c['status'], ['extracted', 'confirmed'], true)) {
                $c['status'] = 'covered_by_slips';
            }
        }
        unset($c);
        $required = collect($checklist)->where('required', true);

        return $this->ok([
            'checklist' => $checklist,
            'required_total' => $required->count(),
            'required_done' => $required->whereIn('status', ['extracted', 'confirmed', 'not_applicable', 'covered_by_slips'])->count(),
            'hints' => $this->hints($filing),
        ]);
    }

    /**
     * Upload one or more files (multipart: type, file  — or files[] for several at once, password?).
     * Several files are allowed for types like form16 (job change), salaryslip, bank, rent, health, cg…;
     * their figures are added up. For single-file types (26AS, AIS, TIS, books) a new upload replaces the old one.
     */
    public function store(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->filings->ensureUnlocked($filing, 2);
        $cfg = config('taxsaathi.extraction');
        $fileRule = ['file', 'max:' . $cfg['max_kb'], 'mimes:' . implode(',', $cfg['mimes'])];
        $v = $request->validate([
            'type' => ['required', Rule::in(array_values(array_filter(DocumentCatalog::ids(), fn ($id) => in_array($filing->kind ?? 'individual', DocumentCatalog::kinds($id), true))))],
            'file' => array_merge(['required_without:files'], $fileRule),
            'files' => ['required_without:file', 'array', 'max:24'],
            'files.*' => $fileRule,
            'password' => ['nullable', 'string', 'max:64'],
        ]);
        $files = $request->file('files') ?: [$request->file('file')];
        $multiple = DocumentCatalog::multiple($v['type']);
        if (!$multiple && count($files) > 1) {
            return $this->fail(Bi::t('Only one file can be uploaded for this document.', 'इस दस्तावेज़ के लिए केवल एक फ़ाइल अपलोड हो सकती है।'), 422);
        }
        // virus scan first (VIRUS_SCAN=clamdscan|clamscan) — nothing is stored if any file fails
        foreach ($files as $file) {
            $scan = VirusScanner::scan($file->getRealPath());
            if (!$scan['ok']) {
                return $scan['reason'] === 'infected'
                    ? $this->fail(Bi::t('"' . $file->getClientOriginalName() . '" looks unsafe (virus found) and was not uploaded.', '"' . $file->getClientOriginalName() . '" असुरक्षित लगती है (वायरस मिला), इसलिए अपलोड नहीं हुई।'), 422)
                    : $this->fail(Bi::t('Files cannot be checked for viruses right now. Please try again in a few minutes.', 'अभी फ़ाइलों की वायरस जाँच नहीं हो पा रही। कृपया कुछ मिनट बाद फिर कोशिश करें।'), 503);
            }
        }

        $out = [];
        foreach ($files as $file) {
            $path = SecureFiles::store($file, $cfg['dir'] . '/' . $filing->id);
            $doc = $filing->documents()->create([
                'user_id' => $request->user()->id,
                'type' => $v['type'],
                'original_name' => $file->getClientOriginalName(),
                'path' => $path,
                'mime' => $file->getClientMimeType(),
                'size' => $file->getSize(),
                'sha256' => hash_file('sha256', $file->getRealPath()),
                'status' => 'uploaded',
            ]);
            $filing->log('document_uploaded', ['type' => $v['type'], 'document_id' => $doc->id]);
            ExtractDocumentJob::dispatch($doc, $v['password'] ?? null);
            $out[] = $doc->refresh();
        }
        $failed = collect($out)->where('status', 'failed');

        return $this->ok([
            'document' => new DocumentResource($out[0]),
            'documents' => DocumentResource::collection(collect($out)),
            'hints' => $this->hints($filing->fresh()),
        ], $failed->isNotEmpty()
            ? Bi::t($failed->count() . ' file(s) could not be used: ' . $failed->first()->errorText('en'), $failed->count() . ' फ़ाइल इस्तेमाल नहीं हो सकी: ' . $failed->first()->errorText('hi'))
            : Bi::t(count($out) . ' file(s) uploaded. Please review the extracted figures and confirm.', count($out) . ' फ़ाइल अपलोड हुई। निकाले गए आंकड़े जाँचकर कन्फ़र्म करें।'), 201);
    }

    /** No file? Type the figures yourself: { type, data: {...} } → saved as a confirmed document. */
    public function manual(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $this->filings->ensureUnlocked($filing, 2);
        $request->validate(['type' => ['required', Rule::in(array_values(array_filter(DocumentCatalog::ids(), fn ($id) => in_array($filing->kind ?? 'individual', DocumentCatalog::kinds($id), true))))]]);
        $doc = $filing->documents()->create(['user_id' => $request->user()->id, 'type' => $request->input('type'), 'original_name' => 'manual entry', 'status' => 'uploaded', 'extraction_engine' => 'manual']);

        return $this->confirm($request, $doc);
    }

    public function show(Request $request, Document $document)
    {
        $this->ownDoc($request, $document);

        return $this->ok(new DocumentResource($document));
    }

    /** Re-run extraction (e.g. with the PDF password). */
    public function extract(Request $request, Document $document)
    {
        $this->ownDoc($request, $document);
        $v = $request->validate(['password' => ['nullable', 'string', 'max:64']]);
        abort_unless($document->path, 422, 'This document has no file (manual entry).');
        $doc = $this->extraction->process($document, $v['password'] ?? null);
        $this->filings->refresh($doc->filing);

        return $this->ok(new DocumentResource($doc));
    }

    /** User reviews / edits the extracted figures and confirms them. Body: { data: { field: value, … } } */
    public function confirm(Request $request, Document $document)
    {
        $this->ownDoc($request, $document);
        $fields = DocumentCatalog::get($document->type)['fields'];
        $rules = ['data' => ['required', 'array']];
        foreach ($fields as $k => [$type]) {
            $rules["data.$k"] = match ($type) {
                'money' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'],
                'percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
                'bool' => ['nullable', 'boolean'],
                'pan' => ['nullable', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
                'tan' => ['nullable', 'regex:/^[A-Za-z]{4}[0-9]{5}[A-Za-z]$/'],
                'gstin' => ['nullable', 'regex:/^[0-9]{2}[A-Za-z]{5}[0-9]{4}[A-Za-z][1-9A-Za-z][Zz][0-9A-Za-z]$/'],
                default => ['nullable', 'string', 'max:200'],
            };
        }
        $v = $request->validate($rules);
        $data = DocumentCatalog::clean($document->type, array_merge($document->extracted_data ?? [], $v['data']));
        $document->update(['confirmed_data' => $data, 'status' => 'confirmed']);
        $filing = $document->filing;
        $filing->log('document_confirmed', ['type' => $document->type, 'document_id' => $document->id]);
        $src = $this->filings->autofill($filing, false);
        $this->filings->refresh($filing);

        return $this->ok(['document' => new DocumentResource($document->fresh()), 'autofilled_fields' => array_keys($src)], Bi::t('Confirmed and applied to your return.', 'कन्फ़र्म होकर रिटर्न में जोड़ दिया गया।'));
    }

    /** Mark an (optional or required) document as not applicable, e.g. "I have no Form 16". */
    public function notApplicable(Request $request, Filing $filing, string $type)
    {
        $this->own($request, $filing);
        abort_unless(in_array($type, DocumentCatalog::ids(), true), 404, 'Unknown document type.');
        $v = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $doc = $filing->documents()->create(['user_id' => $request->user()->id, 'type' => $type, 'status' => 'not_applicable', 'original_name' => null, 'warnings' => [$v['reason'] ?? 'Marked not applicable by user']]);
        $this->filings->refresh($filing);

        return $this->ok(new DocumentResource($doc), Bi::t('Marked as not applicable.', 'लागू नहीं के रूप में चिह्नित।'));
    }

    public function download(Request $request, Document $document)
    {
        $this->ownDoc($request, $document);
        $path = $document->getRawOriginal('path');
        abort_unless($path && Storage::disk(config('taxsaathi.extraction.disk'))->exists($path), 404, 'File not found.');
        $name = $document->original_name ?: basename($path);

        return response()->streamDownload(function () use ($path) {
            echo SecureFiles::read($path);
        }, $name, ['Content-Type' => $document->mime ?: 'application/octet-stream', 'Cache-Control' => 'no-store']);
    }

    public function destroy(Request $request, Document $document)
    {
        $this->ownDoc($request, $document);
        $filing = $document->filing;
        $document->delete();
        $this->filings->autofill($filing->fresh());   // totals follow the remaining files
        $this->filings->refresh($filing->fresh());

        return $this->ok(null, Bi::t('Document removed.', 'दस्तावेज़ हटाया गया।'));
    }

    /** Fill income + deductions from confirmed / extracted documents. Body: { overwrite: false } */
    public function autofill(Request $request, Filing $filing)
    {
        $this->own($request, $filing);
        $overwrite = $request->boolean('overwrite');
        $src = $this->filings->autofill($filing, $overwrite);
        $filing = $this->filings->refresh($filing);

        return $this->ok([
            'income' => $filing->income,
            'deductions' => $filing->deductions,
            'business' => $filing->isCorporate() ? $filing->business : null,
            'field_sources' => $filing->field_sources,
            'filled' => count($src),
        ], Bi::t(count($src) . ' fields filled from your documents.', 'आपके दस्तावेज़ों से ' . count($src) . ' फ़ील्ड भरे गए।'));
    }

    /** AI smart hints from AIS / 26AS (e.g. 194J fees → freelance → 44ADA). */
    private function hints(Filing $filing): array
    {
        if ($filing->isCorporate()) {
            return [];
        }
        $f = $filing->engineData();
        $ais = $f['docs']['ais']['data'] ?? null;
        $as26 = $f['docs']['form26as']['data'] ?? null;
        $a = $f['answers'];
        $h = [];
        if ($ais && ($ais['professionalFees194J'] ?? 0) > 0 && ($a['business'] ?? 'none') === 'none') {
            $h[] = ['type' => 'business', 'action' => ['answers.business' => 'presumptive'],
                'text' => Bi::t('AIS shows professional / technical fees (194J). That is freelance income — section 44ADA (50% presumptive profit) will apply. Answer "Yes – presumptive" for business in step 1.', 'AIS में प्रोफेशनल / तकनीकी फीस (194J) दिख रही है। यह फ्रीलांस आय है — धारा 44ADA (50% अनुमानित मुनाफ़ा) लगेगी। चरण 1 में बिज़नेस के लिए "हाँ – प्रिज़म्प्टिव" चुनें।')];
        }
        if ($ais && ($ais['contractReceipts194C'] ?? 0) > 0 && ($a['business'] ?? 'none') === 'none') {
            $h[] = ['type' => 'business', 'action' => ['answers.business' => 'presumptive'],
                'text' => Bi::t('AIS shows contract receipts (194C) — this is business income (44AD or books).', 'AIS में ठेका प्राप्तियाँ (194C) दिख रही हैं — यह बिज़नेस आय है (44AD या खाते)।')];
        }
        if ($ais && (($ais['equitySale'] ?? 0) > 0 || ($ais['ltcg112A'] ?? 0) > 0) && empty($a['capitalGains'])) {
            $h[] = ['type' => 'capital_gains', 'action' => ['answers.capitalGains' => true],
                'text' => Bi::t('AIS shows sale of shares / mutual funds — capital gains must be reported.', 'AIS में शेयर / म्यूचुअल फंड की बिक्री दिख रही है — कैपिटल गेन दिखाना ज़रूरी है।')];
        }
        if ($ais && ($ais['salary'] ?? 0) > 0 && empty($a['salary'])) {
            $h[] = ['type' => 'salary', 'action' => ['answers.salary' => true],
                'text' => Bi::t('AIS shows salary income — answer "Yes" to the salary question and upload Form 16.', 'AIS में सैलरी आय दिख रही है — सैलरी वाले सवाल का जवाब "हाँ" दें और फॉर्म 16 अपलोड करें।')];
        }
        if ($ais && ($ais['rentReceived'] ?? 0) > 0 && in_array($a['houseProperty'] ?? 'none', ['none', null], true)) {
            $h[] = ['type' => 'house_property', 'action' => ['answers.houseProperty' => 'one'],
                'text' => Bi::t('AIS shows rent received — report the let-out house under House Property.', 'AIS में प्राप्त किराया दिख रहा है — किराए वाला मकान हाउस प्रॉपर्टी में दिखाएँ।')];
        }
        if ($as26 && ($as26['tdsBank'] ?? 0) > 0 && !isset($f['docs']['bank'])) {
            $h[] = ['type' => 'interest', 'action' => null,
                'text' => Bi::t('26AS shows TDS on interest (194A) — remember to include all FD / savings interest.', '26AS में ब्याज पर TDS (194A) दिख रहा है — सारा FD / सेविंग्स ब्याज ज़रूर शामिल करें।')];
        }

        return $h;
    }
}
