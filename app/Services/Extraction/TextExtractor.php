<?php

namespace App\Services\Extraction;

use RuntimeException;
use Smalot\PdfParser\Parser as PdfParser;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Turns an uploaded file into plain text (and structured data for JSON/CSV), using
 * only free tools: smalot/pdfparser (PHP), qpdf (decrypt), pdftoppm + tesseract (OCR).
 */
class TextExtractor
{
    public function __construct(private array $cfg)
    {
    }

    /**
     * @param string[] $passwords candidate PDF passwords (26AS / AIS are protected)
     * @return array{text:string, json:?array, engine:string, password_protected:bool, warnings:array}
     */
    public function extract(string $path, string $ext, array $passwords = []): array
    {
        $ext = strtolower($ext);
        $warnings = [];

        if ($ext === 'json') {
            $json = json_decode((string) file_get_contents($path), true);
            if (!is_array($json)) {
                throw new RuntimeException('The JSON file could not be read.');
            }

            return ['text' => $this->flatten($json), 'json' => $json, 'engine' => 'json', 'password_protected' => false, 'warnings' => []];
        }
        if (in_array($ext, ['csv', 'txt'], true)) {
            return ['text' => (string) file_get_contents($path), 'json' => null, 'engine' => $ext, 'password_protected' => false, 'warnings' => []];
        }
        if ($ext === 'xlsx') {
            return ['text' => $this->xlsxText($path), 'json' => null, 'engine' => 'xlsx', 'password_protected' => false, 'warnings' => []];
        }
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return ['text' => $this->ocrImage($path), 'json' => null, 'engine' => 'tesseract', 'password_protected' => false, 'warnings' => []];
        }
        if ($ext !== 'pdf') {
            throw new RuntimeException("Unsupported file type: .$ext");
        }

        // ---- PDF ----
        $protected = false;
        $file = $path;
        $text = '';
        try {
            $text = $this->pdfText($file);
        } catch (\Throwable $e) {
            $protected = str_contains(strtolower($e->getMessage()), 'secured') || str_contains(strtolower($e->getMessage()), 'encrypt');
            if (!$protected) {
                $warnings[] = 'PDF parser: ' . $e->getMessage();
            }
        }
        if ($protected || ($text === '' && $this->isEncrypted($path))) {
            $protected = true;
            $file = $this->decrypt($path, $passwords);
            if ($file === null) {
                throw new RuntimeException('This PDF is password-protected. Send the password (26AS: DOB as DDMMYYYY, AIS: PAN in lowercase + DOB) or install qpdf on the server.');
            }
            $text = $this->pdfText($file);
        }
        $engine = 'pdfparser';
        if (mb_strlen(trim($text)) < 40) {
            // scanned PDF → OCR every page
            $ocr = $this->ocrPdf($file);
            if ($ocr !== '') {
                $text = $ocr;
                $engine = 'tesseract';
            } else {
                $warnings[] = 'No text layer found and OCR tools (pdftoppm + tesseract) are not installed.';
            }
        }
        if ($file !== $path) {
            @unlink($file);
        }

        return ['text' => $text, 'json' => null, 'engine' => $engine, 'password_protected' => $protected, 'warnings' => $warnings];
    }

    private function pdfText(string $file): string
    {
        $parser = new PdfParser();

        return trim($parser->parseFile($file)->getText());
    }

    private function isEncrypted(string $file): bool
    {
        $head = (string) file_get_contents($file, false, null, 0, 1024 * 1024);

        return str_contains($head, '/Encrypt');
    }

    private function bin(string $key): ?string
    {
        $bin = (string) ($this->cfg[$key] ?? '');
        if ($bin === '') {
            return null;
        }
        if (is_file($bin) && is_executable($bin)) {
            return $bin;
        }

        return (new ExecutableFinder())->find($bin);
    }

    /** Try each password with qpdf; returns path of a decrypted copy. */
    private function decrypt(string $path, array $passwords): ?string
    {
        $qpdf = $this->bin('qpdf');
        if (!$qpdf) {
            return null;
        }
        foreach (array_unique(array_filter($passwords)) as $pw) {
            $out = tempnam(sys_get_temp_dir(), 'dec') . '.pdf';
            $p = new Process([$qpdf, '--password=' . $pw, '--decrypt', $path, $out]);
            $p->setTimeout(60);
            $p->run();
            if (in_array($p->getExitCode(), [0, 3], true) && is_file($out) && filesize($out) > 0) {
                return $out;
            }
            @unlink($out);
        }

        return null;
    }

    private function ocrImage(string $path): string
    {
        $tess = $this->bin('tesseract');
        if (!$tess) {
            throw new RuntimeException('Image OCR needs tesseract on the server (apt install tesseract-ocr tesseract-ocr-hin). You can also upload the PDF instead.');
        }
        $p = new Process([$tess, $path, 'stdout', '-l', 'eng+hin', '--psm', '6']);
        $p->setTimeout(120);
        $p->run();
        if (!$p->isSuccessful()) {
            // Hindi traineddata may be missing — retry English only
            $p = new Process([$tess, $path, 'stdout', '--psm', '6']);
            $p->setTimeout(120);
            $p->run();
        }

        return trim($p->getOutput());
    }

    private function ocrPdf(string $file): string
    {
        $pdftoppm = $this->bin('pdftoppm');
        if (!$pdftoppm || !$this->bin('tesseract')) {
            return '';
        }
        $dir = sys_get_temp_dir() . '/ocr_' . bin2hex(random_bytes(4));
        @mkdir($dir);
        $p = new Process([$pdftoppm, '-r', '200', '-png', '-l', '10', $file, $dir . '/p']);
        $p->setTimeout(180);
        $p->run();
        $text = '';
        foreach (glob($dir . '/p*.png') ?: [] as $img) {
            try {
                $text .= $this->ocrImage($img) . "\n";
            } finally {
                @unlink($img);
            }
        }
        @rmdir($dir);

        return trim($text);
    }

    /** Minimal .xlsx reader (shared strings + inline values) — enough for P&L / GST summaries. */
    private function xlsxText(string $path): string
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('The Excel file could not be opened.');
        }
        $shared = [];
        if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            $sx = simplexml_load_string($xml);
            foreach ($sx->si ?? [] as $si) {
                $shared[] = trim((string) $si->t . implode('', array_map(fn ($r) => (string) $r->t, iterator_to_array($si->r ?? [], false))));
            }
        }
        $lines = [];
        for ($i = 1; $i <= 10; $i++) {
            $xml = $zip->getFromName("xl/worksheets/sheet$i.xml");
            if ($xml === false) {
                break;
            }
            $sx = simplexml_load_string($xml);
            foreach ($sx->sheetData->row ?? [] as $row) {
                $cells = [];
                foreach ($row->c as $c) {
                    $v = (string) $c->v;
                    $cells[] = ((string) $c['t']) === 's' ? ($shared[(int) $v] ?? '') : ($v !== '' ? $v : (string) ($c->is->t ?? ''));
                }
                $line = trim(implode(' | ', array_filter($cells, fn ($x) => $x !== '')));
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
        }
        $zip->close();

        return implode("\n", $lines);
    }

    private function flatten(array $a, string $prefix = ''): string
    {
        $out = [];
        foreach ($a as $k => $v) {
            $key = $prefix === '' ? (string) $k : "$prefix.$k";
            if (is_array($v)) {
                $out[] = $this->flatten($v, $key);
            } else {
                $out[] = "$key: " . (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
            }
        }

        return implode("\n", array_filter($out));
    }
}
