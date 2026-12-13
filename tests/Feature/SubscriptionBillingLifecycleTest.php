<?php

use App\Models\BillingPayment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\TenantStoreAddon;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Str;

test('creates sandbox invoices and processes signed payment webhooks idempotently', function () {
    config(['capos.payment_mode' => 'sandbox_simulated']);
    config(['capos.payment_webhook_secret' => 'stage-five-test-secret']);
    $registration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Billing Sandbox',
        'owner_name' => 'Billing Owner',
        'email' => 'billing-owner@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
    ])->assertCreated();
    $admin = User::withoutGlobalScopes()->findOrFail($registration->json('user.id'));

    $checkout = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/billing/checkout', [
        'plan_code' => 'cloud_standard',
        'billing_cycle' => 'monthly',
    ])->assertCreated()
        ->assertJsonPath('mode', 'sandbox_simulated');
    $invoice = $checkout->json('invoice');
    expect($invoice['status'])->toBe('open')
        ->and($invoice['amount_centavos'])->toBe(49900)
        ->and($checkout->json())->not->toHaveKey('card_number');
    $this->assertDatabaseHas('billing_invoices', [
        'id' => $invoice['id'],
        'tenant_id' => $admin->tenant_id,
        'status' => 'open',
    ]);
    $this->postJson('/api/v1/billing/webhooks/simulated', [
        'event' => 'payment.succeeded',
        'provider_reference' => 'sandbox-provider-ref-001',
        'invoice_number' => $invoice['invoice_number'],
    ])->assertUnauthorized();

    $payload = [
        'event' => 'payment.succeeded',
        'provider_reference' => 'sandbox-provider-ref-001',
        'invoice_number' => $invoice['invoice_number'],
    ];
    $signature = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), 'stage-five-test-secret');
    $this->withHeader('X-Capos-Webhook-Signature', 'invalid-signature')
        ->postJson('/api/v1/billing/webhooks/simulated', $payload)
        ->assertUnauthorized();
    $this->withHeader('X-Capos-Webhook-Signature', $signature)
        ->postJson('/api/v1/billing/webhooks/simulated', $payload)
        ->assertOk()
        ->assertJsonPath('already_processed', false);
    $this->withHeader('X-Capos-Webhook-Signature', $signature)
        ->postJson('/api/v1/billing/webhooks/simulated', $payload)
        ->assertOk()
        ->assertJsonPath('already_processed', true);

    $this->assertDatabaseHas('billing_invoices', ['id' => $invoice['id'], 'status' => 'paid']);
    $this->assertDatabaseHas('billing_payments', [
        'invoice_id' => $invoice['id'],
        'provider_reference' => 'sandbox-provider-ref-001',
        'status' => 'succeeded',
    ]);
    expect(BillingPayment::query()->where('provider_reference', 'sandbox-provider-ref-001')->count())->toBe(1);
    $this->assertDatabaseHas('tenant_subscriptions', [
        'tenant_id' => $admin->tenant_id,
        'plan_code' => 'cloud_standard',
        'status' => 'active',
    ]);
});

