<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'mobile', 'pan', 'entity_type', 'registration_no', 'dob', 'preferred_language', 'password', 'last_login_at'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'dob' => 'date:Y-m-d',
            'password' => 'hashed',
        ];
    }

    /** individual | huf | company | firm | aop | boi | ajp | local | trust (from the 4th letter of the PAN) */
    public function kind(): string
    {
        return \App\Tax\EntityKinds::supported($this->entity_type) ? $this->entity_type : 'individual';
    }

    public function filings(): HasMany
    {
        return $this->hasMany(Filing::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function chatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }
}
