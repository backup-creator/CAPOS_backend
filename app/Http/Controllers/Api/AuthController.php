<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Scopes\TenantScope;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        $user = User::withoutGlobalScope(TenantScope::class)->where('email', $credentials['email'])->first();

        if (! $user || ! $user->is_active || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => ['The provided credentials are invalid.']]);
        }
        $tenant = $user->tenant_id ? Tenant::query()->find($user->tenant_id) : null;
        if (! $tenant || $tenant->status !== 'active') {
            throw ValidationException::withMessages(['email' => ['The provided credentials are invalid.']]);
        }

        $token = $user->createToken($credentials['device_name'] ?? 'offline-pos')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->only(['id', 'name', 'email', 'role']),
            'store_settings' => $this->settingsPayload(
                app(TenantContext::class)->run((int) $tenant->id, fn (): ?StoreSetting => StoreSetting::query()->first()),
            ),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out.']);
    }

    private function settingsPayload(?StoreSetting $settings): ?array
    {
        if (! $settings) {
            return null;
        }

        $data = $settings->toArray();
        $payments = $data['payment_config'] ?? [];

        foreach (['gcash_qr_path', 'maya_qr_path', 'bank_transfer_qr_path'] as $key) {
            if (! empty($payments[$key])) {
                $payments[str_replace('_path', '_url', $key)] = Storage::disk('public')->url($payments[$key]);
            }
        }

        $data['payment_config'] = $payments;

        return $data;
    }
}
