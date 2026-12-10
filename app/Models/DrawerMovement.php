<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DrawerMovement extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'store_id', 'store_uuid', 'shift_id', 'event_key', 'movement_type',
        'amount_centavos', 'source_type', 'source_id',
        'authorized_by_user_id', 'authorized_by_role', 'reason', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_centavos' => 'integer',
            'authorized_by_user_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
