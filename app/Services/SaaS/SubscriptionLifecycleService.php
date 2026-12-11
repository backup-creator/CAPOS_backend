<?php

namespace App\Services\SaaS;

use App\Models\Tenant;
use App\Models\TenantSubscription;

class SubscriptionLifecycleService
{
    /**
     * @return array{trials_expired: int, grace_periods_expired: int, cancellations_processed: int}
     */
    public function process(): array
    {
        $now = now();
        $counts = [
            'trials_expired' => 0,
            'grace_periods_expired' => 0,
            'cancellations_processed' => 0,
        ];

        TenantSubscription::query()
            ->where('status', 'trialing')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<=', $now)
            ->chunkById(100, function ($subscriptions) use (&$counts, $now): void {
                foreach ($subscriptions as $subscription) {
                    $subscription->update([
                        'status' => 'active',
                        'plan_code' => 'starter_free',
                        'trial_ends_at' => null,
                        'current_period_start' => $now,
                        'current_period_end' => null,
                    ]);
                    $counts['trials_expired']++;
                }
            });

        TenantSubscription::query()
            ->where('status', 'past_due')
            ->whereNotNull('grace_period_ends_at')
            ->where('grace_period_ends_at', '<=', $now)
            ->chunkById(100, function ($subscriptions) use (&$counts, $now): void {
                foreach ($subscriptions as $subscription) {
                    $subscription->update(['status' => 'suspended']);
                    Tenant::withTrashed()->whereKey($subscription->tenant_id)->update([
                        'status' => 'suspended',
                        'suspended_at' => $now,
                        'suspension_reason' => 'Subscription grace period expired.',
                    ]);
                    $counts['grace_periods_expired']++;
                }
            });

        TenantSubscription::query()
            ->where('cancel_at_period_end', true)
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '<=', $now)
            ->chunkById(100, function ($subscriptions) use (&$counts, $now): void {
                foreach ($subscriptions as $subscription) {
                    $subscription->update([
                        'status' => 'active',
                        'plan_code' => 'starter_free',
                        'cancel_at_period_end' => false,
                        'cancelled_at' => $now,
                        'current_period_start' => $now,
                        'current_period_end' => null,
                    ]);
                    $counts['cancellations_processed']++;
                }
            });

        return $counts;
    }
}
