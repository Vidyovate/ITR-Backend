<?php

namespace App\Services\Extraction;

use App\Models\Document;
use App\Services\Ai\LlmClient;
use App\Tax\Documents\DocumentCatalog;
use Illuminate\Support\Facades\Log;
use App\Support\SecureFiles;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Document → structured data.
 *   1. text / JSON from the file (TextExtractor, free tools)
 *   2. rule-based field parser (RuleParser, offline)
 *   3. optional LLM structuring when rules find too little (EXTRACTION_USE_LLM=true)
 * The result is stored as "extracted"; the user reviews and confirms it.
 */
class ExtractionService
{
    public function __construct(private LlmClient $llm)
    {
    }

    public function process(Document $doc, ?string $password = null): Document
    {
        $cfg = config('taxsaathi.extraction');
        $doc->update(['status' => 'processing', 'error' => null]);

        try {
            $disk = Storage::disk($cfg['disk']);
            $ext = strtolower(pathinfo($doc->original_name ?: $doc->path, PATHINFO_EXTENSION));

            // files are stored encrypted: the tools read a temporary plain copy that is deleted straight after
            $text = SecureFiles::withPlainCopy($doc->path, fn (string $path) => (new TextExtractor($cfg))->extract($path, $ext, $this->passwords($doc, $password)));
            $parsed = (new RuleParser())->parse($doc->type, $text['text'], $text['json']);
            $engine = $text['engine'] . '+rules';
            $warnings = $text['warnings'];
            $data = $parsed['data'];
            $confidence = $parsed['confidence'];

            if ($cfg['use_llm'] && $this->llm->enabled() && $confidence < 0.6 && trim($text['text']) !== '') {
                try {
                    $llmData = $this->llmStructure($doc->type, $text['text']);
                    $data = array_merge($llmData, array_filter($data, fn ($v) => $v !== 0.0 && $v !== '' && $v !== null));
                    $engine .= '+' . $this->llm->name();
                    $confidence = max($confidence, 0.75);
                } catch (Throwable $e) {
                    $warnings[] = 'AI structuring skipped: ' . $e->getMessage();
                }
            }
            if ($doc->type === 'bizbank') {
                $warnings[] = 'All credits were treated as professional fees. If you are a trader / shop (44AD), move them to "Sales" before confirming.';
            }
            if ($doc->type === 'form16' && !empty($data['hraReceived'])) {
                $warnings[] = 'Form 16 shows the HRA exemption; please enter the full HRA received from your salary slip if it is higher.';
            }
            if (!array_filter($data, fn ($v) => $v !== 0.0 && $v !== '' && $v !== null && $v !== false)) {
                $warnings[] = 'No values could be read automatically. Please type them in, or set EXTRACTION_USE_LLM=true with a free AI model.';
            }

            // is it the taxpayer's own document, and for the year being filed?
            $filing = $doc->filing;
            $p = (array) ($filing->personal ?? []);
            $own = DocumentOwnershipCheck::check(
                $doc->type,
                $text['text'],
                (string) (($filing->user?->pan ?? '') ?: ($p['pan'] ?? '')),      // the account PAN cannot be edited once documents exist
                (string) (($p['name'] ?? '') ?: ($filing->user?->name ?? '')),
                (int) $filing->tax_year,
                $data
            );
            if (!$own['ok']) {
                // another person's / another year's document: keep nothing from it
                $disk->delete($doc->path);
                $doc->update([
                    'status' => 'failed',
                    'error' => json_encode($own['error'], JSON_UNESCAPED_UNICODE),
                    'path' => null,
                    'extracted_data' => null,
                    'raw_text' => null,
                    'warnings' => [],
                    'extraction_engine' => $engine,
                ]);
                $filing->log('document_rejected', ['type' => $doc->type, 'document_id' => $doc->id, 'reason' => $own['error']['en']]);

                return $doc->fresh();
            }
            $warnings = array_merge($warnings, $own['warnings']);

            $doc->update([
                'status' => 'extracted',
                'extracted_data' => $data,
                'extraction_engine' => $engine,
                'confidence' => $confidence,
                'warnings' => $warnings,
                'raw_text' => mb_substr($text['text'], 0, 200000),
                'password_protected' => $text['password_protected'],
            ]);

            // single-file types (26AS, AIS, TIS, books): the new file replaces the old one only once it has been read successfully
            if (!DocumentCatalog::multiple($doc->type)) {
                $filing->documents()->where('type', $doc->type)->where('id', '!=', $doc->id)->get()->each->delete();
            }
        } catch (Throwable $e) {
            Log::warning('Document extraction failed', ['document' => $doc->id, 'error' => $e->getMessage()]);
            $doc->update(['status' => 'failed', 'error' => $e->getMessage()]);
        }

        return $doc->fresh();
    }

    /** 26AS: DOB DDMMYYYY · AIS/TIS: pan lowercase + DOB DDMMYYYY. */
    private function passwords(Document $doc, ?string $given): array
    {
        $p = $doc->filing->personal ?? [];
        $dob = !empty($p['dob']) && strtotime((string) $p['dob']) ? date('dmY', strtotime((string) $p['dob'])) : '';
        $pan = strtolower((string) ($p['pan'] ?? ''));

        return array_values(array_filter([$given, $dob, $pan . $dob, strtoupper($pan) . $dob, $pan]));
    }

    private function llmStructure(string $type, string $text): array
    {
        $def = DocumentCatalog::get($type);
        $fields = [];
        foreach ($def['fields'] as $k => [$t, $en]) {
            $fields[] = "- $k ($t): $en";
        }
        $prompt = "Extract these fields from an Indian tax document of type \"{$def['name']['en']}\" for FY 2025-26.\n"
            . "Return ONLY a JSON object with exactly these keys; use numbers (no commas, rupees) for money; use null when not present.\n"
            . implode("\n", $fields)
            . "\n\nDOCUMENT TEXT:\n" . mb_substr($text, 0, 12000);
        $data = $this->llm->json([
            ['role' => 'system', 'content' => 'You are a meticulous Indian chartered accountant\'s data-entry assistant. You never invent numbers.'],
            ['role' => 'user', 'content' => $prompt],
        ], 800);

        return DocumentCatalog::clean($type, array_filter($data, fn ($v) => $v !== null));
    }
}
