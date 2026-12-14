<?php

namespace App\Support;

use App\Models\Plan;

class StoreArchetypes
{
    public static function presets(): array
    {
        return [
            'retail' => [
                'label' => 'Retail',
                'description' => 'Sari-sari store, mini-mart, or hardware',
                'icon' => 'Store',
                'modules' => ['retail'],
            ],
            'cafe' => [
                'label' => 'Cafe',
                'description' => 'Cafe, milk tea, or bakery',
                'icon' => 'Coffee',
                'modules' => ['cafe'],
            ],
            'restaurant' => [
                'label' => 'Restaurant',
                'description' => 'Eatery or casual dining with tables and tabs',
                'icon' => 'Utensils',
                'modules' => ['restaurant'],
            ],
            'specialty_expiry' => [
                'label' => 'Pharmacy & Specialty',
                'description' => 'Pharmacy, cosmetics, or agri-vet with expiry tracking',
                'icon' => 'Pill',
                'modules' => ['specialty_expiry'],
            ],
            'service' => [
                'label' => 'Services',
                'description' => 'Salon, barbershop, laundry, or repair shop',
                'icon' => 'Scissors',
                'modules' => ['service'],
            ],
            'weight_bulk' => [
                'label' => 'Weight & Bulk',
                'description' => 'Meat, produce, rice, or water refilling',
                'icon' => 'Scale',
                'modules' => ['weight_bulk'],
            ],
        ];
    }

    public static function moduleOptions(): array
    {
        return [
            ...collect(self::presets())
                ->mapWithKeys(fn (array $preset, string $key): array => [$key => $preset['label']])
                ->all(),
            'loyalty' => 'Loyalty Program',
        ];
    }

    public static function availableModulesForPlan(Plan $plan): array
    {
        $configured = $plan->limits_json['modules'] ?? null;
        if (is_array($configured)) {
            return array_values(array_intersect(array_keys(self::moduleOptions()), $configured));
        }

        return match ($plan->slug) {
            'standard' => ['retail', 'cafe', 'restaurant', 'weight_bulk', 'loyalty'],
            'premium' => array_keys(self::moduleOptions()),
            default => ['retail', 'cafe'],
        };
    }

    public static function modulesForPreset(string $preset): array
    {
        return self::presets()[$preset]['modules'] ?? [];
    }

    public static function defaultAllowNegativeStock(string $preset): bool
    {
        return in_array($preset, ['retail', 'cafe', 'restaurant', 'service'], true);
    }
}
