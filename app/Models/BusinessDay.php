<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessDay extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'store_id', 'business_date', 'z_reading_number', 'status', 'opened_by', 'opened_at', 'closed_by', 'closed_at',
        'opening_float_total', 'gross_sales', 'discounts_total', 'loyalty_discounts_total', 'net_sales',
        'cash_total', 'gcash_total', 'maya_total', 'expected_cash_total', 'actual_cash_total',
        'cash_variance_total', 'transactions_count', 'voided_count', 'first_receipt_no', 'last_receipt_no',
        'cumulative_grand_total', 'notes', 'voided_sales_total', 'cart_void_count', 'cart_void_total',
        'taxable_sales_total', 'vat_amount_total', 'vat_exempt_sales_total', 'zero_rated_sales_total',
        'senior_pwd_discount_total',
    ];

    protected function casts(): array
    {
        return [
            'business_date' => 'date',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'opening_float_total' => 'decimal:2',
            'gross_sales' => 'decimal:2',
            'discounts_total' => 'decimal:2',
            'loyalty_discounts_total' => 'decimal:2',
            'net_sales' => 'decimal:2',
            'cash_total' => 'decimal:2',
            'gcash_total' => 'decimal:2',
            'maya_total' => 'decimal:2',
            'expected_cash_total' => 'decimal:2',
            'actual_cash_total' => 'decimal:2',
            'cash_variance_total' => 'decimal:2',
            'cumulative_grand_total' => 'decimal:2',
            'voided_sales_total' => 'decimal:2',
            'cart_void_count' => 'integer',
            'cart_void_total' => 'decimal:2',
            'taxable_sales_total' => 'decimal:2',
            'vat_amount_total' => 'decimal:2',
            'vat_exempt_sales_total' => 'decimal:2',
            'zero_rated_sales_total' => 'decimal:2',
            'senior_pwd_discount_total' => 'decimal:2',
        ];
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
