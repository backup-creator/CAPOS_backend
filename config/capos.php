<?php

return [
    'legacy_pos_compatibility' => env('CAPOS_LEGACY_POS_COMPATIBILITY', false),
    'enforce_saas_entitlements' => env('CAPOS_ENFORCE_SAAS_ENTITLEMENTS', true),
    'payment_mode' => env('PAYMENT_MODE', 'sandbox_simulated'),
    'payment_webhook_secret' => env('PAYMENT_WEBHOOK_SECRET', ''),
];
