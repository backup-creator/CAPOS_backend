<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionPlan extends Model
{
    protected $fillable = [
        'code', 'name', 'monthly_price_centavos', 'annual_price_centavos', 'trial_days',
        'limits_json', 'features_json', 'sla_target', 'support_tier', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price_centavos' => 'integer',
            'annual_price_centavos' => 'integer',
            'trial_days' => 'integer',
            'limits_json' => 'array',
            'features_json' => 'array',
            'is_active' => 'boolean',
        ];
    }
}
