<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillingInvoice;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\SaaS\PlanEntitlementService;
use App\Services\TenantProvisioner;
use App\Services\TenantWorkspaceService;
use App\Support\StoreArchetypes;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SaasTenantController extends Controller
{
    public function plans(): JsonResponse
    {
        $plans = collect(config('capos_plans', []))->map(
            fn (array $plan, string $code): array => ['code' => $code, ...$plan],
        )->values();

        return response()->json(['plans' => $plans]);
    }

    public function register(
        Request $request,
        TenantContext $tenantContext,
        TenantProvisioner $provisioner,
    ): JsonResponse {
        $data = $request->validate([
            'organization_name' => ['required', 'string', 'max:255'],
            'store_name' => ['nullable', 'string', 'max:255'],
            'owner_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'plan_code' => ['nullable', Rule::in(['starter_free', 'cloud_standard', 'cloud_premium'])],
        ]);
        $planCode = $data['plan_code'] ?? 'starter_free';

        $result = DB::transaction(function () use ($data, $planCode, $tenantContext, $provisioner): array {
            $tenant = Tenant::create([
                'uuid' => (string) Str::uuid(),
                'name' => $data['organization_name'],
                'slug' => Str::slug($data['organization_name']).'-'.Str::lower(Str::random(8)),
                'status' => 'active',
                'store_mode' => 'retail',
            ]);

            return $tenantContext->run((int) $tenant->id, function () use (
                $data,
                $planCode,
                $tenant,
                $provisioner,
            ): array {
                $storeMode = 'retail';
                $store = $provisioner->provisionPrimaryStore(
                    $tenant,
                    $data['store_name'] ?? $data['organization_name'],
                    $storeMode,
                    StoreArchetypes::modulesForPreset($storeMode),
                );
                $user = User::create([
                    'tenant_id' => $tenant->id,
                    'name' => $data['owner_name'],
                    'email' => $data['email'],
                    'password' => Hash::make($data['password']),
                    'role' => 'tenant_admin',
                    'is_active' => true,
                ]);
                $trialDays = (int) config("capos_plans.{$planCode}.trial_days", 0);
                $subscription = TenantSubscription::create([
                    'tenant_id' => $tenant->id,
                    'plan_code' => $planCode,
                    'billing_cycle' => 'monthly',
                    'status' => $trialDays > 0 ? 'trialing' : 'active',
                    'trial_ends_at' => $trialDays > 0 ? now()->addDays($trialDays) : null,
                    'current_period_start' => now(),
                    'current_period_end' => now()->addMonth(),
                ]);

                return [$tenant, $store, $user, $subscription];
            });
        });

        [$tenant, $store, $user, $subscription] = $result;
        $token = $user->createToken('tenant-registration')->plainTextToken;

        return response()->json([
            'token' => $token,
            'tenant' => $tenant->only(['id', 'uuid', 'name', 'slug', 'status']),
            'store_uuid' => $store->store_uuid,
            'user' => $user->only(['id', 'name', 'email', 'role']),
            'subscription' => $subscription->only([
                'plan_code', 'billing_cycle', 'status', 'trial_ends_at',
                'current_period_start', 'current_period_end',
            ]),
        ], 201);
    }

    public function usage(
        Request $request,
        PlanEntitlementService $entitlements,
        TenantWorkspaceService $workspaces,
    ): JsonResponse {
        $tenant = $workspaces->rootForUser($request->user());
        $subscription = $entitlements->subscription($tenant);
        $plan = $entitlements->plan($tenant);
        $limits = $plan['limits'];
        $limits['max_stores'] = $entitlements->effectiveLimit($tenant, 'max_stores');

        return response()->json([
            'plan' => $plan,
            'subscription' => $subscription?->only([
                'plan_code', 'billing_cycle', 'status', 'trial_ends_at',
                'current_period_start', 'current_period_end', 'grace_period_ends_at',
                'cancel_at_period_end', 'cancelled_at',
            ]),
            'usage' => $entitlements->usage($tenant),
            'limits' => $limits,
            'features' => $plan['features'],
            'invoices' => BillingInvoice::query()
                ->where('tenant_id', $tenant->id)
                ->latest('issued_at')
                ->limit(20)
                ->get(),
        ]);
    }

    public function createStore(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'tenant_admin', 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        $store = Store::create([
            'tenant_id' => $tenant->id,
            'store_uuid' => (string) Str::uuid(),
            'name' => $data['name'],
            'tax_regime' => 'NON_VAT',
        ]);

        return response()->json(['store' => $store], 201);
    }
}
