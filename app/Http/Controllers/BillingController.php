<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\EntitlementService;
use App\Services\TenantAuditLogger;
use App\Services\TenantWorkspaceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class BillingController extends Controller
{
    public function index(
        Request $request,
        TenantWorkspaceService $workspaces,
    ): Response {
        $tenant = $workspaces->rootForUser($request->user());

        return Inertia::render('saas/Billing', [
            'tenant' => $tenant->only(['name', 'status']),
            'sandboxEnabled' => config('capos.payment_mode') === 'sandbox_simulated',
        ]);
    }

    public function selectPlan(
        Request $request,
        EntitlementService $entitlements,
        TenantAuditLogger $audit,
        TenantWorkspaceService $workspaces,
    ): RedirectResponse {
        $data = $request->validate([
            'plan_code' => ['required', Rule::in(array_keys(config('capos_plans', [])))],
            'billing_cycle' => ['required', Rule::in(['monthly', 'annual'])],
            'simulate_result' => ['nullable', Rule::in(['success', 'failure'])],
        ]);
        $tenant = $workspaces->rootForUser($request->user());
        $planSlug = match ($data['plan_code']) {
            'starter_free' => 'free',
            'cloud_standard' => 'standard',
            'cloud_premium' => 'premium',
        };
        $plan = Plan::query()->where('slug', $planSlug)->where('is_active', true)->firstOrFail();
        $entitlements->assertPlanCanServeCurrentUsage($tenant, $plan);

        $subscription = $entitlements->subscriptionFor($tenant);
        $amount = (float) ($data['billing_cycle'] === 'annual' ? $plan->annual_price : $plan->monthly_price);
        $paymentFailed = $amount > 0 && ($data['simulate_result'] ?? 'success') === 'failure';
        $periodEnd = $data['billing_cycle'] === 'annual' ? now()->addYear() : now()->addMonth();

        DB::transaction(function () use ($subscription, $tenant, $plan, $data, $amount, $paymentFailed, $periodEnd): void {
            $attributes = [
                'plan_id' => $plan->id,
                'billing_cycle' => $data['billing_cycle'],
                'status' => $paymentFailed ? 'past_due' : 'active',
                'current_period_start' => now(),
                'current_period_end' => $periodEnd,
                'trial_ends_at' => null,
                'grace_ends_at' => $paymentFailed ? now()->addDays(7) : null,
                'cancel_at_period_end' => false,
                'canceled_at' => null,
            ];
            $subscription ??= new Subscription(['tenant_id' => $tenant->id]);
            $subscription->fill($attributes)->save();

            Invoice::create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $tenant->id,
                'subscription_id' => $subscription->id,
                'plan_id' => $plan->id,
                'amount' => $amount,
                'billing_cycle' => $data['billing_cycle'],
                'status' => $paymentFailed ? 'failed' : 'simulated',
                'description' => $plan->name.' plan — sandbox billing simulation',
                'period_start' => now(),
                'period_end' => $periodEnd,
            ]);
        });

        $audit->record(
            $paymentFailed ? 'subscription.payment_simulated_failure' : 'subscription.plan_selected',
            $tenant->id,
            $request->user()->id,
            ['plan_code' => $data['plan_code'], 'cycle' => $data['billing_cycle'], 'amount' => $amount],
            $request,
        );

        return back()->with('success', $paymentFailed
            ? 'Sandbox payment failed. Workspace access remains available during the seven-day grace period.'
            : 'Plan updated. No payment was collected; the invoice is marked as a sandbox simulation.');
    }

    public function cancel(
        Request $request,
        EntitlementService $entitlements,
        TenantAuditLogger $audit,
        TenantWorkspaceService $workspaces,
    ): RedirectResponse {
        $tenant = $workspaces->rootForUser($request->user());
        $subscription = $entitlements->subscriptionFor($tenant);
        abort_unless($subscription && $subscription->plan?->slug !== 'free', 422, 'The Free plan does not need cancellation.');

        $subscription->update(['cancel_at_period_end' => true]);
        $audit->record('subscription.cancel_scheduled', $tenant->id, $request->user()->id, [], $request);

        return back()->with('success', 'Cancellation is scheduled for the end of the current billing period.');
    }
}
