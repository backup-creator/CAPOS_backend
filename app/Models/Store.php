<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Store extends Model
{
    protected $fillable = [
        'tenant_id', 'store_uuid', 'name', 'tax_regime', 'vat_rate',
        'vat_registered', 'allow_negative_stock', 'require_pin_for_line_void',
    ];

    protected function casts(): array
    {
        return [
            'vat_rate' => 'decimal:2',
            'vat_registered' => 'boolean',
            'allow_negative_stock' => 'boolean',
            'require_pin_for_line_void' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'store_user')
            ->withPivot('tenant_id')
            ->withTimestamps();
    }

    public function inventoryLogs(): HasMany
    {
        return $this->hasMany(InventoryLog::class);
    }
}
