<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\Scopes\TenantScope;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;

class SubscriptionLifecycleService
{
    public function processExpired(): int
    {
        $changed = 0;
        $freePlan = Plan::query()->where('slug', 'free')->firstOrFail();

        Subscription::withoutGlobalScope(TenantScope::class)
            ->where(function ($query): void {
                $query->where(function ($trial): void {
                    $trial->where('status', 'trialing')->whereNotNull('trial_ends_at')->where('trial_ends_at', '<=', now());
                })->orWhere(function ($period): void {
                    $period->where('cancel_at_period_end', true)->whereNotNull('current_period_end')->where('current_period_end', '<=', now());
                })->orWhere(function ($grace): void {
                    $grace->where('status', 'past_due')->whereNotNull('grace_ends_at')->where('grace_ends_at', '<=', now());
                });
            })
            ->with('tenant')
            ->chunkById(100, function ($subscriptions) use (&$changed, $freePlan): void {
                foreach ($subscriptions as $subscription) {
                    $tenant = $subscription->tenant;

                    if (! $tenant || $tenant->status !== 'active') {
                        continue;
                    }

                    $canMoveToFree = app(EntitlementService::class)->canPlanServeCurrentUsage($tenant, $freePlan);

                    DB::transaction(function () use ($subscription, $tenant, $freePlan, $canMoveToFree, &$changed): void {
                        if ($canMoveToFree) {
                            $subscription->update([
                                'plan_id' => $freePlan->id,
                                'billing_cycle' => 'monthly',
                                'status' => 'active',
                                'trial_ends_at' => null,
                                'grace_ends_at' => null,
                                'cancel_at_period_end' => false,
                                'canceled_at' => now(),
                                'current_period_start' => now(),
                                'current_period_end' => now()->addMonth(),
                            ]);
                            app(TenantAuditLogger::class)->record('subscription.downgraded', $tenant->id, null, ['plan' => 'free']);
                        } else {
                            $subscription->update([
                                'status' => 'past_due',
                                'grace_ends_at' => null,
                                'cancel_at_period_end' => false,
                            ]);
                        }
                        $changed++;
                    });
                }
            });

        return $changed;
    }
}
