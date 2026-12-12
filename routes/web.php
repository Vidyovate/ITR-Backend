<?php

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json([
    'app' => config('app.name'),
    'api' => url('/api/v1'),
    'health' => url('/up'),
    'docs' => 'See README.md and postman/ for the full API.',
]));
