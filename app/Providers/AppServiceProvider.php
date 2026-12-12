<?php

namespace App\Providers;

use App\Services\Ai\AiCaService;
use App\Services\Ai\LlmClient;
use App\Tax\ItrFormSelector;
use App\Tax\ReturnValidator;
use App\Tax\TaxCalculator;
use Illuminate\Cache\RateLimiting\Limit;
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
        RateLimiter::for('auth', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
        RateLimiter::for('chat', fn (Request $r) => Limit::perMinute(30)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('upload', fn (Request $r) => Limit::perMinute(30)->by($r->user()?->id ?: $r->ip()));
    }
}
