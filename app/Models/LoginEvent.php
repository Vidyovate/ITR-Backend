<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class LoginEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'login', 'event', 'ip', 'user_agent'];

    /** Record an auth event; never breaks the request if logging fails. */
    public static function record(Request $request, string $event, ?User $user = null, ?string $login = null): void
    {
        try {
            static::create([
                'user_id' => $user?->id,
                'login' => $login !== null ? mb_substr($login, 0, 190) : $user?->email,
                'event' => $event,
                'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ]);
        } catch (\Throwable) {
            // audit must not block login
        }
    }
}
