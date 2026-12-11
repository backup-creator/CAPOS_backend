<?php

return [
    'starter_free' => [
        'name' => 'Starter Free',
        'monthly_price_centavos' => 0,
        'annual_price_centavos' => 0,
        'trial_days' => 0,
        'limits' => [
            'max_stores' => 1,
            'max_users' => 3,
            'max_skus' => 15,
            'api_calls_per_day' => 250,
            'storage_mb' => 100,
        ],
        'features' => [
            'cloud_hq_reports' => false,
            'csv_bulk_import' => false,
            'multi_branch' => false,
            'scheduled_exports' => false,
        ],
        'sla_target' => null,
        'support_tier' => 'Community / FAQ',
    ],
    'cloud_standard' => [
        'name' => 'Cloud Standard',
        'monthly_price_centavos' => 49900,
        'annual_price_centavos' => 499000,
        'trial_days' => 14,
        'limits' => [
            'max_stores' => 1,
            'max_users' => 15,
            'max_skus' => null,
            'api_calls_per_day' => 2000,
            'storage_mb' => 2048,
        ],
        'features' => [
            'cloud_hq_reports' => true,
            'csv_bulk_import' => true,
            'multi_branch' => false,
            'scheduled_exports' => false,
        ],
        'sla_target' => '99.0%',
        'support_tier' => 'Email (2 business days)',
    ],
    'cloud_premium' => [
        'name' => 'Cloud Premium',
        'monthly_price_centavos' => 89900,
        'annual_price_centavos' => 899000,
        'trial_days' => 14,
        'limits' => [
            'max_stores' => null,
            'max_users' => null,
            'max_skus' => null,
            'api_calls_per_day' => 10000,
            'storage_mb' => 20480,
        ],
        'features' => [
            'cloud_hq_reports' => true,
            'csv_bulk_import' => true,
            'multi_branch' => true,
            'scheduled_exports' => true,
        ],
        'sla_target' => '99.5%',
        'support_tier' => 'Email + Chat (1 business day)',
    ],
];
