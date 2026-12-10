<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class SaleItem extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'uuid', 'sale_id', 'product_id', 'product_variant_id', 'product_name', 'variant_name',
        'modifiers_json', 'quantity', 'unit_cost', 'unit_price', 'line_total', 'assigned_staff_id',
        'service_status', 'item_note', 'commission_amount', 'batch_number',
        'unit_name', 'expiry_date', 'tax_category_snapshot',
        'line_index', 'is_open_price', 'is_sc_pwd_eligible',
        'gross_centavos', 'line_discount_centavos', 'allocated_cart_discount_centavos',
        'sc_pwd_discount_centavos', 'vat_exempt_centavos', 'vat_amount_centavos',
        'net_centavos', 'unit_cost_centavos',
    ];

    protected function casts(): array
    {
        return [
            'modifiers_json' => 'array', 'quantity' => 'decimal:2', 'unit_cost' => 'decimal:2',
            'unit_price' => 'decimal:2', 'line_total' => 'decimal:2',
            'commission_amount' => 'decimal:2',
            'expiry_date' => 'date:Y-m-d',
            'quantity' => 'decimal:4', 'is_open_price' => 'boolean',
            'is_sc_pwd_eligible' => 'boolean', 'gross_centavos' => 'integer',
            'line_discount_centavos' => 'integer', 'allocated_cart_discount_centavos' => 'integer',
            'sc_pwd_discount_centavos' => 'integer', 'vat_exempt_centavos' => 'integer',
            'vat_amount_centavos' => 'integer', 'net_centavos' => 'integer',
            'unit_cost_centavos' => 'integer',
        ];
    }

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function assignedStaff()
    {
        return $this->belongsTo(User::class, 'assigned_staff_id');
    }
}
