<?php

namespace App\Models\Concerns;

use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToTenant
{
    protected static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function ($model): void {
            $tenantId = app(TenantContext::class)->id();

            if ($model instanceof User && $model->role === 'platform_admin' && $tenantId === null) {
                $model->tenant_id = null;

                return;
            }

            if ($tenantId === null) {
                throw new \LogicException('A tenant context is required to create tenant-owned records.');
            }

            if ($model->tenant_id !== null && (int) $model->tenant_id !== $tenantId) {
                throw new \LogicException('The record tenant does not match the active tenant.');
            }

            $model->tenant_id = $tenantId;
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
