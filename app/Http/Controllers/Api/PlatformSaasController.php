<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\TenantApiUsageDaily;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\TenantAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PlatformSaasController extends Controller
{
    public function tenants(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === 'platform_admin', 403);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'plan_code' => ['nullable', Rule::in(array_keys(config('capos_plans', [])))],
            'status' => ['nullable', Rule::in(['active', 'suspended'])],
        ]);

        $tenants = Tenant::query()
            ->when($filters['search'] ?? null, fn ($query, $search) => $query->where(
                fn ($q) => $q->where('name', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%"),
            ))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['plan_code'] ?? null, function ($query, $planCode): void {
                $query->where(function ($tenantQuery) use ($planCode): void {
                    $tenantQuery->whereIn(
                        'id',
                        TenantSubscription::query()
                            ->where('plan_code', $planCode)
                            ->select('tenant_id'),
                    );
                    if ($planCode === 'starter_free') {
                        $tenantQuery->orWhereNotIn(
                            'id',
                            TenantSubscription::query()->select('tenant_id'),
                        );
                    }
                });
            })
            ->paginate(25);

        $items = collect($tenants->items())->map(function (Tenant $tenant): array {
            $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->first();
            $planCode = $subscription?->plan_code ?? 'starter_free';
            $plan = config("capos_plans.{$planCode}", config('capos_plans.starter_free'));
            $usage = TenantApiUsageDaily::query()
                ->where('tenant_id', $tenant->id)
                ->whereDate('usage_date', today())
                ->value('request_count') ?? 0;
            $monthlyPrice = $subscription?->status === 'active'
                ? ($subscription->billing_cycle === 'annual'
                    ? (int) round($plan['annual_price_centavos'] / 12)
                    : (int) $plan['monthly_price_centavos'])
                : 0;

            return [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'status' => $tenant->status,
                'plan_code' => $planCode,
                'subscription_status' => $subscription?->status,
                'store_count' => Store::query()->where('tenant_id', $tenant->id)->count(),
                'user_count' => User::query()->where('tenant_id', $tenant->id)->count(),
                'active_sku_count' => Product::query()->where('tenant_id', $tenant->id)->where('is_active', true)->count(),
                'api_calls_today' => (int) $usage,
                'mrr_centavos' => $monthlyPrice,
            ];
        })->values();
        $activeSubscriptions = TenantSubscription::query()
            ->where('status', 'active')
            ->get(['plan_code', 'billing_cycle']);
        $mrrCentavos = $activeSubscriptions->sum(function (TenantSubscription $subscription): int {
            $plan = config("capos_plans.{$subscription->plan_code}", config('capos_plans.starter_free'));

            return $subscription->billing_cycle === 'annual'
                ? (int) round($plan['annual_price_centavos'] / 12)
                : (int) $plan['monthly_price_centavos'];
        });

        return response()->json([
            'data' => $items,
            'summary' => [
                'total_tenants' => Tenant::query()->count(),
                'active_tenants' => Tenant::query()->where('status', 'active')->count(),
                'suspended_tenants' => Tenant::query()->where('status', 'suspended')->count(),
                'mrr_centavos' => $mrrCentavos,
            ],
            'meta' => [
                'current_page' => $tenants->currentPage(),
                'per_page' => $tenants->perPage(),
                'total' => $tenants->total(),
            ],
        ]);
    }

    public function status(Request $request, Tenant $tenant, TenantAuditLogger $audit): JsonResponse
    {
        abort_unless($request->user()->role === 'platform_admin', 403);
        $data = $request->validate([
            'status' => ['required', 'in:active,suspended'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        DB::transaction(function () use ($audit, $data, $request, $tenant): void {
            $tenant->update([
                'status' => $data['status'],
                'suspended_at' => $data['status'] === 'suspended' ? now() : null,
                'suspension_reason' => $data['status'] === 'suspended' ? $data['reason'] : null,
            ]);
            $audit->record(
                'tenant.status_changed',
                $tenant->id,
                $request->user()->id,
                ['status' => $data['status'], 'reason' => $data['reason']],
                $request,
            );
        });

        return response()->json(['tenant' => $tenant->fresh()]);
    }

    public function plan(Request $request, Tenant $tenant, TenantAuditLogger $audit): JsonResponse
    {
        abort_unless($request->user()->role === 'platform_admin', 403);
        $data = $request->validate([
            'plan_code' => ['required', 'in:starter_free,cloud_standard,cloud_premium'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $subscription = DB::transaction(function () use ($audit, $data, $request, $tenant): TenantSubscription {
            $subscription = TenantSubscription::query()->updateOrCreate(
                ['tenant_id' => $tenant->id],
                [
                    'plan_code' => $data['plan_code'],
                    'status' => 'active',
                    'current_period_start' => now(),
                    'current_period_end' => now()->addMonth(),
                    'cancel_at_period_end' => false,
                ],
            );
            $audit->record(
                'tenant.plan_changed',
                $tenant->id,
                $request->user()->id,
                ['plan_code' => $data['plan_code'], 'reason' => $data['reason']],
                $request,
            );

            return $subscription;
        });

        return response()->json(['subscription' => $subscription]);
    }
}
