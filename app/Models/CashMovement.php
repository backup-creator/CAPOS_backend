<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class CashMovement extends Model
{
    use BelongsToTenant;

    protected $fillable = ['uuid', 'shift_id', 'user_id', 'type', 'amount', 'reason', 'recorded_at'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'recorded_at' => 'datetime'];
    }

    public function shift()
    {
        return $this->belongsTo(Shift::class);
    }
}
