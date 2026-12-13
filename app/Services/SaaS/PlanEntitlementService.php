<?php

namespace App\Services\SaaS;

use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\TenantApiUsageDaily;
use App\Models\TenantStoreAddon;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\TenantWorkspaceService;
use Illuminate\Support\Facades\DB;

class PlanEntitlementService
{
    public function planCode(Tenant $tenant): string
    {
        $account = app(TenantWorkspaceService::class)->rootForTenant($tenant);
        $subscription = TenantSubscription::query()->where('tenant_id', $account->id)->first();
        if ($subscription) {
            return $subscription->plan_code;
        }

        $legacy = $account->subscriptions()->with('plan')->latest('id')->first();
        if (! $legacy?->plan) {
            return 'starter_free';
        }

        return match ($legacy->plan->slug) {
            'premium' => 'cloud_premium',
            'standard' => 'cloud_standard',
            default => 'starter_free',
        };
    }

    public function plan(Tenant $tenant): array
    {
        $code = $this->planCode($tenant);

        return [
            'code' => $code,
            ...config("capos_plans.{$code}", config('capos_plans.starter_free')),
        ];
    }

    public function subscription(Tenant $tenant): ?TenantSubscription
    {
        $account = app(TenantWorkspaceService::class)->rootForTenant($tenant);

        return TenantSubscription::query()->where('tenant_id', $account->id)->first();
    }

    public function effectiveLimit(Tenant $tenant, string $limitKey): ?int
    {
        $plan = $this->plan($tenant);
        $limit = $plan['limits'][$limitKey] ?? null;
        if ($limit === null || $limitKey !== 'max_stores' || $plan['code'] !== 'cloud_premium') {
            return $limit;
        }

        $account = app(TenantWorkspaceService::class)->rootForTenant($tenant);
        $additionalStores = TenantStoreAddon::query()
            ->where('tenant_id', $account->id)
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>', now())
            ->sum('quantity');

        return $limit + (int) $additionalStores;
    }

    public function usage(Tenant $tenant): array
    {
        $tenantIds = app(TenantWorkspaceService::class)->tenantIdsForAccount($tenant);
        $daily = TenantApiUsageDaily::query()
            ->whereIn('tenant_id', $tenantIds)
            ->whereDate('usage_date', today())
            ->sum('request_count');

        return [
            'stores' => Store::query()->whereIn('tenant_id', $tenantIds)->count(),
            'workspaces' => count($tenantIds),
            'users' => User::withoutGlobalScopes()->whereIn('tenant_id', $tenantIds)->count(),
            'active_skus' => Product::withoutGlobalScopes()
                ->whereIn('tenant_id', $tenantIds)
                ->where('is_active', true)
                ->count(),
            'api_calls_today' => (int) $daily,
            'storage_mb' => (int) ceil(
                Tenant::withTrashed()->whereIn('id', $tenantIds)->sum('storage_used_bytes') / (1024 * 1024),
            ),
        ];
    }

    public function featureViolation(Tenant $tenant, string $feature): ?array
    {
        $plan = $this->plan($tenant);
        if ($plan['features'][$feature] ?? false) {
            return null;
        }

        return $this->upgradeEnvelope(
            $tenant,
            'PLAN_FEATURE_LOCKED',
            $feature,
            false,
            true,
        );
    }

    public function limitViolation(Tenant $tenant, string $limitKey, int $additional = 1): ?array
    {
        $plan = $this->plan($tenant);
        $usage = $this->usage($tenant);
        $limitMap = [
            'max_stores' => $usage['stores'],
            'max_workspaces' => $usage['workspaces'],
            'max_users' => $usage['users'],
            'max_skus' => $usage['active_skus'],
            'api_calls_per_day' => $usage['api_calls_today'],
            'storage_mb' => $usage['storage_mb'],
        ];
        if (! array_key_exists($limitKey, $limitMap)) {
            return null;
        }

        $current = $limitMap[$limitKey];
        $limit = $this->effectiveLimit($tenant, $limitKey);
        if ($limit !== null && $current + $additional > $limit) {
            $violation = $this->upgradeEnvelope(
                $tenant,
                'PLAN_LIMIT_EXCEEDED',
                $limitKey,
                $current + $additional,
                $limit,
            );

            if ($limitKey === 'max_stores' && $plan['code'] === 'cloud_premium') {
                $monthlyPrice = (int) config('capos_plans.cloud_premium.store_addon_monthly_price_centavos', 0);
                $violation['error']['message'] = 'Cloud Premium includes '.$plan['limits']['max_stores']
                    .' locations. Additional locations cost PHP '.number_format($monthlyPrice / 100, 2).' per month.';
                $violation['error']['upgrade_url'] = '/billing';
            }

            return $violation;
        }

        return null;
    }

    public function incrementApiUsage(Tenant $tenant): int
    {
        $usageDate = today()->toDateString();
        $now = now();

        DB::table('tenant_api_usage_daily')->insertOrIgnore([
            'tenant_id' => $tenant->id,
            'usage_date' => $usageDate,
            'request_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('tenant_api_usage_daily')
            ->where('tenant_id', $tenant->id)
            ->where('usage_date', $usageDate)
            ->increment('request_count', 1, ['updated_at' => $now]);

        return (int) TenantApiUsageDaily::query()
            ->where('tenant_id', $tenant->id)
            ->whereDate('usage_date', $usageDate)
            ->value('request_count');
    }

    public function upgradeEnvelope(
        Tenant $tenant,
        string $code,
        string $limitKey,
        int|bool $current,
        int|bool $limit,
    ): array {
        $currentPlan = $this->planCode($tenant);
        $recommendedPlan = $this->recommendedPlan($currentPlan, $limitKey);

        return [
            'error' => [
                'code' => $code,
                'message' => "Your {$this->plan($tenant)['name']} plan limits this resource.",
                'upgrade_required' => true,
                'limit_key' => $limitKey,
                'current_usage' => $current,
                'limit_value' => $limit,
                'current_plan' => $currentPlan,
                'recommended_plan' => $recommendedPlan,
                'upgrade_url' => '/api/v1/billing/checkout',
            ],
        ];
    }

    private function recommendedPlan(string $currentPlan, string $limitKey): string
    {
        if ($currentPlan !== 'starter_free'
            || in_array($limitKey, ['max_stores', 'max_workspaces', 'multi_branch', 'scheduled_exports'], true)) {
            return 'cloud_premium';
        }

        return 'cloud_standard';
    }
}
