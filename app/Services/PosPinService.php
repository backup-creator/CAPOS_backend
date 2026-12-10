<?php

namespace App\Services;

use App\Models\User;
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
        return User::query()
            ->where('is_active', true)
            ->whereNotNull('pos_pin_hash')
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
}
