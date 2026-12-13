<?php

namespace App\Services;

use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Support\StoreArchetypes;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TenantWorkspaceService
{
    public function rootForUser(User $user): Tenant
    {
        $homeTenant = Tenant::withTrashed()->findOrFail($user->homeTenantId());

        return $this->rootForTenant($homeTenant);
    }

    public function rootForTenant(Tenant $tenant): Tenant
    {
        if ($tenant->owner_tenant_id === null) {
            return $tenant;
        }

        return Tenant::withTrashed()->findOrFail($tenant->owner_tenant_id);
    }

    /**
     * @return list<int>
     */
    public function tenantIdsForAccount(Tenant $tenant): array
    {
        $root = $this->rootForTenant($tenant);

        return Tenant::query()
            ->where(function ($query) use ($root): void {
                $query->whereKey($root->id)
                    ->orWhere('owner_tenant_id', $root->id);
            })
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @return Collection<int, Tenant>
     */
    public function workspacesFor(User $user): Collection
    {
        $root = $this->rootForUser($user);

        return Tenant::query()
            ->where(function ($query) use ($root): void {
                $query->whereKey($root->id)
                    ->orWhere('owner_tenant_id', $root->id);
            })
            ->where('status', 'active')
            ->orderBy('id')
            ->get(['id', 'uuid', 'name', 'store_mode', 'owner_tenant_id']);
    }

    public function resolve(User $user, ?string $workspaceUuid = null): Tenant
    {
        $root = $this->rootForUser($user);
        $homeTenant = Tenant::query()->findOrFail($user->homeTenantId());
        if ($user->role !== 'tenant_admin') {
            abort_if($workspaceUuid !== null && $workspaceUuid !== $homeTenant->uuid, 404, 'Workspace not found.');

            return $homeTenant;
        }

        $workspaceUuid ??= $root->uuid;

        $workspace = Tenant::query()
            ->where('uuid', $workspaceUuid)
            ->where('status', 'active')
            ->where(function ($query) use ($root): void {
                $query->whereKey($root->id)
                    ->orWhere('owner_tenant_id', $root->id);
            })
            ->first();

        if ($workspace === null) {
            abort(404, 'Workspace not found.');
        }

        return $workspace;
    }

    public function create(User $user, string $name, string $storeMode): Tenant
    {
        abort_unless(array_key_exists($storeMode, StoreArchetypes::presets()), 422);

        $root = $this->rootForUser($user);

        return DB::transaction(function () use ($root, $name, $storeMode): Tenant {
            $workspace = Tenant::create([
                'uuid' => (string) Str::uuid(),
                'owner_tenant_id' => $root->id,
                'name' => $name,
                'slug' => Str::slug($name).'-'.Str::lower(Str::random(8)),
                'status' => 'active',
                'store_mode' => $storeMode,
            ]);

            app(TenantContext::class)->run((int) $workspace->id, function () use ($workspace, $name, $storeMode): void {
                Store::create([
                    'tenant_id' => $workspace->id,
                    'store_uuid' => (string) Str::uuid(),
                    'name' => $name,
                    'tax_regime' => 'NON_VAT',
                    'vat_registered' => false,
                ]);
                StoreSetting::create([
                    'tenant_id' => $workspace->id,
                    'store_name' => $name,
                    'store_mode' => $storeMode,
                    'enabled_modules' => StoreArchetypes::modulesForPreset($storeMode),
                ]);
            });

            return $workspace;
        });
    }
}
