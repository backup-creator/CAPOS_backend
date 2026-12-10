<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LicenseSigningRequest extends Model
{
    protected $fillable = [
        'store_uuid', 'tenant_id', 'tier', 'licensee', 'duration_days',
        'expires_at', 'status', 'signed_token', 'replaced_store_uuid',
        'requested_by_user_id', 'verified_by_key_id',
    ];

    protected function casts(): array
    {
        return [
            'duration_days' => 'integer',
            'expires_at' => 'datetime',
            'tenant_id' => 'integer',
            'requested_by_user_id' => 'integer',
        ];
    }
}
