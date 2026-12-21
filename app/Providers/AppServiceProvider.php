<?php

namespace App\Providers;

use App\Services\Ai\AiCaService;
use App\Services\Ai\LlmClient;
use App\Tax\ItrFormSelector;
use App\Tax\ReturnValidator;
use App\Tax\TaxCalculator;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TaxCalculator::class, fn () => new TaxCalculator(config('tax_rules.years')));
        $this->app->singleton(ItrFormSelector::class, fn ($app) => new ItrFormSelector($app->make(TaxCalculator::class)));
        $this->app->singleton(ReturnValidator::class, fn ($app) => new ReturnValidator($app->make(TaxCalculator::class), $app->make(ItrFormSelector::class)));
        $this->app->singleton(LlmClient::class, fn () => new LlmClient(config('taxsaathi.ai')));
        $this->app->singleton(AiCaService::class);
    }

    public function boot(): void
    {
        // correct client IP / HTTPS detection behind Nginx, a load balancer or Cloudflare
        $proxies = (string) config('taxsaathi.security.trusted_proxies', '127.0.0.1');
        TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));

        RateLimiter::for('auth', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
        RateLimiter::for('chat', fn (Request $r) => Limit::perMinute(30)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('otp', fn (Request $r) => [
            Limit::perMinute(3)->by('otp-ip:' . $r->ip()),
            Limit::perHour(10)->by('otp-mail:' . strtolower((string) $r->input('email'))),
        ]);
        RateLimiter::for('upload', fn (Request $r) => Limit::perMinute(30)->by($r->user()?->id ?: $r->ip()));
    }
}