test('marks failed payments past due and processes expired trial, grace, and cancellation periods', function () {
    config(['capos.payment_mode' => 'sandbox_simulated']);
    config(['capos.payment_webhook_secret' => 'stage-five-test-secret']);
    $registration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Failed Payment Tenant',
        'owner_name' => 'Failed Owner',
        'email' => 'failed-owner@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
    ])->assertCreated();
    $tenant = Tenant::query()->findOrFail($registration->json('tenant.id'));
    $admin = User::withoutGlobalScopes()->findOrFail($registration->json('user.id'));
    $checkout = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/billing/checkout', [
        'plan_code' => 'cloud_standard',
        'billing_cycle' => 'monthly',
    ])->assertCreated();
    $invoiceNumber = $checkout->json('invoice.invoice_number');
    $payload = [
        'event' => 'payment.failed',
        'provider_reference' => 'sandbox-provider-ref-failed',
        'invoice_number' => $invoiceNumber,
    ];
    $signature = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR), 'stage-five-test-secret');
    $this->withHeader('X-Capos-Webhook-Signature', $signature)
        ->postJson('/api/v1/billing/webhooks/simulated', $payload)
        ->assertOk();

    $this->assertDatabaseHas('billing_invoices', ['invoice_number' => $invoiceNumber, 'status' => 'failed']);
    $this->assertDatabaseHas('billing_payments', [
        'invoice_id' => $checkout->json('invoice.id'),
        'provider_reference' => 'sandbox-provider-ref-failed',
        'status' => 'failed',
    ]);
    $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
    expect($subscription->status)->toBe('past_due')
        ->and($subscription->grace_period_ends_at->isFuture())->toBeTrue();

    $trial = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Expired Trial Tenant',
        'owner_name' => 'Trial Owner',
        'email' => 'expired-trial@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
        'plan_code' => 'cloud_standard',
    ])->assertCreated();
    $trialSubscription = TenantSubscription::query()->where('tenant_id', $trial->json('tenant.id'))->firstOrFail();
    $trialSubscription->update(['trial_ends_at' => now()->subMinute()]);

    $subscription->update(['grace_period_ends_at' => now()->subMinute()]);
    $cancellation = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Cancelled Tenant',
        'owner_name' => 'Cancel Owner',
        'email' => 'cancelled-tenant@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
    ])->assertCreated();
    $cancellationSubscription = TenantSubscription::query()
        ->where('tenant_id', $cancellation->json('tenant.id'))
        ->firstOrFail();
    $cancellationSubscription->update([
        'cancel_at_period_end' => true,
        'current_period_end' => now()->subMinute(),
    ]);

    $this->artisan('capos:process-subscriptions')->assertSuccessful();

    $this->assertDatabaseHas('tenant_subscriptions', [
        'id' => $trialSubscription->id,
        'plan_code' => 'starter_free',
        'status' => 'active',
    ]);
    $this->assertDatabaseHas('tenant_subscriptions', [
        'id' => $subscription->id,
        'status' => 'suspended',
    ]);
    $this->assertDatabaseHas('tenants', [
        'id' => $tenant->id,
        'status' => 'suspended',
    ]);
    $this->assertDatabaseHas('tenant_subscriptions', [
        'id' => $cancellationSubscription->id,
        'plan_code' => 'starter_free',
        'status' => 'active',
        'cancel_at_period_end' => false,
    ]);
});

test('downgrades to starter free without deleting products or historical sales', function () {
    $registration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Preserved Data Tenant',
        'owner_name' => 'Preserved Owner',
        'email' => 'preserved-owner@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
    ])->assertCreated();
    $tenant = Tenant::query()->findOrFail($registration->json('tenant.id'));
    $admin = User::withoutGlobalScopes()->findOrFail($registration->json('user.id'));
    $store = Store::query()->where('tenant_id', $tenant->id)->firstOrFail();

    [$product, $sale] = app(TenantContext::class)->run((int) $tenant->id, function () use ($admin, $store): array {
        $product = Product::create([
            'name' => 'Historical Product',
            'sku' => 'HISTORICAL-1',
            'cost_price' => 15,
            'selling_price' => 25,
            'stock_qty' => 4,
            'low_stock_threshold' => 0,
            'unit_name' => 'pcs',
            'units_per_purchase' => 1,
            'is_active' => true,
        ]);
        $shift = Shift::create([
            'uuid' => (string) Str::uuid(),
            'cashier_id' => $admin->id,
            'store_id' => $store->id,
            'opened_at' => now(),
            'opening_cash' => 0,
            'status' => 'closed',
        ]);
        $sale = Sale::create([
            'uuid' => (string) Str::uuid(),
            'shift_id' => $shift->id,
            'cashier_id' => $admin->id,
            'store_id' => $store->id,
            'order_number' => 'HISTORICAL-SALE-1',
            'subtotal' => 25,
            'grand_total' => 25,
            'status' => 'completed',
            'sold_at' => now(),
        ]);

        return [$product, $sale];
    });
    TenantSubscription::query()->where('tenant_id', $tenant->id)->update(['plan_code' => 'cloud_premium']);

    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/billing/downgrade', [
        'plan_code' => 'starter_free',
    ])->assertOk()
        ->assertJsonPath('subscription.plan_code', 'starter_free');

    $this->assertDatabaseHas('products', ['id' => $product->id, 'tenant_id' => $tenant->id]);
    $this->assertDatabaseHas('sales', ['id' => $sale->id, 'tenant_id' => $tenant->id]);
});

