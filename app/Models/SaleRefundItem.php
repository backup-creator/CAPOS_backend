<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleRefundItem extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'refund_id', 'sale_item_id', 'product_id', 'variant_id', 'quantity',
        'refund_amount_centavos', 'stock_disposition', 'is_open_price',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'refund_amount_centavos' => 'integer',
            'is_open_price' => 'boolean',
        ];
    }
}
