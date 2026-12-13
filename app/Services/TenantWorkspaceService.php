<?php

namespace App\Services;

use App\Models\Tenant;
use App\Models\User;
use App\Services\SaaS\PlanEntitlementService;
use App\Support\StoreArchetypes;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TenantWorkspaceService
{
    public function __construct(
        private readonly PlanEntitlementService $entitlements,
        private readonly TenantProvisioner $provisioner,
    ) {}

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
        $availableModules = $this->entitlements->plan($root)['limits']['modules'] ?? [];
        if (array_diff(StoreArchetypes::modulesForPreset($storeMode), $availableModules)) {
            throw ValidationException::withMessages([
                'store_mode' => ['This business preset requires a higher plan. Choose another preset or upgrade your plan.'],
            ]);
        }

        return DB::transaction(function () use ($root, $name, $storeMode): Tenant {
            $workspace = Tenant::create([
                'uuid' => (string) Str::uuid(),
                'owner_tenant_id' => $root->id,
                'name' => $name,
                'slug' => Str::slug($name).'-'.Str::lower(Str::random(8)),
                'status' => 'active',
                'store_mode' => $storeMode,
            ]);

            $this->provisioner->provisionPrimaryStore(
                $workspace,
                $name,
                $storeMode,
                StoreArchetypes::modulesForPreset($storeMode),
            );

            return $workspace;
        });
    }
}
