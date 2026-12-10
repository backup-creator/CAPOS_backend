<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\Pivot;

class ProductModifier extends Pivot
{
    use BelongsToTenant;

    protected $table = 'product_modifier';

    protected $fillable = ['product_id', 'modifier_id', 'tenant_id'];

    public $incrementing = false;
}
