<?php

namespace App\Services;

use App\Models\Store;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class StoreAccessService
{
    public function storesFor(User $user): Builder
    {
        $stores = Store::query()->where('tenant_id', $user->tenant_id);

        if ($user->role !== 'tenant_admin') {
            $stores->whereHas('users', fn (Builder $query) => $query->whereKey($user->id));
        }

        return $stores;
    }

    public function resolve(User $user, ?string $storeUuid = null): Store
    {
        $authorizedStores = $this->storesFor($user)->orderBy('id');

        if ($storeUuid !== null) {
            $store = (clone $authorizedStores)->where('store_uuid', $storeUuid)->first();
            if ($store === null) {
                throw ValidationException::withMessages([
                    'store_uuid' => ['The selected store is invalid or you do not have access to it.'],
                ]);
            }

            return $store;
        }

        $storeCount = (clone $authorizedStores)->count();
        if ($storeCount === 1) {
            return $authorizedStores->firstOrFail();
        }

        if ($storeCount > 1) {
            throw ValidationException::withMessages([
                'store_uuid' => ['Select a store because your account has access to multiple stores.'],
            ]);
        }

        abort(404, 'Store not found.');
    }
}
