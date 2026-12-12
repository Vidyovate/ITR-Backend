<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

/**
 * Language for messages: ?lang=hi  →  X-Lang header  →  Accept-Language  →  user preference → en.
 * API texts are always returned in both languages ({en, hi}); the locale only decides
 * single-language fields such as "text" in chat replies and Laravel validation messages.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next)
    {
        $lang = $request->query('lang') ?? $request->header('X-Lang');
        if (!$lang && $request->header('Accept-Language')) {
            $lang = str_starts_with(strtolower($request->header('Accept-Language')), 'hi') ? 'hi' : null;
        }
        if (!$lang && $request->user()) {
            $lang = $request->user()->preferred_language;
        }
        App::setLocale(in_array($lang, ['en', 'hi'], true) ? $lang : 'en');

        return $next($request);
    }
}
