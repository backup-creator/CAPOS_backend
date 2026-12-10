<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RefundSettlement extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    public const UPDATED_AT = null;

    protected $fillable = [
        'id', 'refund_id', 'refund_method', 'amount_centavos',
        'settlement_state', 'confirmed_at', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_centavos' => 'integer',
            'confirmed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
