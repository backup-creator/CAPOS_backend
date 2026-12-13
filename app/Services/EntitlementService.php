<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\Sale;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Support\StoreArchetypes;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EntitlementService
{
    public function availableModules(Tenant $tenant): array
    {
        return StoreArchetypes::availableModulesForPlan($this->planFor($tenant));
    }

    public function assertModulesAvailable(Tenant $tenant, array $modules): void
    {
        $unavailable = array_diff($modules, $this->availableModules($tenant));
        if ($unavailable !== []) {
            throw ValidationException::withMessages([
                'enabled_modules' => ['One or more selected modules require a higher plan. Upgrade your plan to enable them.'],
            ]);
        }
    }

    public function subscriptionFor(Tenant $tenant): ?Subscription
    {
        return app(TenantWorkspaceService::class)
            ->rootForTenant($tenant)
            ->subscriptions()
            ->with('plan')
            ->latest('id')
            ->first();
    }

    public function planFor(Tenant $tenant): Plan
    {
        $tenantSubscription = $this->tenantSubscriptionFor($tenant);
        if ($tenantSubscription) {
            $planSlug = match ($tenantSubscription->plan_code) {
                'starter_free' => 'free',
                'cloud_standard' => 'standard',
                'cloud_premium' => 'premium',
                default => null,
            };
            $plan = $planSlug === null ? null : Plan::query()->where('slug', $planSlug)->first();

            if ($plan) {
                return $plan;
            }

            throw ValidationException::withMessages([
                'subscription' => ['This workspace has no subscription plan assigned.'],
            ]);
        }

        $subscription = $this->subscriptionFor($tenant);

        if (! $subscription?->plan) {
            throw ValidationException::withMessages(['subscription' => ['This workspace has no subscription plan assigned.']]);
        }

        return $subscription->plan;
    }

    public function assertUsable(Tenant $tenant): void
    {
        $tenantSubscription = $this->tenantSubscriptionFor($tenant);
        if ($tenantSubscription) {
            $isActive = $tenantSubscription->status === 'active'
                && (! $tenantSubscription->cancel_at_period_end
                    || ! $tenantSubscription->current_period_end
                    || $tenantSubscription->current_period_end->isFuture());
            $trialIsCurrent = $tenantSubscription->status === 'trialing'
                && $tenantSubscription->trial_ends_at
                && $tenantSubscription->trial_ends_at->isFuture();
            $graceIsCurrent = $tenantSubscription->status === 'past_due'
                && $tenantSubscription->grace_period_ends_at
                && $tenantSubscription->grace_period_ends_at->isFuture();
        } else {
            $subscription = $this->subscriptionFor($tenant);
            $isActive = $subscription?->status === 'active'
                && (! $subscription->cancel_at_period_end
                    || ! $subscription->current_period_end
                    || $subscription->current_period_end->isFuture());
            $trialIsCurrent = $subscription?->status === 'trialing'
                && $subscription->trial_ends_at
                && $subscription->trial_ends_at->isFuture();
            $graceIsCurrent = $subscription?->status === 'past_due'
                && $subscription->grace_ends_at
                && $subscription->grace_ends_at->isFuture();
        }

        if (! $isActive && ! $trialIsCurrent && ! $graceIsCurrent) {
            throw ValidationException::withMessages([
                'subscription' => ['Workspace access is paused. Review the plan and billing status to continue.'],
            ]);
        }
    }

    public function assertUserCapacity(Tenant $tenant, int $additionalUsers = 1): void
    {
        $plan = $this->planFor($tenant);
        $tenantIds = app(TenantWorkspaceService::class)->tenantIdsForAccount($tenant);
        $users = User::withoutGlobalScopes()->whereIn('tenant_id', $tenantIds)->count();
        $this->assertWithinLimit($users + $additionalUsers, $plan->max_users, 'user_limit');
    }

    public function assertMonthlySalesCapacity(Tenant $tenant, int $additionalSales = 1): void
    {
        $plan = $this->planFor($tenant);
        $count = $this->monthlySalesForAccount($tenant);

        $this->assertWithinLimit($count + $additionalSales, $plan->max_records_per_month, 'monthly_sales_limit');
    }

    public function assertStorageCapacity(Tenant $tenant, int $incomingBytes): void
    {
        $plan = $this->planFor($tenant);
        $tenantIds = app(TenantWorkspaceService::class)->tenantIdsForAccount($tenant);
        $storageUsedBytes = (int) Tenant::withTrashed()->whereIn('id', $tenantIds)->sum('storage_used_bytes');
        $limitBytes = $plan->max_storage_mb * 1024 * 1024;
        $this->assertWithinLimit($storageUsedBytes + $incomingBytes, $limitBytes, 'storage_limit');
    }

    public function assertApiCapacity(Tenant $tenant): void
    {
        $plan = $this->planFor($tenant);
        $tenantIds = app(TenantWorkspaceService::class)->tenantIdsForAccount($tenant);
        $callsToday = $tenant->getConnection()->table('api_usage_logs')
            ->whereIn('tenant_id', $tenantIds)
            ->where('created_at', '>=', today())
            ->count();

        $this->assertWithinLimit($callsToday + 1, $plan->max_api_calls_per_day, 'api_limit');
    }

    public function usage(Tenant $tenant): array
    {
        $tenantIds = app(TenantWorkspaceService::class)->tenantIdsForAccount($tenant);
        $monthlySales = $this->monthlySalesForAccount($tenant);

        return [
            'users' => User::withoutGlobalScopes()->whereIn('tenant_id', $tenantIds)->count(),
            'monthly_sales' => $monthlySales,
            'storage_bytes' => (int) Tenant::withTrashed()->whereIn('id', $tenantIds)->sum('storage_used_bytes'),
            'api_calls_today' => DB::table('api_usage_logs')
                ->whereIn('tenant_id', $tenantIds)
                ->where('created_at', '>=', today())
                ->count(),
        ];
    }

    private function monthlySalesForAccount(Tenant $tenant): int
    {
        $tenantIds = app(TenantWorkspaceService::class)->tenantIdsForAccount($tenant);

        return array_sum(array_map(
            fn (int $tenantId): int => app(TenantContext::class)->run($tenantId, fn (): int => Sale::query()
                ->where('sold_at', '>=', now()->startOfMonth())
                ->where('sold_at', '<', now()->startOfMonth()->addMonth())
                ->count()),
            $tenantIds,
        ));
    }

    private function tenantSubscriptionFor(Tenant $tenant): ?TenantSubscription
    {
        $account = app(TenantWorkspaceService::class)->rootForTenant($tenant);

        return TenantSubscription::query()->where('tenant_id', $account->id)->first();
    }

    public function assertPlanCanServeCurrentUsage(Tenant $tenant, Plan $plan): void
    {
        $usage = $this->usage($tenant);
        $limits = [
            'users' => $plan->max_users,
            'monthly_sales' => $plan->max_records_per_month,
            'storage_bytes' => $plan->max_storage_mb * 1024 * 1024,
            'api_calls_today' => $plan->max_api_calls_per_day,
        ];

        foreach ($limits as $key => $limit) {
            if ($limit !== null && $usage[$key] > $limit) {
                throw ValidationException::withMessages([
                    'plan' => ["Current {$key} usage ({$usage[$key]}) exceeds the selected plan limit ({$limit})."],
                ]);
            }
        }
    }

    public function canPlanServeCurrentUsage(Tenant $tenant, Plan $plan): bool
    {
        try {
            $this->assertPlanCanServeCurrentUsage($tenant, $plan);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    private function assertWithinLimit(int $value, ?int $limit, string $field): void
    {
        if ($limit !== null && $value > $limit) {
            throw ValidationException::withMessages([
                $field => ["This plan's limit is {$limit}; current or requested usage is {$value}."],
            ]);
        }
    }
}
