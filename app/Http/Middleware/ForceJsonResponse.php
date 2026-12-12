<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Postman / curl may not send "Accept: application/json" — force JSON for every API call. */
class ForceJsonResponse
{
    public function handle(Request $request, Closure $next)
    {
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
