<?php

namespace App\Jobs;

use App\Models\Document;
use App\Services\Extraction\ExtractionService;
use App\Services\FilingService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ExtractDocumentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(public Document $document, public ?string $password = null)
    {
    }

    public function handle(ExtractionService $extraction, FilingService $filings): void
    {
        $doc = $extraction->process($this->document, $this->password);
        $filings->refresh($doc->filing);
    }
}
