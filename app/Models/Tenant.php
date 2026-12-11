<?php

namespace App\Models;

use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tenant extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'uuid', 'name', 'slug', 'status', 'store_mode', 'storage_used_bytes',
        'deletion_requested_at', 'suspended_at', 'suspension_reason',
    ];

    protected function casts(): array
    {
        return [
            'storage_used_bytes' => 'integer',
            'deletion_requested_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class)->withoutGlobalScope(TenantScope::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function currentSubscription(): ?Subscription
    {
        return $this->latestSubscription()->with('plan')->first();
    }

    public function latestSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)
            ->withoutGlobalScope(TenantScope::class)
            ->latestOfMany();
    }
}
