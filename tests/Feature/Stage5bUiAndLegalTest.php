<?php

use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Support\TenantContext;
use Inertia\Testing\AssertableInertia as Assert;

it('renders registration and legal pages with configured plan values', function () {
    $standardPlan = config('capos_plans.cloud_standard');
    $premiumPlan = config('capos_plans.cloud_premium');

    $this->get('/register')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/Register')
            ->where('saasPlans.1.code', 'cloud_standard')
            ->where('saasPlans.1.monthly_price_centavos', $standardPlan['monthly_price_centavos'])
            ->where('saasPlans.1.trial_days', $standardPlan['trial_days']));

    $this->get('/legal/terms')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('legal/Terms')
            ->where('plans.2.code', 'cloud_premium')
            ->where('plans.2.annual_price_centavos', $premiumPlan['annual_price_centavos'])
            ->where('plans.2.sla_target', $premiumPlan['sla_target']));

    $this->get('/legal/privacy')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('legal/Privacy'));
});

it('renders billing for a tenant administrator and redirects guests to login', function () {
    $this->get('/billing')->assertRedirect(route('login', absolute: false));

    $registration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Browser Billing Tenant',
        'store_name' => 'Main Store',
        'owner_name' => 'Billing Owner',
        'email' => 'browser-billing@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
        'plan_code' => 'starter_free',
    ])->assertCreated();
    $admin = User::withoutGlobalScopes()->findOrFail($registration->json('user.id'));
    $admin->markEmailAsVerified();
    $tenantUser = app(TenantContext::class)->run($admin->tenant_id, fn () => User::withoutGlobalScopes()->create([
        'tenant_id' => $admin->tenant_id,
        'name' => 'Billing Staff',
        'email' => 'browser-billing-staff@example.test',
        'password' => 'StrongPassword123!',
        'role' => 'tenant_user',
        'is_active' => true,
    ]));
    $tenantUser->markEmailAsVerified();

    $this->actingAs($admin)->get('/billing')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('saas/Billing')
            ->where('tenant.name', 'Browser Billing Tenant')
            ->has('sandboxEnabled'));
    $this->actingAs($tenantUser)->get('/billing')->assertForbidden();

    $this->actingAs($admin, 'web')
        ->withHeader('Origin', 'http://localhost')
        ->getJson('/api/v1/tenant/usage')
        ->assertOk();
});

it('shows the platform console only to platform administrators', function () {
    $initialTenantCount = Tenant::query()->count();
    $initialActiveTenantCount = Tenant::query()->where('status', 'active')->count();
    $registration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Platform Access Tenant',
        'owner_name' => 'Tenant Owner',
        'email' => 'platform-access@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
    ])->assertCreated();
    $tenantAdmin = User::withoutGlobalScopes()->findOrFail($registration->json('user.id'));
    $tenantUser = app(TenantContext::class)->run($tenantAdmin->tenant_id, fn () => User::withoutGlobalScopes()->create([
        'tenant_id' => $tenantAdmin->tenant_id,
        'name' => 'Tenant Staff',
        'email' => 'platform-access-staff@example.test',
        'password' => 'StrongPassword123!',
        'role' => 'tenant_user',
        'is_active' => true,
    ]));
    $platformAdmin = User::factory()->create([
        'tenant_id' => null,
        'role' => 'platform_admin',
        'is_active' => true,
    ]);

    $this->get('/platform/tenants')->assertRedirect(route('login', absolute: false));
    $this->actingAs($tenantAdmin)->get('/platform/tenants')->assertForbidden();
    $this->actingAs($tenantUser)->get('/platform/tenants')->assertForbidden();
    $this->actingAs($platformAdmin)->get('/platform/tenants')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('saas/PlatformAdmin'));
    $this->actingAs($platformAdmin, 'web')
        ->withHeader('Origin', 'http://localhost')
        ->getJson('/api/v1/platform/tenants')
        ->assertOk()
        ->assertJsonPath('summary.total_tenants', $initialTenantCount + 1)
        ->assertJsonPath('summary.active_tenants', $initialActiveTenantCount + 1);
});

it('simulates payment outcomes through the server-signed webhook flow', function () {
    config([
        'capos.payment_mode' => 'sandbox_simulated',
        'capos.payment_webhook_secret' => 'stage-five-b-browser-test-secret',
    ]);
    $registration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Sandbox UI Tenant',
        'owner_name' => 'Sandbox Owner',
        'email' => 'sandbox-ui@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
    ])->assertCreated();
    $admin = User::withoutGlobalScopes()->findOrFail($registration->json('user.id'));

    $checkout = $this->actingAs($admin, 'web')
        ->withHeader('Origin', 'http://localhost')
        ->postJson('/api/v1/billing/checkout', [
            'plan_code' => 'cloud_standard',
            'billing_cycle' => 'monthly',
        ])->assertCreated();
    $invoice = $checkout->json('invoice');

    $this->actingAs($admin, 'web')->withHeader('Origin', 'http://localhost')->postJson('/api/v1/billing/checkout/simulate', [
        'invoice_id' => $invoice['id'],
        'outcome' => 'succeeded',
    ])->assertOk()
        ->assertJsonPath('invoice.status', 'paid')
        ->assertJsonPath('subscription.plan_code', 'cloud_standard')
        ->assertJsonPath('subscription.status', 'active');

    $this->assertDatabaseHas('billing_payments', [
        'invoice_id' => $invoice['id'],
        'status' => 'succeeded',
    ]);

    $failedCheckout = $this->actingAs($admin, 'web')->withHeader('Origin', 'http://localhost')->postJson('/api/v1/billing/checkout', [
        'plan_code' => 'cloud_premium',
        'billing_cycle' => 'monthly',
    ])->assertCreated();
    $failedInvoice = $failedCheckout->json('invoice');

    $this->actingAs($admin, 'web')->withHeader('Origin', 'http://localhost')->postJson('/api/v1/billing/checkout/simulate', [
        'invoice_id' => $failedInvoice['id'],
        'outcome' => 'failed',
    ])->assertOk()
        ->assertJsonPath('invoice.status', 'failed')
        ->assertJsonPath('subscription.status', 'past_due');

    expect(TenantSubscription::query()->where('tenant_id', $admin->tenant_id)->firstOrFail()->grace_period_ends_at)
        ->toBeGreaterThan(now());
});
