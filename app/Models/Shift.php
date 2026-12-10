<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Shift extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'uuid', 'device_name', 'cashier_id', 'business_day_id', 'opened_at', 'closed_at', 'opening_cash', 'total_cash_sales',
        'total_ewallet_sales', 'total_cash_in', 'total_cash_out', 'expected_cash', 'actual_cash', 'short_over',
        'status', 'notes', 'store_id', 'opening_float_cents', 'opening_float_event_key',
        'z_snapshot_json', 'is_v15_immutable',
    ];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime', 'closed_at' => 'datetime', 'opening_cash' => 'decimal:2',
            'total_cash_sales' => 'decimal:2', 'total_ewallet_sales' => 'decimal:2', 'total_cash_in' => 'decimal:2',
            'total_cash_out' => 'decimal:2', 'expected_cash' => 'decimal:2', 'actual_cash' => 'decimal:2',
            'short_over' => 'decimal:2',
            'opening_float_cents' => 'integer',
            'z_snapshot_json' => 'array',
            'is_v15_immutable' => 'boolean',
        ];
    }

    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function businessDay()
    {
        return $this->belongsTo(BusinessDay::class);
    }

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function cashMovements()
    {
        return $this->hasMany(CashMovement::class);
    }
}
