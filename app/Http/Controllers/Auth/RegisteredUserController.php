<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantAuditLogger;
use App\Support\StoreArchetypes;
use App\Support\TenantContext;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * Show the registration page.
     */
    public function create(Request $request): Response
    {
        $presets = StoreArchetypes::presets();
        $plans = Plan::query()->where('is_active', true)->orderBy('monthly_price')->get([
            'slug', 'name', 'monthly_price', 'annual_price', 'max_users', 'max_records_per_month',
            'max_storage_mb', 'max_api_calls_per_day', 'reports_level',
            'limits_json',
        ]);
        $plans->each(fn (Plan $plan) => $plan->setAttribute(
            'available_modules',
            StoreArchetypes::availableModulesForPlan($plan),
        ));

        $requestedPlan = $request->query('plan', 'free');
        $selectedPlan = is_string($requestedPlan)
            ? $plans->firstWhere('slug', $requestedPlan)
            : null;
        $selectedPlan ??= $plans->first();

        $requestedBusinessType = $request->query('business_type', 'retail');
        $selectedBusinessType = is_string($requestedBusinessType) && array_key_exists($requestedBusinessType, $presets)
            ? $requestedBusinessType
            : 'retail';
        if ($selectedPlan && array_diff(
            StoreArchetypes::modulesForPreset($selectedBusinessType),
            $selectedPlan->available_modules,
        )) {
            $selectedBusinessType = 'retail';
        }

        return Inertia::render('auth/Register', [
            'plans' => $plans,
            'selectedPlan' => $selectedPlan?->slug ?? 'free',
            'selectedBusinessType' => $selectedBusinessType,
            'presets' => $presets,
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'store_name' => ['required', 'string', 'max:255'],
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:'.User::class,
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'plan' => ['required', 'exists:plans,slug'],
            'store_mode' => ['nullable', Rule::in(array_keys(StoreArchetypes::presets()))],
            'website' => ['nullable', 'max:0'],
        ]);

        $plan = Plan::query()->where('slug', $request->string('plan'))->where('is_active', true)->firstOrFail();
        $storeMode = $request->input('store_mode') ?: 'retail';
        $enabledModules = StoreArchetypes::modulesForPreset($storeMode);
        $unavailableModules = array_diff($enabledModules, StoreArchetypes::availableModulesForPlan($plan));
        if ($unavailableModules !== []) {
            throw ValidationException::withMessages([
                'store_mode' => ['This business preset requires a higher plan. Choose another preset or upgrade your plan.'],
            ]);
        }

        $result = DB::transaction(function () use ($request, $plan, $storeMode, $enabledModules): array {
            $tenant = Tenant::create([
                'uuid' => (string) Str::uuid(),
                'name' => $request->string('store_name')->trim()->value(),
                'slug' => Str::slug($request->string('store_name')->value()).'-'.Str::lower(Str::random(8)),
                'status' => 'active',
                'store_mode' => $storeMode,
            ]);

            return app(TenantContext::class)->run((int) $tenant->id, function () use ($request, $plan, $tenant, $storeMode, $enabledModules): array {
                $user = User::create([
                    'tenant_id' => $tenant->id,
                    'name' => $request->string('name')->trim()->value(),
                    'email' => $request->string('email')->lower()->value(),
                    'password' => Hash::make($request->password),
                    'role' => 'tenant_admin',
                    'is_active' => true,
                ]);

                StoreSetting::create([
                    'store_name' => $tenant->name,
                    'store_mode' => $storeMode,
                    'enabled_modules' => $enabledModules,
                    'receipt_footer' => 'THIS IS NOT AN OFFICIAL RECEIPT / SALES INVOICE - FOR INTERNAL USE ONLY',
                    'payment_config' => [
                        'cash' => ['enabled' => true],
                        'gcash' => ['enabled' => true],
                        'maya' => ['enabled' => false],
                        'bank_transfer' => ['enabled' => false],
                    ],
                ]);

                $isTrial = $plan->trial_days > 0;
                $subscription = Subscription::create([
                    'tenant_id' => $tenant->id,
                    'plan_id' => $plan->id,
                    'billing_cycle' => 'monthly',
                    'status' => $isTrial ? 'trialing' : 'active',
                    'current_period_start' => now(),
                    'current_period_end' => now()->addMonth(),
                    'trial_ends_at' => $isTrial ? now()->addDays($plan->trial_days) : null,
                ]);
                Invoice::create([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $tenant->id,
                    'subscription_id' => $subscription->id,
                    'plan_id' => $plan->id,
                    'amount' => 0,
                    'billing_cycle' => 'monthly',
                    'status' => 'simulated',
                    'description' => $isTrial ? $plan->name.' trial — no payment collected' : 'Free plan — no payment due',
                    'period_start' => now(),
                    'period_end' => now()->addMonth(),
                ]);

                return compact('user', 'tenant', 'subscription');
            });
        });
        $user = $result['user'];

        event(new Registered($user));

        Auth::login($user);

        app(TenantAuditLogger::class)->record(
            'tenant.registered',
            $result['tenant']->id,
            $user->id,
            ['plan' => $plan->slug],
            $request,
        );

        return to_route('dashboard');
    }
}
