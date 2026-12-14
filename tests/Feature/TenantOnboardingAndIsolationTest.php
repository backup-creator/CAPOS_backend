<?php

use App\Models\BillingInvoice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\TenantApiUsageDaily;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

test('creates an isolated starter tenant with an active subscription and a version four store uuid', function () {
    $response = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Onboarding Starter',
        'owner_name' => 'Starter Owner',
        'email' => 'starter-owner@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
    ]);

    $response->assertCreated()
        ->assertJsonPath('subscription.plan_code', 'starter_free')
        ->assertJsonPath('subscription.status', 'active')
        ->assertJsonPath('user.role', 'tenant_admin');
    expect($response->json('store_uuid'))
        ->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i');

    $tenant = Tenant::query()->findOrFail($response->json('tenant.id'));
    $store = Store::query()->where('store_uuid', $response->json('store_uuid'))->firstOrFail();
    expect($store->tenant_id)->toBe($tenant->id);
    $settings = app(TenantContext::class)->run(
        (int) $tenant->id,
        fn (): StoreSetting => StoreSetting::query()->firstOrFail(),
    );
    expect($settings->store_mode)->toBe('retail')
        ->and($settings->theme_key)->toBe('default')
        ->and($settings->payment_config['cash']['enabled'])->toBeTrue();
    $admin = User::withoutGlobalScopes()->findOrFail($response->json('user.id'));
    $admin->markEmailAsVerified();
    $this->actingAs($admin)
        ->patch('/settings/appearance/theme', ['theme_key' => 'default'])
        ->assertRedirect('/settings/appearance')
        ->assertSessionHasNoErrors();
    $this->assertDatabaseHas('tenant_subscriptions', [
        'tenant_id' => $tenant->id,
        'plan_code' => 'starter_free',
        'status' => 'active',
    ]);
    app(TenantContext::class)->set(null);
    $this->withToken($response->json('token'))->getJson('/api/v1/tenant/usage')->assertOk();
});

test('creates a fourteen day trial for a selected cloud plan', function () {
    $response = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Onboarding Trial',
        'owner_name' => 'Trial Owner',
        'email' => 'trial-owner@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
        'plan_code' => 'cloud_standard',
    ]);

    $response->assertCreated()
        ->assertJsonPath('subscription.plan_code', 'cloud_standard')
        ->assertJsonPath('subscription.status', 'trialing');
    $trialEndsAt = Carbon::parse($response->json('subscription.trial_ends_at'));
    expect(abs($trialEndsAt->timestamp - now()->addDays(14)->timestamp))->toBeLessThanOrEqual(5)
        ->and($trialEndsAt->isFuture())->toBeTrue();
});

