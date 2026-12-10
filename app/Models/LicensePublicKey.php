<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LicensePublicKey extends Model
{
    protected $primaryKey = 'key_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'key_id', 'public_key_base64', 'status', 'valid_from', 'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'valid_from' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }
}
