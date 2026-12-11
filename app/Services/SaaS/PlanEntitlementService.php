<?php

namespace App\Services\SaaS;

use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\TenantApiUsageDaily;
use App\Models\TenantSubscription;
use Illuminate\Support\Facades\DB;

class PlanEntitlementService
{
    public function planCode(Tenant $tenant): string
    {
        $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->first();
        if ($subscription) {
            return $subscription->plan_code;
        }

        $legacy = $tenant->subscriptions()->with('plan')->latest('id')->first();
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
        return TenantSubscription::query()->where('tenant_id', $tenant->id)->first();
    }

    public function usage(Tenant $tenant): array
    {
        $daily = TenantApiUsageDaily::query()
            ->where('tenant_id', $tenant->id)
            ->whereDate('usage_date', today())
            ->value('request_count') ?? 0;

        return [
            'stores' => Store::query()->where('tenant_id', $tenant->id)->count(),
            'users' => $tenant->users()->count(),
            'active_skus' => Product::query()
                ->where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->count(),
            'api_calls_today' => (int) $daily,
            'storage_mb' => (int) ceil($tenant->storage_used_bytes / (1024 * 1024)),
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
            'max_users' => $usage['users'],
            'max_skus' => $usage['active_skus'],
            'api_calls_per_day' => $usage['api_calls_today'],
            'storage_mb' => $usage['storage_mb'],
        ];
        if (! array_key_exists($limitKey, $limitMap)) {
            return null;
        }

        $current = $limitMap[$limitKey];
        $limit = $plan['limits'][$limitKey] ?? null;
        if ($limit !== null && $current + $additional > $limit) {
            return $this->upgradeEnvelope(
                $tenant,
                'PLAN_LIMIT_EXCEEDED',
                $limitKey,
                $current + $additional,
                $limit,
            );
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
            || in_array($limitKey, ['max_stores', 'multi_branch', 'scheduled_exports'], true)) {
            return 'cloud_premium';
        }

        return 'cloud_standard';
    }
}
