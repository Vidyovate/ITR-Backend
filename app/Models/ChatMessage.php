<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChatMessage extends Model
{
    protected $fillable = ['user_id', 'filing_id', 'role', 'content', 'content_bilingual', 'lang', 'step', 'driver', 'meta'];

    protected function casts(): array
    {
        return ['content_bilingual' => 'array', 'meta' => 'array'];
    }

    public function filing(): BelongsTo
    {
        return $this->belongsTo(Filing::class);
    }
}
