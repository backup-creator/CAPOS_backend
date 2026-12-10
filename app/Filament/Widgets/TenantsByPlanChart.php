<?php

namespace App\Filament\Widgets;

use App\Models\Tenant;
use Filament\Widgets\ChartWidget;

class TenantsByPlanChart extends ChartWidget
{
    protected ?string $heading = 'Active tenants by plan';

    protected ?string $maxHeight = '320px';

    protected function getData(): array
    {
        $counts = collect(['free' => 0, 'standard' => 0, 'premium' => 0]);

        Tenant::query()
            ->where('status', 'active')
            ->with('latestSubscription.plan')
            ->get()
            ->each(function (Tenant $tenant) use ($counts): void {
                $slug = $tenant->latestSubscription?->plan?->slug;
                if ($slug && $counts->has($slug)) {
                    $counts[$slug]++;
                }
            });

        return [
            'datasets' => [[
                'label' => 'Active tenants',
                'data' => $counts->values()->all(),
                'backgroundColor' => ['#0f766e', '#f59e0b', '#6366f1'],
            ]],
            'labels' => ['Free', 'Standard', 'Premium'],
        ];
    }

    protected function getType(): string
    {
        return 'doughnut';
    }
}
