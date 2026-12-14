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
        $counts = ['free' => 0, 'standard' => 0, 'premium' => 0];

        Tenant::query()
            ->where('status', 'active')
            ->with('latestSubscription.plan')
            ->get()
            ->each(function (Tenant $tenant) use (&$counts): void {
                $slug = $tenant->latestSubscription?->plan?->slug;
                if ($slug !== null && array_key_exists($slug, $counts)) {
                    $counts[$slug]++;
                }
            });

        return [
            'datasets' => [[
                'label' => 'Active tenants',
                'data' => array_values($counts),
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
