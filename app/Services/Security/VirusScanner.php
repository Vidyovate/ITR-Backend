<?php

namespace App\Services\Security;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Optional ClamAV scan of uploads (VIRUS_SCAN=clamdscan | clamscan). Off by default.
 * When switched on and the scanner cannot run, the upload is refused (fail closed).
 */
class VirusScanner
{
    /** @return array{ok:bool, reason:?string} reason: infected | unavailable */
    public static function scan(string $file): array
    {
        $mode = (string) config('taxsaathi.security.virus_scan', 'off');
        if (!in_array($mode, ['clamdscan', 'clamscan'], true)) {
            return ['ok' => true, 'reason' => null];
        }
        $bin = config('taxsaathi.security.virus_scan_binary') ?: $mode;
        $args = $mode === 'clamdscan' ? [$bin, '--no-summary', '--fdpass', $file] : [$bin, '--no-summary', $file];
        try {
            $p = new Process($args);
            $p->setTimeout(120);
            $p->run();
        } catch (\Throwable $e) {
            Log::error('Virus scan could not run', ['error' => $e->getMessage()]);

            return ['ok' => false, 'reason' => 'unavailable'];
        }

        // ClamAV: 0 = clean, 1 = virus found, 2 = error
        return match ($p->getExitCode()) {
            0 => ['ok' => true, 'reason' => null],
            1 => ['ok' => false, 'reason' => 'infected'],
            default => (function () use ($p) {
                Log::error('Virus scan error', ['output' => $p->getErrorOutput() ?: $p->getOutput()]);

                return ['ok' => false, 'reason' => 'unavailable'];
            })(),
        };
    }
}
