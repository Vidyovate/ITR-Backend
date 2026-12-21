<?php

use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(SecurityHeaders::class);
        $middleware->api(prepend: [ForceJsonResponse::class, SetLocale::class]);
        $middleware->alias(['locale' => SetLocale::class]);
        $middleware->throttleApi('120,1');
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $isApi = fn (Request $r) => $r->is('api/*') || $r->expectsJson();

        $exceptions->render(function (ValidationException $e, Request $r) use ($isApi) {
            if ($isApi($r)) {
                return response()->json([
                    'success' => false,
                    'message' => ['en' => 'Please correct the highlighted fields.', 'hi' => 'कृपया हाइलाइट किए गए फ़ील्ड ठीक करें।'],
                    'errors' => $e->errors(),
                ], 422);
            }
        });
        $exceptions->render(function (AuthenticationException $e, Request $r) use ($isApi) {
            if ($isApi($r)) {
                return response()->json(['success' => false, 'message' => ['en' => 'Please log in again.', 'hi' => 'कृपया दोबारा लॉग-इन करें।']], 401);
            }
        });
        $exceptions->render(function (NotFoundHttpException $e, Request $r) use ($isApi) {
            if ($isApi($r)) {
                $model = $e->getPrevious() instanceof ModelNotFoundException ? class_basename($e->getPrevious()->getModel()) : null;

                return response()->json(['success' => false, 'message' => ['en' => ($model ? "$model not found." : ($e->getMessage() ?: 'Not found.')), 'hi' => 'नहीं मिला।']], 404);
            }
        });
        $exceptions->render(function (ThrottleRequestsException $e, Request $r) use ($isApi) {
            if ($isApi($r)) {
                $sec = (int) ($e->getHeaders()['Retry-After'] ?? 60);

                return response()->json(['success' => false, 'code' => 'too_many_requests', 'retry_after' => $sec, 'message' => [
                    'en' => "Too many requests. Please wait $sec seconds and try again.",
                    'hi' => "बहुत ज़्यादा अनुरोध। कृपया $sec सेकंड रुककर फिर कोशिश करें।",
                ]], 429, $e->getHeaders());
            }
        });
        $exceptions->render(function (HttpExceptionInterface $e, Request $r) use ($isApi) {
            if ($isApi($r)) {
                $msg = $e->getMessage() ?: 'Request failed.';

                return response()->json(['success' => false, 'message' => ['en' => $msg, 'hi' => $msg]], $e->getStatusCode(), $e->getHeaders());
            }
        });
    })->create();
