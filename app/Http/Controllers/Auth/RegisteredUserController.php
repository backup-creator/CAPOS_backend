<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantSubscription;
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
        $saasPlans = collect(config('capos_plans', []))->map(
            fn (array $plan, string $code): array => ['code' => $code, ...$plan],
        )->values();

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
        $requestedPlanCode = $request->query('plan_code');
        $selectedPlanCode = is_string($requestedPlanCode) && $saasPlans->contains('code', $requestedPlanCode)
            ? $requestedPlanCode
            : match ($selectedPlan?->slug) {
                'premium' => 'cloud_premium',
                'standard' => 'cloud_standard',
                default => 'starter_free',
            };

        return Inertia::render('auth/Register', [
            'plans' => $plans,
            'saasPlans' => $saasPlans,
            'selectedPlan' => $selectedPlan?->slug ?? 'free',
            'selectedPlanCode' => $selectedPlanCode,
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
        $data = $request->validate([
            'organization_name' => ['nullable', Rule::requiredIf($request->filled('plan_code')), 'string', 'max:255'],
            'store_name' => ['required', 'string', 'max:255'],
            'owner_name' => ['nullable', 'string', 'max:255', 'required_without:name'],
            'name' => ['nullable', 'string', 'max:255', 'required_without:owner_name'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'plan_code' => ['nullable', 'required_without:plan', Rule::in(array_keys(config('capos_plans', [])))],
            'plan' => ['nullable', 'required_without:plan_code', 'exists:plans,slug'],
            'store_mode' => ['nullable', Rule::in(array_keys(StoreArchetypes::presets()))],
            'website' => ['nullable', 'max:0'],
            'terms_accepted' => ['required', 'accepted'],
        ]);

        $planCode = $data['plan_code'] ?? match ($data['plan']) {
            'premium' => 'cloud_premium',
            'standard' => 'cloud_standard',
            default => 'starter_free',
        };
        $planSlug = match ($planCode) {
            'cloud_premium' => 'premium',
            'cloud_standard' => 'standard',
            default => 'free',
        };
        $organizationName = trim($data['organization_name'] ?? $data['store_name']);
        $storeName = trim($data['store_name']);
        $ownerName = trim($data['owner_name'] ?? $data['name']);
        $plan = Plan::query()->where('slug', $planSlug)->where('is_active', true)->firstOrFail();
        $trialDays = (int) config("capos_plans.{$planCode}.trial_days", $plan->trial_days);
        $storeMode = $request->input('store_mode') ?: 'retail';
        $enabledModules = StoreArchetypes::modulesForPreset($storeMode);
        $unavailableModules = array_diff($enabledModules, StoreArchetypes::availableModulesForPlan($plan));
        if ($unavailableModules !== []) {
            throw ValidationException::withMessages([
                'store_mode' => ['This business preset requires a higher plan. Choose another preset or upgrade your plan.'],
            ]);
        }

        $result = DB::transaction(function () use (
            $request,
            $plan,
            $planCode,
            $trialDays,
            $organizationName,
            $storeName,
            $ownerName,
            $storeMode,
            $enabledModules,
        ): array {
            $tenant = Tenant::create([
                'uuid' => (string) Str::uuid(),
                'name' => $organizationName,
                'slug' => Str::slug($organizationName).'-'.Str::lower(Str::random(8)),
                'status' => 'active',
                'store_mode' => $storeMode,
            ]);

            return app(TenantContext::class)->run((int) $tenant->id, function () use (
                $request,
                $plan,
                $planCode,
                $trialDays,
                $storeName,
                $ownerName,
                $tenant,
                $storeMode,
                $enabledModules,
            ): array {
                Store::create([
                    'tenant_id' => $tenant->id,
                    'store_uuid' => (string) Str::uuid(),
                    'name' => $storeName,
                    'tax_regime' => 'NON_VAT',
                ]);
                $user = User::create([
                    'tenant_id' => $tenant->id,
                    'name' => $ownerName,
                    'email' => $request->string('email')->lower()->value(),
                    'password' => Hash::make($request->password),
                    'role' => 'tenant_admin',
                    'is_active' => true,
                ]);

                StoreSetting::create([
                    'store_name' => $storeName,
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

                $isTrial = $trialDays > 0;
                $subscription = Subscription::create([
                    'tenant_id' => $tenant->id,
                    'plan_id' => $plan->id,
                    'billing_cycle' => 'monthly',
                    'status' => $isTrial ? 'trialing' : 'active',
                    'current_period_start' => now(),
                    'current_period_end' => now()->addMonth(),
                    'trial_ends_at' => $isTrial ? now()->addDays($trialDays) : null,
                ]);
                TenantSubscription::create([
                    'tenant_id' => $tenant->id,
                    'plan_code' => $planCode,
                    'billing_cycle' => 'monthly',
                    'status' => $isTrial ? 'trialing' : 'active',
                    'trial_ends_at' => $isTrial ? now()->addDays($trialDays) : null,
                    'current_period_start' => now(),
                    'current_period_end' => now()->addMonth(),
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
            ['plan' => $planCode, 'terms_accepted' => true],
            $request,
        );

        return to_route('dashboard');
    }
}
