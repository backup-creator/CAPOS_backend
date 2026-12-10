<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    protected $fillable = [
        'slug', 'name', 'monthly_price', 'annual_price', 'max_users', 'max_records_per_month',
        'max_storage_mb', 'max_api_calls_per_day', 'reports_level', 'support_tier', 'uptime_sla',
        'trial_days', 'limits_json', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'annual_price' => 'decimal:2',
            'limits_json' => 'array',
            'is_active' => 'boolean',
        ];
    }
}
