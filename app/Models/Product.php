<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = [
        'category_id', 'name', 'sku', 'barcode', 'image_path', 'cost_price', 'selling_price', 'stock_qty',
        'low_stock_threshold', 'unit_name', 'purchase_unit_name', 'units_per_purchase', 'has_variants',
        'track_inventory', 'is_active', 'batch_number', 'expiry_date', 'wholesale_price', 'notes', 'tax_category',
        'cost_price_centavos', 'reorder_level', 'is_sc_pwd_eligible',
    ];

    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'selling_price' => 'decimal:2',
            'wholesale_price' => 'decimal:2',
            'stock_qty' => 'decimal:2',
            'low_stock_threshold' => 'decimal:2',
            'units_per_purchase' => 'decimal:2',
            'has_variants' => 'boolean',
            'track_inventory' => 'boolean',
            'is_active' => 'boolean',
            'expiry_date' => 'date:Y-m-d',
            'cost_price_centavos' => 'integer',
            'reorder_level' => 'decimal:4',
            'is_sc_pwd_eligible' => 'boolean',
        ];
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function variants()
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function modifiers()
    {
        return $this->belongsToMany(Modifier::class, 'product_modifier')
            ->using(ProductModifier::class)
            ->withPivot('tenant_id')
            ->withTimestamps();
    }
}
