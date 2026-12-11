<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BillingPayment extends Model
{
    protected $fillable = [
        'invoice_id', 'tenant_id', 'provider', 'provider_reference', 'amount_centavos',
        'status', 'paid_at', 'payload_json',
    ];

    protected function casts(): array
    {
        return [
            'amount_centavos' => 'integer',
            'paid_at' => 'datetime',
            'payload_json' => 'array',
        ];
    }
}
