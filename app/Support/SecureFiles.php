<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Uploaded documents are stored encrypted with APP_KEY. Older plain files keep working.
 * Tools such as pdftotext / tesseract get a short-lived decrypted temp copy that is deleted right after.
 */
class SecureFiles
{
    public const MARKER = "TSENC1\n";

    private static function disk()
    {
        return Storage::disk(config('taxsaathi.extraction.disk', 'local'));
    }

    /** Store an upload under $dir and return its path. */
    public static function store(UploadedFile $file, string $dir): string
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'bin');
        $path = trim($dir, '/') . '/' . Str::random(40) . '.' . preg_replace('/[^a-z0-9]/', '', $ext);
        $raw = file_get_contents($file->getRealPath());
        self::disk()->put($path, config('taxsaathi.security.encrypt_files', true) ? self::MARKER . Crypt::encryptString($raw) : $raw);

        return $path;
    }

    /** Plain file contents. */
    public static function read(string $path): string
    {
        $raw = self::disk()->get($path);

        return str_starts_with($raw, self::MARKER) ? Crypt::decryptString(substr($raw, strlen(self::MARKER))) : $raw;
    }

    /**
     * Run $fn with a plain copy of the file on local disk; the copy is removed afterwards.
     * @template T
     * @param callable(string):T $fn
     * @return T
     */
    public static function withPlainCopy(string $path, callable $fn)
    {
        $raw = self::disk()->get($path);
        if (!str_starts_with($raw, self::MARKER)) {
            return $fn(self::disk()->path($path));
        }
        $dir = storage_path('app/tmp');
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $tmp = $dir . '/' . Str::random(32) . '.' . (pathinfo($path, PATHINFO_EXTENSION) ?: 'bin');
        file_put_contents($tmp, Crypt::decryptString(substr($raw, strlen(self::MARKER))));
        @chmod($tmp, 0600);
        try {
            return $fn($tmp);
        } finally {
            @unlink($tmp);
        }
    }
}
