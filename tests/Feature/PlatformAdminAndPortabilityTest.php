<?php

use App\Models\BillingInvoice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\TenantApiUsageDaily;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

test('lists tenant plan and usage statistics and permits platform suspension and reactivation', function () {
    $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
    $tenantAdmin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $platformAdmin = User::withoutGlobalScopes()->where('role', 'platform_admin')->firstOrFail();
    TenantApiUsageDaily::create([
        'tenant_id' => $tenant->id,
        'usage_date' => today()->toDateString(),
        'request_count' => 9,
    ]);

    $listing = $this->actingAs($platformAdmin, 'sanctum')->getJson('/api/v1/platform/tenants')
        ->assertOk()
        ->assertJsonPath('meta.total', Tenant::query()->count());
    $tenantRow = collect($listing->json('data'))->firstWhere('id', $tenant->id);
    expect($tenantRow['status'])->toBe('active')
        ->and($tenantRow['plan_code'])->toBe('starter_free')
        ->and($tenantRow['subscription_status'])->toBe('active')
        ->and($tenantRow['api_calls_today'])->toBe(9)
        ->and($tenantRow['mrr_centavos'])->toBe(0);

    $this->actingAs($platformAdmin, 'sanctum')->patchJson('/api/v1/platform/tenants/'.$tenant->id.'/status', [
        'status' => 'suspended',
        'reason' => 'Administrative review',
    ])->assertOk();
    $this->actingAs($tenantAdmin, 'sanctum')->getJson('/api/v1/tenant/usage')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'TENANT_SUSPENDED');
    $this->actingAs($platformAdmin, 'sanctum')->patchJson('/api/v1/platform/tenants/'.$tenant->id.'/status', [
        'status' => 'active',
        'reason' => 'Review completed',
    ])->assertOk();
    $this->actingAs($tenantAdmin, 'sanctum')->getJson('/api/v1/tenant/usage')->assertOk();
    $this->actingAs($platformAdmin, 'sanctum')->patchJson('/api/v1/platform/tenants/'.$tenant->id.'/plan', [
        'plan_code' => 'cloud_standard',
        'reason' => 'Approved plan change',
    ])->assertOk();
    $this->assertDatabaseHas('tenant_subscriptions', [
        'tenant_id' => $tenant->id,
        'plan_code' => 'cloud_standard',
        'status' => 'active',
    ]);
});

test('returns accurate tenant usage and exports data without credentials or another tenant records', function () {
    $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
    $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $token = $admin->createToken('tenant-portability')->plainTextToken;
    $otherTenant = Tenant::query()->where('slug', 'premium-demo')->firstOrFail();
    $otherProduct = Product::withoutGlobalScopes()->where('tenant_id', $otherTenant->id)->firstOrFail();
    $secretHash = Hash::make('987654');
    $admin->forceFill([
        'pin_hash' => $secretHash,
        'pos_pin_hash' => Hash::make('123456'),
        'pos_pin_salt' => 'private-test-salt',
    ])->save();
    TenantApiUsageDaily::create([
        'tenant_id' => $tenant->id,
        'usage_date' => today()->toDateString(),
        'request_count' => 12,
    ]);
    BillingInvoice::create([
        'invoice_number' => 'TENANT-A-INVOICE',
        'tenant_id' => $tenant->id,
        'plan_code' => 'starter_free',
        'billing_cycle' => 'monthly',
        'amount_centavos' => 0,
        'currency' => 'PHP',
        'status' => 'open',
        'issued_at' => now(),
        'due_at' => now()->addDays(7),
    ]);
    BillingInvoice::create([
        'invoice_number' => 'TENANT-B-SECRET-INVOICE',
        'tenant_id' => $otherTenant->id,
        'plan_code' => 'cloud_premium',
        'billing_cycle' => 'monthly',
        'amount_centavos' => 89900,
        'currency' => 'PHP',
        'status' => 'open',
        'issued_at' => now(),
        'due_at' => now()->addDays(7),
    ]);
    $expectedStores = Store::query()->where('tenant_id', $tenant->id)->count();
    $expectedUsers = User::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count();
    $expectedSkus = Product::withoutGlobalScopes()
        ->where('tenant_id', $tenant->id)
        ->where('is_active', true)
        ->count();

    $usage = $this->withToken($token)->getJson('/api/v1/tenant/usage')
        ->assertOk()
        ->assertJsonPath('usage.stores', $expectedStores)
        ->assertJsonPath('usage.users', $expectedUsers)
        ->assertJsonPath('usage.active_skus', $expectedSkus)
        ->assertJsonPath('usage.api_calls_today', 12)
        ->assertJsonPath('limits.max_skus', 15)
        ->assertJsonPath('invoices.0.invoice_number', 'TENANT-A-INVOICE');
    expect($usage->getContent())->not->toContain('TENANT-B-SECRET-INVOICE');

    $exportResponse = $this->withToken($token)->getJson('/api/v1/tenant/export-data')->assertOk();
    $export = $exportResponse->streamedContent();
    expect($export)
        ->toContain('TENANT-A-INVOICE')
        ->not->toContain('TENANT-B-SECRET-INVOICE')
        ->not->toContain($otherProduct->name)
        ->not->toContain($secretHash)
        ->not->toContain('987654')
        ->not->toContain('private-test-salt')
        ->not->toContain($token)
        ->not->toContain('"password"');
});

