<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Modifier extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = ['name', 'additional_price', 'is_active'];

    protected function casts(): array
    {
        return ['additional_price' => 'decimal:2', 'is_active' => 'boolean'];
    }

    public function products()
    {
        return $this->belongsToMany(Product::class, 'product_modifier')
            ->using(ProductModifier::class)
            ->withPivot('tenant_id')
            ->withTimestamps();
    }
}
