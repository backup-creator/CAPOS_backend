<?php

namespace App\Filament\Widgets;

use App\Models\Subscription;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

class PlatformStatsOverview extends StatsOverviewWidget
{
    protected int|array|null $columns = 4;

    protected function getStats(): array
    {
        $totalTenants = Tenant::query()->count();
        $activeTenants = Tenant::query()->where('status', 'active')->count();
        $suspendedTenants = Tenant::query()->where('status', 'suspended')->count();
        $paidSubscriptions = Subscription::withoutGlobalScope(TenantScope::class)
            ->where('status', 'active')
            ->with('plan')
            ->get()
            ->filter(fn (Subscription $subscription): bool => (float) $subscription->plan->monthly_price > 0
                || (float) $subscription->plan->annual_price > 0);
        $monthlyRecurringRevenue = $paidSubscriptions->sum(fn (Subscription $subscription): float => (float) (
            $subscription->billing_cycle === 'annual'
                ? $subscription->plan->annual_price / 12
                : $subscription->plan->monthly_price
        ));
        $storageBytes = (int) Tenant::query()->sum('storage_used_bytes');
        $apiRequestsToday = DB::table('api_usage_logs')->where('created_at', '>=', today())->count();

        return [
            Stat::make('Total tenants', number_format($totalTenants))
                ->description(number_format($activeTenants).' active · '.number_format($suspendedTenants).' suspended'),
            Stat::make('Active paid subscriptions', number_format($paidSubscriptions->count()))
                ->description('Estimated simulated MRR: ₱'.number_format($monthlyRecurringRevenue, 2)),
            Stat::make('Platform storage', number_format($storageBytes / 1073741824, 2).' GB')
                ->description(number_format($storageBytes / 1048576, 2).' MB in use'),
            Stat::make('API requests today', number_format($apiRequestsToday)),
        ];
    }
}
