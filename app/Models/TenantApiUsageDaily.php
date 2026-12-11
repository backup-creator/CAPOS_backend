<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TenantApiUsageDaily extends Model
{
    protected $table = 'tenant_api_usage_daily';

    protected $fillable = ['tenant_id', 'usage_date', 'request_count'];

    protected function casts(): array
    {
        return [
            'usage_date' => 'date:Y-m-d',
            'request_count' => 'integer',
        ];
    }
}
