<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\SaaS\PlanEntitlementService;
use App\Services\StoreAccessService;
use App\Support\MobileApiPayload;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class MobileAuthController extends Controller
{
    public function login(
        Request $request,
        EntitlementService $entitlements,
        PlanEntitlementService $plans,
        MobileApiPayload $payloads,
        StoreAccessService $storeAccess,
        TenantContext $tenantContext,
    ): JsonResponse {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:255'],
        ]);

        $user = User::withoutGlobalScope(TenantScope::class)
            ->where('email', $data['email'])
            ->first();

        if (! $user || ! $user->is_active || $user->role === 'platform_admin'
            || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => ['The provided credentials are invalid.']]);
        }

        $tenant = $user->tenant_id ? Tenant::query()->find($user->tenant_id) : null;
        if (! $tenant || $tenant->status !== 'active') {
            throw ValidationException::withMessages(['email' => ['The provided credentials are invalid.']]);
        }

        $user->tokens()->where('name', $data['device_name'])->delete();
        $token = $user->createToken($data['device_name'])->plainTextToken;
        $identity = $tenantContext->run(
            (int) $tenant->id,
            fn (): array => $payloads->identity($user, $tenant, $entitlements, $plans, $storeAccess),
        );

        return response()->json(['token' => $token, ...$identity]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out.']);
    }

    public function me(
        Request $request,
        EntitlementService $entitlements,
        PlanEntitlementService $plans,
        MobileApiPayload $payloads,
        StoreAccessService $storeAccess,
        TenantContext $tenantContext,
    ): JsonResponse {
        $user = $request->user();
        $tenant = Tenant::query()->findOrFail($user->tenant_id);
        $identity = $tenantContext->run(
            (int) $tenant->id,
            fn (): array => $payloads->identity($user, $tenant, $entitlements, $plans, $storeAccess),
        );

        return response()->json($identity);
    }
}
