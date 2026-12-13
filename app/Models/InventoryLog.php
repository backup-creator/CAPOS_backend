<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryLog extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'store_id', 'product_id', 'user_id', 'reference_uuid', 'type', 'qty_change', 'qty_after', 'notes',
        'batch_number', 'expiry_date',
    ];

    protected function casts(): array
    {
        return ['qty_change' => 'decimal:2', 'qty_after' => 'decimal:2', 'expiry_date' => 'date:Y-m-d'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
