<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'uuid', 'shift_id', 'business_day_id', 'cashier_id', 'order_number', 'daily_order_no', 'subtotal', 'discount_amount', 'discount_reason',
        'grand_total', 'total_cost', 'status', 'voided_by', 'voided_at', 'void_reason', 'sold_at',
        'voided_by_user_id', 'inventory_restored', 'voided_on_prior_shift', 'taxable_sales_total', 'vat_amount',
        'vat_exempt_sales_total', 'zero_rated_sales_total', 'senior_pwd_discount_amount',
        'order_type', 'table_label',
        'customer_id', 'loyalty_discount_php', 'loyalty_balance_after', 'loyalty_stamps_earned',
        'loyalty_stamps_redeemed', 'loyalty_stamps_required',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2', 'discount_amount' => 'decimal:2', 'grand_total' => 'decimal:2',
            'loyalty_discount_php' => 'decimal:2', 'total_cost' => 'decimal:2',
            'taxable_sales_total' => 'decimal:2', 'vat_amount' => 'decimal:2',
            'vat_exempt_sales_total' => 'decimal:2', 'zero_rated_sales_total' => 'decimal:2',
            'senior_pwd_discount_amount' => 'decimal:2',
            'inventory_restored' => 'boolean', 'voided_on_prior_shift' => 'boolean',
            'loyalty_balance_after' => 'integer', 'loyalty_stamps_earned' => 'integer',
            'loyalty_stamps_redeemed' => 'integer', 'loyalty_stamps_required' => 'integer',
            'sold_at' => 'datetime', 'voided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (Sale $sale): void {
            throw new \LogicException('Sales are append-only and cannot be deleted.');
        });
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }

    public function businessDay()
    {
        return $this->belongsTo(BusinessDay::class);
    }

    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function items()
    {
        return $this->hasMany(SaleItem::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function voidedBy()
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function voidedByUser()
    {
        return $this->belongsTo(User::class, 'voided_by_user_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function loyaltyTransactions()
    {
        return $this->hasMany(LoyaltyTransaction::class);
    }
}
