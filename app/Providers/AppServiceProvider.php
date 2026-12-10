<?php

namespace App\Providers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;
use App\Support\TenantContext;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (config('app.force_https')) {
            URL::forceScheme('https');
        }

        RateLimiter::for('login', fn (Request $request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(10)
            ->by($request->ip()));
        RateLimiter::for('register', fn (Request $request) => \Illuminate\Cache\RateLimiting\Limit::perHour(5)
            ->by($request->ip()));
    }
}
