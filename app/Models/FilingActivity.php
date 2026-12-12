<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FilingActivity extends Model
{
    protected $fillable = ['filing_id', 'user_id', 'action', 'meta'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }
}
