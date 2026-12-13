<?php

namespace App\Services;

use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class StoreAccessService
{
    private const ACTIVE_STORE_SESSION_KEY = 'active_store_uuid_';

    public function storesFor(User $user, bool $includeAccountWorkspaces = false): Builder
    {
        $tenantIds = [$user->tenant_id];
        if ($includeAccountWorkspaces && $user->role === 'tenant_admin') {
            $tenantIds = app(TenantWorkspaceService::class)
                ->workspacesFor($user)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();
        }

        $stores = Store::query()->whereIn('tenant_id', $tenantIds);

        if ($user->role !== 'tenant_admin') {
            $stores->whereHas('users', fn (Builder $query) => $query->whereKey($user->id));
        }

        return $stores;
    }

    public function resolve(User $user, ?string $storeUuid = null): Store
    {
        $authorizedStores = $this->storesFor($user)->orderBy('id');
        $selectedFromSession = $storeUuid === null;
        $storeUuid ??= $this->selectedStoreUuid($user);

        if ($storeUuid !== null) {
            $store = (clone $authorizedStores)->where('store_uuid', $storeUuid)->first();
            if ($store === null) {
                if ($selectedFromSession) {
                    $this->forgetSelectedStore($user);
                } else {
                    throw ValidationException::withMessages([
                        'store_uuid' => ['The selected store is invalid or you do not have access to it.'],
                    ]);
                }
            } else {
                $this->rememberSelectedStore($user, $store->store_uuid);

                return $store;
            }
        }

        $storeCount = (clone $authorizedStores)->count();
        if ($storeCount === 1) {
            $store = $authorizedStores->firstOrFail();
            $this->rememberSelectedStore($user, $store->store_uuid);

            return $store;
        }

        if ($storeCount > 1) {
            throw ValidationException::withMessages([
                'store_uuid' => ['Select a store because your account has access to multiple stores.'],
            ]);
        }

        abort(404, 'Store not found.');
    }

    public function selectedStoreUuid(User $user): ?string
    {
        $request = request();
        if (! $request->hasSession()) {
            return null;
        }

        $sessionKey = self::ACTIVE_STORE_SESSION_KEY.$user->getAuthIdentifier();
        $storeUuid = $request->session()->get($sessionKey);
        if (! is_string($storeUuid)) {
            return null;
        }

        if (! $this->storesFor($user)->where('store_uuid', $storeUuid)->exists()) {
            $request->session()->forget($sessionKey);

            return null;
        }

        return $storeUuid;
    }

    private function rememberSelectedStore(User $user, string $storeUuid): void
    {
        $request = request();
        if ($request->hasSession()) {
            $request->session()->put(
                self::ACTIVE_STORE_SESSION_KEY.$user->getAuthIdentifier(),
                $storeUuid,
            );
        }
    }

    private function forgetSelectedStore(User $user): void
    {
        $request = request();
        if ($request->hasSession()) {
            $request->session()->forget(self::ACTIVE_STORE_SESSION_KEY.$user->getAuthIdentifier());
        }
    }
}
