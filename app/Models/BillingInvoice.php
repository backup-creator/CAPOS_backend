<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BillingInvoice extends Model
{
    protected $fillable = [
        'invoice_number', 'tenant_id', 'subscription_id', 'plan_code', 'billing_cycle',
        'amount_centavos', 'currency', 'status', 'issued_at', 'due_at', 'paid_at', 'metadata_json',
    ];

    protected function casts(): array
    {
        return [
            'amount_centavos' => 'integer',
            'issued_at' => 'datetime',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
            'metadata_json' => 'array',
        ];
    }
}
