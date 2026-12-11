<?php

return [
    'legacy_pos_compatibility' => env('CAPOS_LEGACY_POS_COMPATIBILITY', false),
    'enforce_saas_entitlements' => env('CAPOS_ENFORCE_SAAS_ENTITLEMENTS', true),
    'payment_mode' => env('PAYMENT_MODE', 'sandbox_simulated'),
    'payment_webhook_secret' => env('PAYMENT_WEBHOOK_SECRET', ''),
    'rate_limits' => [
        'auth_per_minute' => (int) env('CAPOS_AUTH_RATE_LIMIT_PER_MINUTE', 10),
        'public_api_per_minute' => (int) env('CAPOS_PUBLIC_API_RATE_LIMIT_PER_MINUTE', 60),
        'tenant_api_min_per_minute' => (int) env('CAPOS_TENANT_API_MIN_PER_MINUTE', 60),
        'tenant_api_max_per_minute' => (int) env('CAPOS_TENANT_API_MAX_PER_MINUTE', 300),
    ],
];
