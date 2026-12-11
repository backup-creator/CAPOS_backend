<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Models\Scopes\TenantScope;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\TenantAuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class PlatformAdminController extends Controller
{
    public function tenants(): Response
    {
        return Inertia::render('saas/PlatformAdmin');
    }

    public function index(EntitlementService $entitlements): Response
    {
        $tenants = Tenant::query()->with(['subscriptions.plan'])->latest()->paginate(25);
        $tenants->getCollection()->transform(function (Tenant $tenant) use ($entitlements): Tenant {
            $tenant->setAttribute('usage_summary', $entitlements->usage($tenant));

            return $tenant;
        });

        $activeSubscriptions = Subscription::withoutGlobalScope(TenantScope::class)
            ->where('status', 'active')
            ->with('plan')
            ->get();

        return Inertia::render('saas/PlatformAdmin', [
            'tenants' => $tenants,
            'plans' => Plan::query()->orderBy('monthly_price')->get(),
            'metrics' => [
                'active_tenants' => Tenant::query()->where('status', 'active')->count(),
                'monthly_recurring_revenue' => (float) $activeSubscriptions->sum(fn (Subscription $subscription): float => (float) (
                    $subscription->billing_cycle === 'annual'
                        ? $subscription->plan->annual_price / 12
                        : $subscription->plan->monthly_price
                )),
                'storage_bytes' => (int) Tenant::query()->sum('storage_used_bytes'),
                'api_calls_today' => DB::table('api_usage_logs')->where('created_at', '>=', today())->count(),
            ],
        ]);
    }

    public function updatePlan(Request $request, Plan $plan): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'monthly_price' => ['required', 'numeric', 'min:0'],
            'annual_price' => ['required', 'numeric', 'min:0'],
            'max_users' => ['nullable', 'integer', 'min:1'],
            'max_records_per_month' => ['required', 'integer', 'min:0'],
            'max_storage_mb' => ['required', 'integer', 'min:1'],
            'max_api_calls_per_day' => ['required', 'integer', 'min:0'],
            'reports_level' => ['required', 'in:basic,full'],
            'support_tier' => ['required', 'string', 'max:100'],
            'uptime_sla' => ['required', 'string', 'max:100'],
        ]);
        $plan->update([
            ...$data,
            'limits_json' => collect($data)->only([
                'max_users', 'max_records_per_month', 'max_storage_mb', 'max_api_calls_per_day',
                'reports_level', 'support_tier', 'uptime_sla',
            ])->all(),
        ]);

        return back()->with('success', 'Plan entitlements saved.');
    }

    public function toggleTenant(Request $request, Tenant $tenant, TenantAuditLogger $audit): RedirectResponse
    {
        $status = $tenant->status === 'active' ? 'suspended' : 'active';
        DB::transaction(function () use ($audit, $request, $status, $tenant): void {
            $tenant->update([
                'status' => $status,
                'deletion_requested_at' => $status === 'active' ? null : $tenant->deletion_requested_at,
            ]);

            if ($status === 'suspended') {
                User::withoutGlobalScopes([TenantScope::class])
                    ->where('tenant_id', $tenant->id)
                    ->get()
                    ->each(fn (User $user) => $user->tokens()->delete());
            }

            $audit->record('tenant.status_changed', $tenant->id, $request->user()->id, ['status' => $status], $request);
        });

        return back()->with('success', "Workspace status changed to {$status}.");
    }
}
