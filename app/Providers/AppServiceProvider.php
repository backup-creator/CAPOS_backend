<?php

namespace App\Providers;

use App\Models\TenantSubscription;
use App\Support\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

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
        if (config('app.env') === 'production' || config('app.force_https')) {
            URL::forceScheme('https');
        }

        RateLimiter::for('auth', function (Request $request): Limit {
            $email = Str::lower(trim((string) $request->input('email')));

            return Limit::perMinute((int) config('capos.rate_limits.auth_per_minute', 10))
                ->by(hash('sha256', $request->ip().'|'.$email));
        });

        RateLimiter::for('public-api', fn (Request $request): Limit => Limit::perMinute(
            (int) config('capos.rate_limits.public_api_per_minute', 60),
        )->by((string) $request->ip()));

        RateLimiter::for('tenant-api', function (Request $request): Limit {
            $tenantId = $request->user()?->tenant_id;
            $dailyLimit = $tenantId
                ? config('capos_plans.'.TenantSubscription::query()
                    ->where('tenant_id', $tenantId)
                    ->value('plan_code').'.limits.api_calls_per_day')
                : null;
            $maximum = (int) config('capos.rate_limits.tenant_api_max_per_minute', 300);
            $minimum = (int) config('capos.rate_limits.tenant_api_min_per_minute', 60);
            $planLimit = is_numeric($dailyLimit)
                ? max($minimum, (int) ceil((int) $dailyLimit / 20))
                : $maximum;
            $limit = min($maximum, $planLimit);
            $key = $tenantId ? 'tenant:'.$tenantId : 'ip:'.$request->ip();

            return Limit::perMinute($limit)->by($key);
        });
    }
}