test('requires a paid monthly add-on to exceed Premium location allowance', function () {
    config([
        'capos.payment_mode' => 'sandbox_simulated',
        'capos.payment_webhook_secret' => 'store-addon-test-secret',
    ]);
    $registration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Premium Locations',
        'owner_name' => 'Premium Owner',
        'email' => 'premium-locations@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
        'plan_code' => 'cloud_premium',
    ])->assertCreated();
    $admin = User::withoutGlobalScopes()->findOrFail($registration->json('user.id'));

    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/tenant/stores', ['name' => 'Second location'])
        ->assertCreated();
    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/tenant/stores', ['name' => 'Third location'])
        ->assertCreated();
    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/tenant/stores', ['name' => 'Fourth location'])
        ->assertStatus(402)
        ->assertJsonPath('error.limit_key', 'max_stores')
        ->assertJsonPath('error.limit_value', 3)
        ->assertJsonPath(
            'error.message',
            'Cloud Premium includes 3 locations. Additional locations cost PHP 199.00 per month.',
        );

    $checkout = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/billing/store-addons/checkout', [
        'quantity' => 1,
    ])->assertCreated()
        ->assertJsonPath('invoice.amount_centavos', 19900)
        ->assertJsonPath('invoice.metadata_json.type', 'store_addon')
        ->assertJsonPath('invoice.metadata_json.quantity', 1);
    $invoice = $checkout->json('invoice');

    $otherRegistration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Other Premium Account',
        'owner_name' => 'Other Owner',
        'email' => 'other-premium-owner@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
        'plan_code' => 'cloud_premium',
    ])->assertCreated();
    $otherAdmin = User::withoutGlobalScopes()->findOrFail($otherRegistration->json('user.id'));

    $this->actingAs($otherAdmin, 'sanctum')->postJson('/api/v1/billing/checkout/simulate', [
        'invoice_id' => $invoice['id'],
        'outcome' => 'succeeded',
    ])->assertNotFound();
    $this->assertDatabaseHas('billing_invoices', ['id' => $invoice['id'], 'status' => 'open']);

    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/billing/checkout/simulate', [
        'invoice_id' => $invoice['id'],
        'outcome' => 'succeeded',
    ])->assertOk()
        ->assertJsonPath('invoice.status', 'paid');
    $addon = TenantStoreAddon::query()->where('tenant_id', $admin->tenant_id)->firstOrFail();
    expect($addon->quantity)->toBe(1)
        ->and($addon->ends_at->isFuture())->toBeTrue();

    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/tenant/stores', ['name' => 'Fourth location'])
        ->assertCreated();
    $this->actingAs($admin, 'sanctum')->getJson('/api/v1/tenant/usage')
        ->assertOk()
        ->assertJsonPath('usage.stores', 4)
        ->assertJsonPath('limits.max_stores', 4);

    $this->travelTo($addon->ends_at->copy()->addSecond());
    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/tenant/stores', ['name' => 'Fifth location'])
        ->assertStatus(402)
        ->assertJsonPath('error.limit_value', 3);
});

test('does not put the base subscription past due when a store add-on payment fails', function () {
    config([
        'capos.payment_mode' => 'sandbox_simulated',
        'capos.payment_webhook_secret' => 'store-addon-failure-test-secret',
    ]);
    $registration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Failed Store Add-on',
        'owner_name' => 'Premium Owner',
        'email' => 'failed-store-addon@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
        'plan_code' => 'cloud_premium',
    ])->assertCreated();
    $admin = User::withoutGlobalScopes()->findOrFail($registration->json('user.id'));
    $staff = app(TenantContext::class)->run((int) $admin->tenant_id, function (): User {
        return User::create([
            'name' => 'Store Add-on Staff',
            'email' => 'store-addon-staff@example.test',
            'password' => 'StrongPassword123!',
            'role' => 'tenant_user',
            'is_active' => true,
        ]);
    });

    $this->actingAs($staff, 'sanctum')->postJson('/api/v1/billing/store-addons/checkout', [
        'quantity' => 1,
    ])->assertForbidden();
    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/billing/store-addons/checkout', [
        'quantity' => 0,
    ])->assertInvalid(['quantity']);
    $checkout = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/billing/store-addons/checkout', [
        'quantity' => 1,
    ])->assertCreated();

    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/billing/checkout/simulate', [
        'invoice_id' => $checkout->json('invoice.id'),
        'outcome' => 'failed',
    ])->assertOk()
        ->assertJsonPath('invoice.status', 'failed')
        ->assertJsonPath('subscription.status', 'trialing');

    $this->assertDatabaseMissing('tenant_store_addons', ['invoice_id' => $checkout->json('invoice.id')]);
    $this->assertDatabaseHas('tenant_subscriptions', [
        'tenant_id' => $admin->tenant_id,
        'plan_code' => 'cloud_premium',
        'status' => 'trialing',
    ]);
});

test('rejects store add-on checkout without an active Premium plan', function () {
    $registration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Starter Store Add-on',
        'owner_name' => 'Starter Owner',
        'email' => 'starter-store-addon@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
    ])->assertCreated();
    $admin = User::withoutGlobalScopes()->findOrFail($registration->json('user.id'));

    $this->actingAs($admin, 'sanctum')->postJson('/api/v1/billing/store-addons/checkout', [
        'quantity' => 1,
    ])->assertInvalid(['quantity']);

    $this->assertDatabaseMissing('billing_invoices', ['tenant_id' => $admin->tenant_id]);
});