test('rejects cross-tenant store, product, sale, usage, invoice, and export access without leaking data', function () {
    $tenantA = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
    $tenantB = Tenant::query()->where('slug', 'premium-demo')->firstOrFail();
    $adminA = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $adminB = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
    $tokenA = $adminA->createToken('tenant-a-isolation')->plainTextToken;
    $storeA = Store::query()->where('tenant_id', $tenantA->id)->orderBy('id')->firstOrFail();
    $storeB = Store::create([
        'tenant_id' => $tenantB->id,
        'store_uuid' => (string) Str::uuid(),
        'name' => 'Tenant B Private Store',
        'tax_regime' => 'NON_VAT',
    ]);
    $productB = Product::withoutGlobalScopes()->where('tenant_id', $tenantB->id)->firstOrFail();

    $sale = app(TenantContext::class)->run((int) $tenantB->id, function () use ($adminB, $storeB): Sale {
        $shift = Shift::create([
            'uuid' => (string) Str::uuid(),
            'cashier_id' => $adminB->id,
            'store_id' => $storeB->id,
            'opened_at' => now(),
            'opening_cash' => 0,
            'status' => 'open',
        ]);
        $sale = Sale::create([
            'uuid' => (string) Str::uuid(),
            'shift_id' => $shift->id,
            'cashier_id' => $adminB->id,
            'store_id' => $storeB->id,
            'order_number' => 'TENANT-B-PRIVATE-SALE',
            'subtotal' => 100,
            'grand_total' => 100,
            'status' => 'completed',
            'sold_at' => now(),
        ]);
        BillingInvoice::create([
            'invoice_number' => 'TENANT-B-PRIVATE-INVOICE',
            'tenant_id' => $adminB->tenant_id,
            'plan_code' => 'cloud_premium',
            'billing_cycle' => 'monthly',
            'amount_centavos' => 89900,
            'currency' => 'PHP',
            'status' => 'open',
            'issued_at' => now(),
            'due_at' => now()->addDays(7),
        ]);
        TenantApiUsageDaily::create([
            'tenant_id' => $adminB->tenant_id,
            'usage_date' => today()->toDateString(),
            'request_count' => 71,
        ]);

        return $sale;
    });
    TenantSubscription::query()->where('tenant_id', $tenantA->id)->update([
        'plan_code' => 'cloud_standard',
        'status' => 'active',
    ]);

    $this->withToken($tokenA)->getJson('/api/reports/cloud-hq?store_uuid='.$storeB->store_uuid)->assertNotFound();
    $this->actingAs($adminA)->delete('/products/'.$productB->id)->assertNotFound();
    $this->withToken($tokenA)->getJson('/api/v1/mobile/sales/'.$sale->uuid.'/receipt')->assertNotFound();

    $usage = $this->withToken($tokenA)->getJson('/api/v1/tenant/usage')->assertOk();
    expect($usage->json('usage.stores'))->toBe(1)
        ->and($usage->json('usage.api_calls_today'))->not->toBe(71);
    $invoices = $this->withToken($tokenA)->getJson('/api/v1/billing/invoices')->assertOk();
    expect($invoices->getContent())->not->toContain('TENANT-B-PRIVATE-INVOICE');
    $export = $this->withToken($tokenA)->getJson('/api/v1/tenant/export-data')->assertOk()->streamedContent();
    expect($export)
        ->not->toContain('Tenant B Private Store')
        ->not->toContain('TENANT-B-PRIVATE-INVOICE')
        ->not->toContain($productB->name);
    $this->assertDatabaseHas('products', ['id' => $productB->id, 'tenant_id' => $tenantB->id]);
    $this->assertDatabaseHas('stores', ['id' => $storeA->id, 'tenant_id' => $tenantA->id]);
});

test('forbids tenant users from billing and account deletion and tenant admins from platform routes', function () {
    $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $tenant = Tenant::query()->findOrFail($admin->tenant_id);
    $tenantUser = app(TenantContext::class)->run((int) $tenant->id, function (): User {
        return User::create([
            'name' => 'Restricted Staff',
            'email' => 'restricted-staff@example.test',
            'password' => 'StrongPassword123!',
            'role' => 'tenant_user',
            'is_active' => true,
        ]);
    });

    $this->actingAs($tenantUser, 'sanctum')->postJson('/api/v1/billing/checkout', [
        'plan_code' => 'cloud_standard',
        'billing_cycle' => 'monthly',
    ])->assertForbidden();
    $this->actingAs($tenantUser, 'sanctum')->postJson('/api/v1/billing/downgrade', [
        'plan_code' => 'starter_free',
    ])->assertForbidden();
    $this->actingAs($tenantUser, 'sanctum')->postJson('/api/v1/billing/cancel')->assertForbidden();
    $this->actingAs($tenantUser, 'sanctum')->deleteJson('/api/v1/tenant/account', [
        'confirm' => 'DELETE_TENANT',
    ])->assertForbidden();
    $this->actingAs($tenantUser, 'sanctum')->getJson('/api/v1/platform/tenants')->assertForbidden();
    $this->actingAs($admin, 'sanctum')->getJson('/api/v1/platform/tenants')->assertForbidden();
});
