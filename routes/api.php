<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ChatController;
use App\Http\Controllers\Api\V1\CorporateController;
use App\Http\Controllers\Api\V1\DeductionController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\FilingController;
use App\Http\Controllers\Api\V1\IncomeController;
use App\Http\Controllers\Api\V1\MetaController;
use App\Http\Controllers\Api\V1\PersonalController;
use App\Http\Controllers\Api\V1\SummaryController;
use App\Http\Controllers\Api\V1\TaxController;
use App\Http\Controllers\Api\V1\ValidationController;
use Illuminate\Support\Facades\Route;

/*
| TaxSaathi AI — API v1 (prefix: /api/v1)
| Auth: Laravel Sanctum bearer token  →  Authorization: Bearer <token>
| Language: ?lang=hi or header X-Lang: hi (all texts are returned as {en, hi} anyway)
*/

Route::prefix('v1')->group(function () {
    // ---------- Public ----------
    Route::get('meta', [MetaController::class, 'index']);
    Route::get('tax-years', [MetaController::class, 'taxYears']);
    Route::post('quick-estimate', [MetaController::class, 'quickEstimate']);

    Route::middleware('throttle:auth')->prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register']);
        Route::post('login', [AuthController::class, 'login']);
        Route::post('verify-email', [AuthController::class, 'verifyEmail']);
        Route::post('reset-password', [AuthController::class, 'resetPassword']);
    });
    // emails a code: stricter limits (per IP and per email address)
    Route::middleware(['throttle:auth', 'throttle:otp'])->prefix('auth')->group(function () {
        Route::post('resend-code', [AuthController::class, 'resendCode']);
        Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
    });

    // ---------- Authenticated ----------
    Route::middleware('auth:sanctum')->group(function () {
        // Step 0 — account & dashboard
        Route::prefix('auth')->group(function () {
            Route::get('me', [AuthController::class, 'me']);
            Route::put('me', [AuthController::class, 'update']);
            Route::put('password', [AuthController::class, 'password']);
            Route::post('logout', [AuthController::class, 'logout']);
            Route::post('logout-all', [AuthController::class, 'logoutAll']);
            Route::get('logins', [AuthController::class, 'logins']);
        });
        Route::get('dashboard', [FilingController::class, 'home']);

        Route::get('filings', [FilingController::class, 'index']);
        Route::post('filings', [FilingController::class, 'store']);

        Route::prefix('filings/{filing}')->group(function () {
            Route::get('/', [FilingController::class, 'show']);
            Route::delete('/', [FilingController::class, 'destroy']);
            Route::get('dashboard', [FilingController::class, 'dashboard']);
            Route::get('activity', [FilingController::class, 'activity']);
            Route::post('steps/{step}/complete', [FilingController::class, 'completeStep'])->whereNumber('step');

            // Company (ITR-6) / firm & LLP (ITR-5) returns — all sections
            Route::get('business', [CorporateController::class, 'show']);
            Route::get('business/tax', [CorporateController::class, 'tax']);
            Route::put('business/{section}', [CorporateController::class, 'update'])->whereAlpha('section');

            // Step 1 — personal details & ITR form
            Route::get('personal', [PersonalController::class, 'show']);
            Route::put('personal', [PersonalController::class, 'update']);
            Route::put('answers', [PersonalController::class, 'answers']);
            Route::get('itr-form', [PersonalController::class, 'itrForm']);

            // Step 2 — documents
            Route::get('documents', [DocumentController::class, 'index']);
            Route::post('documents', [DocumentController::class, 'store'])->middleware('throttle:upload');
            Route::post('documents/manual', [DocumentController::class, 'manual']);
            Route::post('documents/{type}/not-applicable', [DocumentController::class, 'notApplicable']);
            Route::post('autofill', [DocumentController::class, 'autofill']);

            // Step 3 — income
            Route::get('income', [IncomeController::class, 'show']);
            Route::put('income', [IncomeController::class, 'update']);
            Route::post('income/custom', [IncomeController::class, 'addCustom']);
            Route::delete('income/custom/{index}', [IncomeController::class, 'removeCustom'])->whereNumber('index');

            // Step 4 — deductions
            Route::get('deductions', [DeductionController::class, 'show']);
            Route::put('deductions', [DeductionController::class, 'update']);

            // Step 5 — tax calculation
            Route::get('tax', [TaxController::class, 'show']);
            Route::put('regime', [TaxController::class, 'setRegime']);
            Route::post('tax/what-if', [TaxController::class, 'whatIf']);

            // Step 6 — validation
            Route::get('validation', [ValidationController::class, 'show']);
            Route::get('validation/{checkId}/explain', [ValidationController::class, 'explain']);

            // Step 7 — summary & export
            Route::get('summary', [SummaryController::class, 'show']);
            Route::get('export/json', [SummaryController::class, 'exportJson']);
            Route::get('export/pdf', [SummaryController::class, 'exportPdf']);
            Route::post('efile', [SummaryController::class, 'efile']);

            // AI CA chat on every step
            Route::get('chat', [ChatController::class, 'index']);
            Route::post('chat', [ChatController::class, 'store'])->middleware('throttle:chat');
            Route::delete('chat', [ChatController::class, 'destroy']);
        });

        Route::prefix('documents/{document}')->group(function () {
            Route::get('/', [DocumentController::class, 'show']);
            Route::post('extract', [DocumentController::class, 'extract']);
            Route::put('confirm', [DocumentController::class, 'confirm']);
            Route::get('download', [DocumentController::class, 'download']);
            Route::delete('/', [DocumentController::class, 'destroy']);
        });

        Route::post('chat', [ChatController::class, 'general'])->middleware('throttle:chat');
        Route::get('chat/suggestions', [ChatController::class, 'suggestions']);
    });
});
