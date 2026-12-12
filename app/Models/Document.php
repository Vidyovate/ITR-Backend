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
            'extracted_data' => 'array',
            'confirmed_data' => 'array',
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
}
