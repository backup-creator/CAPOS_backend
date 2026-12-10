<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PointsCustomer extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'store_id', 'store_uuid', 'name', 'phone', 'member_code', 'points_balance',
    ];

    protected function casts(): array
    {
        return ['points_balance' => 'integer'];
    }
}
