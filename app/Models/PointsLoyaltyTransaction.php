<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PointsLoyaltyTransaction extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id', 'store_uuid', 'event_key', 'points_customer_id', 'sale_id', 'refund_id',
        'transaction_type', 'points_delta', 'balance_after',
        'authorized_by_user_id', 'authorized_by_role', 'reason', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'points_delta' => 'integer',
            'balance_after' => 'integer',
            'authorized_by_user_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
