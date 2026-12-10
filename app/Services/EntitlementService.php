<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\Sale;
use App\Models\Subscription;
use App\Models\Tenant;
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
        return $tenant->subscriptions()->with('plan')->latest('id')->first();
    }

    public function planFor(Tenant $tenant): Plan
    {
        $subscription = $this->subscriptionFor($tenant);

        if (! $subscription?->plan) {
            throw ValidationException::withMessages(['subscription' => ['This workspace has no subscription plan assigned.']]);
        }

        return $subscription->plan;
    }

    public function assertUsable(Tenant $tenant): void
    {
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

        if (! $isActive && ! $trialIsCurrent && ! $graceIsCurrent) {
            throw ValidationException::withMessages([
                'subscription' => ['Workspace access is paused. Review the plan and billing status to continue.'],
            ]);
        }
    }

    public function assertUserCapacity(Tenant $tenant, int $additionalUsers = 1): void
    {
        $plan = $this->planFor($tenant);
        $this->assertWithinLimit($tenant->users()->count() + $additionalUsers, $plan->max_users, 'user_limit');
    }

    public function assertMonthlySalesCapacity(Tenant $tenant, int $additionalSales = 1): void
    {
        $plan = $this->planFor($tenant);
        $count = app(TenantContext::class)->run($tenant->id, fn (): int => Sale::query()
            ->where('sold_at', '>=', now()->startOfMonth())
            ->where('sold_at', '<', now()->startOfMonth()->addMonth())
            ->count());

        $this->assertWithinLimit($count + $additionalSales, $plan->max_records_per_month, 'monthly_sales_limit');
    }

    public function assertStorageCapacity(Tenant $tenant, int $incomingBytes): void
    {
        $plan = $this->planFor($tenant);
        $limitBytes = $plan->max_storage_mb * 1024 * 1024;
        $this->assertWithinLimit($tenant->storage_used_bytes + $incomingBytes, $limitBytes, 'storage_limit');
    }

    public function assertApiCapacity(Tenant $tenant): void
    {
        $plan = $this->planFor($tenant);
        $callsToday = $tenant->getConnection()->table('api_usage_logs')
            ->where('tenant_id', $tenant->id)
            ->where('created_at', '>=', today())
            ->count();

        $this->assertWithinLimit($callsToday + 1, $plan->max_api_calls_per_day, 'api_limit');
    }

    public function usage(Tenant $tenant): array
    {
        $monthlySales = app(TenantContext::class)->run($tenant->id, fn (): int => Sale::query()
            ->where('sold_at', '>=', now()->startOfMonth())
            ->where('sold_at', '<', now()->startOfMonth()->addMonth())
            ->count());

        return [
            'users' => $tenant->users()->count(),
            'monthly_sales' => $monthlySales,
            'storage_bytes' => (int) $tenant->storage_used_bytes,
            'api_calls_today' => DB::table('api_usage_logs')
                ->where('tenant_id', $tenant->id)
                ->where('created_at', '>=', today())
                ->count(),
        ];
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
