<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SaleRefund extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    public const UPDATED_AT = null;

    protected $fillable = [
        'id', 'store_id', 'store_uuid', 'original_sale_id', 'refund_shift_id',
        'total_refund_centavos', 'reason', 'authorized_by_user_id',
        'authorized_by_role', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'total_refund_centavos' => 'integer',
            'authorized_by_user_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleRefundItem::class, 'refund_id');
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(RefundSettlement::class, 'refund_id');
    }
}
