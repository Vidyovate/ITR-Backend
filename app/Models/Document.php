<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Document extends Model
{
    protected $fillable = [
        'filing_id', 'user_id', 'type', 'original_name', 'path', 'mime', 'size', 'sha256', 'status',
        'extraction_engine', 'confidence', 'extracted_data', 'confirmed_data', 'warnings', 'raw_text', 'error', 'password_protected',
    ];

    protected $hidden = ['raw_text', 'path'];

    protected function casts(): array
    {
        return [
            'extracted_data' => 'encrypted:array',   // encrypted at rest (APP_KEY)
            'confirmed_data' => 'encrypted:array',
            'raw_text' => 'encrypted',
            'warnings' => 'array',
            'password_protected' => 'boolean',
            'confidence' => 'float',
            'size' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (Document $d) {
            if ($d->path) {
                Storage::disk(config('taxsaathi.extraction.disk'))->delete($d->path);
            }
        });
    }

    public function filing(): BelongsTo
    {
        return $this->belongsTo(Filing::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function data(): array
    {
        return $this->confirmed_data ?? $this->extracted_data ?? [];
    }

    /** Error message in both languages (a rejected document stores {"en","hi"} as JSON; older errors are plain text). */
    public function errorBi(): ?array
    {
        if ($this->error === null || $this->error === '') {
            return null;
        }
        $j = json_decode((string) $this->error, true);

        return is_array($j) && isset($j['en']) ? ['en' => (string) $j['en'], 'hi' => (string) ($j['hi'] ?? $j['en'])] : ['en' => (string) $this->error, 'hi' => (string) $this->error];
    }

    public function errorText(string $lang = 'en'): ?string
    {
        return $this->errorBi()[$lang] ?? null;
    }
}
