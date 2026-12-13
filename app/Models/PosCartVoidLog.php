<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PosCartVoidLog extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'uuid', 'store_id', 'business_day_id', 'shift_id', 'cashier_user_id', 'authorized_by_user_id',
        'product_id', 'product_name', 'qty_removed', 'unit_price', 'amount_voided',
        'reason', 'action_type', 'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'qty_removed' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'amount_voided' => 'decimal:2',
            'occurred_at' => 'datetime',
        ];
    }

    public function businessDay(): BelongsTo
    {
        return $this->belongsTo(BusinessDay::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_user_id');
    }

    public function authorizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by_user_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