test('anonymizes and revokes a deleted tenant account while preserving products and historical sales', function () {
    $registration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Delete Safely Tenant',
        'owner_name' => 'Deletion Owner',
        'email' => 'deletion-owner@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
    ])->assertCreated();
    $tenant = Tenant::query()->findOrFail($registration->json('tenant.id'));
    $admin = User::withoutGlobalScopes()->findOrFail($registration->json('user.id'));
    $store = Store::query()->where('tenant_id', $tenant->id)->firstOrFail();
    $admin->forceFill([
        'pin_hash' => Hash::make('543210'),
        'pos_pin_hash' => Hash::make('123456'),
        'pos_pin_salt' => 'deletion-test-salt',
        'pos_pin_offline_hash' => Hash::make('654321'),
    ])->save();
    $token = $admin->createToken('delete-tenant')->plainTextToken;

    [$product, $sale] = app(TenantContext::class)->run((int) $tenant->id, function () use ($admin, $store): array {
        $product = Product::create([
            'name' => 'Retained Product',
            'sku' => 'RETAINED-1',
            'cost_price' => 10,
            'selling_price' => 20,
            'stock_qty' => 1,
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
            'order_number' => 'RETAINED-SALE-1',
            'subtotal' => 20,
            'grand_total' => 20,
            'status' => 'completed',
            'sold_at' => now(),
        ]);

        return [$product, $sale];
    });

    app(TenantContext::class)->set(null);
    $this->withToken($token)->deleteJson('/api/v1/tenant/account', [
        'confirm' => 'DELETE_TENANT',
    ])->assertOk()
        ->assertJsonPath('deleted', true);
    Auth::forgetGuards();
    $this->withToken($token)->getJson('/api/v1/tenant/usage')->assertUnauthorized();

    $admin->refresh();
    expect($admin->email)->toStartWith('deleted+')
        ->and($admin->pin_hash)->toBeNull()
        ->and($admin->pos_pin_hash)->toBeNull()
        ->and($admin->pos_pin_salt)->toBeNull()
        ->and($admin->pos_pin_offline_hash)->toBeNull()
        ->and($admin->is_active)->toBeFalse();
    $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $admin->id]);
    $this->assertDatabaseHas('products', ['id' => $product->id, 'tenant_id' => $tenant->id]);
    $this->assertDatabaseHas('sales', ['id' => $sale->id, 'tenant_id' => $tenant->id]);
});
