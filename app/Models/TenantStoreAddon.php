<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TenantStoreAddon extends Model
{
    protected $fillable = [
        'tenant_id',
        'subscription_id',
        'invoice_id',
        'quantity',
        'starts_at',
        'ends_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }
}
