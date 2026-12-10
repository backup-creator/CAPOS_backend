<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'uuid', 'sale_id', 'method', 'amount', 'amount_tendered', 'change_amount', 'reference_number', 'paid_at',
        'tender_method', 'tendered_centavos', 'applied_centavos', 'change_centavos',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'amount_tendered' => 'decimal:2', 'change_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'tendered_centavos' => 'integer', 'applied_centavos' => 'integer',
            'change_centavos' => 'integer',
        ];
    }

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }
}
