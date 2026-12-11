<?php

use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\TenantApiUsageDaily;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\SaaS\PlanEntitlementService;
use App\Support\TenantContext;
use Illuminate\Support\Str;

test('returns 402 at starter limits and dynamically unlocks skus, users, and stores after upgrades', function () {
    $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
    $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
    $subscription->update(['plan_code' => 'starter_free', 'status' => 'active']);
    $existingProducts = Product::withoutGlobalScopes()
        ->where('tenant_id', $tenant->id)
        ->where('is_active', true)
        ->count();
    app(TenantContext::class)->run((int) $tenant->id, function () use ($existingProducts, $tenant): void {
        for ($index = $existingProducts; $index < 15; $index++) {
            Product::create([
                'name' => 'Starter SKU '.$index,
                'sku' => 'STARTER-'.$index,
                'cost_price' => 10,
                'selling_price' => 20,
                'stock_qty' => 1,
                'low_stock_threshold' => 0,
                'unit_name' => 'pcs',
                'units_per_purchase' => 1,
                'is_active' => true,
            ]);
        }
        User::create([
            'name' => 'Third Starter User',
            'email' => 'third-starter-user@example.test',
            'password' => 'StrongPassword123!',
            'role' => 'tenant_user',
            'is_active' => true,
        ]);
        Store::create([
            'tenant_id' => $tenant->id,
            'store_uuid' => (string) Str::uuid(),
            'name' => 'Starter Primary Store',
            'tax_regime' => 'NON_VAT',
        ]);
    });

    $skuLimit = $this->actingAs($admin)->postJson('/products', [
        'name' => 'Sixteenth SKU',
        'sku' => 'SKU-16',
        'cost_price' => 10,
        'selling_price' => 20,
        'stock_qty' => 1,
        'low_stock_threshold' => 0,
        'unit_name' => 'pcs',
        'units_per_purchase' => 1,
        'is_active' => true,
    ])->assertStatus(402)
        ->assertJsonPath('error.upgrade_required', true)
        ->assertJsonPath('error.limit_key', 'max_skus')
        ->assertJsonPath('error.current_usage', 16)
        ->assertJsonPath('error.limit_value', 15)
        ->assertJsonPath('error.recommended_plan', 'cloud_standard');
    expect($skuLimit->json('error.upgrade_url'))->toBe('/api/v1/billing/checkout');

    $userLimit = $this->actingAs($admin)->postJson('/users', [
        'name' => 'Fourth Starter User',
        'email' => 'fourth-starter-user@example.test',
        'password' => 'StrongPassword123!',
        'role' => 'tenant_user',
        'is_active' => true,
    ])->assertStatus(402)
        ->assertJsonPath('error.upgrade_required', true)
        ->assertJsonPath('error.limit_key', 'max_users')
        ->assertJsonPath('error.current_usage', 4)
        ->assertJsonPath('error.limit_value', 3)
        ->assertJsonPath('error.recommended_plan', 'cloud_standard');

    $storeToken = $admin->createToken('store-entitlement')->plainTextToken;
    $this->withToken($storeToken)->postJson('/api/v1/tenant/stores', ['name' => 'Second Starter Store'])
        ->assertStatus(402)
        ->assertJsonPath('error.upgrade_required', true)
        ->assertJsonPath('error.limit_key', 'max_stores')
        ->assertJsonPath('error.current_usage', 2)
        ->assertJsonPath('error.limit_value', 1)
        ->assertJsonPath('error.recommended_plan', 'cloud_premium');

    $subscription->update(['plan_code' => 'cloud_standard']);
    $this->actingAs($admin)->postJson('/products', [
        'name' => 'Sixteenth SKU',
        'sku' => 'SKU-16',
        'cost_price' => 10,
        'selling_price' => 20,
        'stock_qty' => 1,
        'low_stock_threshold' => 0,
        'unit_name' => 'pcs',
        'units_per_purchase' => 1,
        'is_active' => true,
    ]);
    $this->actingAs($admin)->postJson('/users', [
        'name' => 'Fourth Starter User',
        'email' => 'fourth-starter-user@example.test',
        'password' => 'StrongPassword123!',
        'role' => 'tenant_user',
        'is_active' => true,
    ]);
    $this->assertDatabaseHas('products', ['tenant_id' => $tenant->id, 'sku' => 'SKU-16']);
    $this->assertDatabaseHas('users', ['tenant_id' => $tenant->id, 'email' => 'fourth-starter-user@example.test']);

    $subscription->update(['plan_code' => 'cloud_premium']);
    $this->withToken($storeToken)->postJson('/api/v1/tenant/stores', ['name' => 'Second Premium Store'])
        ->assertCreated()
        ->assertJsonPath('store.name', 'Second Premium Store');
    $this->assertDatabaseHas('stores', ['tenant_id' => $tenant->id, 'name' => 'Second Premium Store']);
});

test('returns 402 when a starter tenant exceeds its daily API limit', function () {
    $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
    $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $token = $admin->createToken('daily-api-quota')->plainTextToken;
    TenantApiUsageDaily::create([
        'tenant_id' => $tenant->id,
        'usage_date' => today()->toDateString(),
        'request_count' => 250,
    ]);
    expect(app(PlanEntitlementService::class)->plan($tenant)['limits']['api_calls_per_day'])->toBe(250)
        ->and(TenantApiUsageDaily::query()
            ->where('tenant_id', $tenant->id)
            ->whereDate('usage_date', today())
            ->value('request_count'))->toBe(250);

    $response = $this->withToken($token)->getJson('/api/sync/pull');
    expect(TenantApiUsageDaily::query()
        ->where('tenant_id', $tenant->id)
        ->whereDate('usage_date', today())
        ->value('request_count'))->toBe(251);
    $response->assertStatus(402, $response->getContent())
        ->assertJsonPath('error.upgrade_required', true)
        ->assertJsonPath('error.limit_key', 'api_calls_per_day')
        ->assertJsonPath('error.current_usage', 251)
        ->assertJsonPath('error.limit_value', 250)
        ->assertJsonPath('error.recommended_plan', 'cloud_standard');
});

test('returns 403 for locked features and unlocks reports and CSV exports on cloud standard', function () {
    $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
    $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
    $subscription->update(['plan_code' => 'starter_free', 'status' => 'active']);
    Store::create([
        'tenant_id' => $tenant->id,
        'store_uuid' => (string) Str::uuid(),
        'name' => 'Feature Test Store',
        'tax_regime' => 'NON_VAT',
    ]);
    $token = $admin->createToken('feature-entitlements')->plainTextToken;

    $this->withToken($token)->getJson('/api/reports/cloud-hq')
        ->assertForbidden()
        ->assertJsonPath('error.upgrade_required', true)
        ->assertJsonPath('error.limit_key', 'cloud_hq_reports')
        ->assertJsonPath('error.current_usage', false)
        ->assertJsonPath('error.limit_value', true)
        ->assertJsonPath('error.recommended_plan', 'cloud_standard');
    $this->withToken($token)->getJson('/api/csv/inventory/export')
        ->assertForbidden()
        ->assertJsonPath('error.limit_key', 'csv_bulk_import');

    $subscription->update(['plan_code' => 'cloud_standard']);
    $this->withToken($token)->getJson('/api/reports/cloud-hq')->assertOk();
    $this->withToken($token)->get('/api/csv/inventory/export')->assertOk();
});
