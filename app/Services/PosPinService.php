<?php

namespace App\Services;

use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;

class PosPinService
{
    public function setPin(User $user, ?string $pin): void
    {
        if ($pin === null) {
            $user->forceFill([
                'pos_pin_hash' => null,
                'pos_pin_salt' => null,
                'pos_pin_offline_hash' => null,
            ])->save();

            return;
        }

        $user->forceFill($this->pinAttributesFor($pin))->save();
    }

    public function isManagerPinAssignedToAnotherActiveUser(
        string $pin,
        int $tenantId,
        ?int $userId = null,
    ): bool {
        return $this->isAssignedToAnotherActiveUser($pin, $tenantId, $userId, 'pin_hash');
    }

    public function isPosPinAssignedToAnotherActiveUser(
        string $pin,
        int $tenantId,
        ?int $userId = null,
    ): bool {
        return $this->isAssignedToAnotherActiveUser($pin, $tenantId, $userId, 'pos_pin_hash');
    }

    public function pinAttributesFor(string $pin): array
    {
        $salt = bin2hex(random_bytes(16));

        return [
            'pos_pin_hash' => Hash::make($pin),
            'pos_pin_salt' => $salt,
            'pos_pin_offline_hash' => hash('sha256', $salt.':'.$pin),
        ];
    }

    public function matchingUsers(string $pin, ?int $userId = null): Collection
    {
        $tenantId = app(TenantContext::class)->id();
        $tenant = $tenantId === null ? null : Tenant::query()->find($tenantId);
        $ownerTenantId = $tenant?->owner_tenant_id;

        return User::withoutGlobalScope(TenantScope::class)
            ->where('is_active', true)
            ->whereNotNull('pos_pin_hash')
            ->when($tenantId !== null, function ($query) use ($tenantId, $ownerTenantId): void {
                $query->where(function ($tenantQuery) use ($tenantId, $ownerTenantId): void {
                    $tenantQuery->where('tenant_id', $tenantId);
                    if ($ownerTenantId !== null) {
                        $tenantQuery->orWhere(function ($ownerQuery) use ($ownerTenantId): void {
                            $ownerQuery->where('tenant_id', $ownerTenantId)
                                ->where('role', 'tenant_admin');
                        });
                    }
                });
            })
            ->when($userId !== null, fn ($query) => $query->whereKey($userId))
            ->orderBy('id')
            ->get()
            ->filter(fn (User $user): bool => Hash::check($pin, $user->pos_pin_hash))
            ->values();
    }

    public function verificationPayload(User $user, string $pin): array
    {
        if (! $user->pos_pin_salt || ! $user->pos_pin_offline_hash) {
            $salt = $user->pos_pin_salt ?: bin2hex(random_bytes(16));
            $user->forceFill([
                'pos_pin_salt' => $salt,
                'pos_pin_offline_hash' => hash('sha256', $salt.':'.$pin),
            ])->save();
        }

        return [
            'user' => $user->only(['id', 'name', 'role']),
            'offline_verifier' => [
                'salt' => $user->pos_pin_salt,
                'hash' => $user->pos_pin_offline_hash,
            ],
        ];
    }

    public function offlineVerifier(User $user): ?array
    {
        if (! $user->pos_pin_hash || ! $user->pos_pin_salt || ! $user->pos_pin_offline_hash) {
            return null;
        }

        return [
            'salt' => $user->pos_pin_salt,
            'hash' => $user->pos_pin_offline_hash,
        ];
    }

    private function isAssignedToAnotherActiveUser(
        string $pin,
        int $tenantId,
        ?int $userId,
        string $hashColumn,
    ): bool {
        return User::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereNotNull($hashColumn)
            ->when($userId !== null, fn ($query) => $query->where('id', '!=', $userId))
            ->get([$hashColumn])
            ->contains(fn (User $user): bool => Hash::check($pin, (string) $user->getAttribute($hashColumn)));
    }
}
