<?php

use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Services\StoreInventoryService;
use App\Support\TenantContext;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

it('assigns staff only to the selected branches', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
    $tenantId = (int) $owner->tenant_id;
    $firstStore = Store::create([
        'tenant_id' => $tenantId,
        'store_uuid' => (string) Str::uuid(),
        'name' => 'Staff Branch A',
        'tax_regime' => 'NON_VAT',
    ]);
    $secondStore = Store::create([
        'tenant_id' => $tenantId,
        'store_uuid' => (string) Str::uuid(),
        'name' => 'Staff Branch B',
        'tax_regime' => 'NON_VAT',
    ]);

    $this->actingAs($owner)
        ->from('/users')
        ->post('/users', [
            'name' => 'Branch Cashier',
            'email' => 'branch-cashier@example.test',
            'role' => 'tenant_user',
            'password' => 'StrongPassword123!',
            'is_active' => true,
            'store_uuids' => [$firstStore->store_uuid],
        ])
        ->assertRedirect('/users')
        ->assertSessionHasNoErrors();

    $staff = User::withoutGlobalScopes()->where('email', 'branch-cashier@example.test')->firstOrFail();
    $this->assertDatabaseHas('store_user', [
        'tenant_id' => $tenantId,
        'store_id' => $firstStore->id,
        'user_id' => $staff->id,
    ]);
    $this->assertDatabaseMissing('store_user', [
        'store_id' => $secondStore->id,
        'user_id' => $staff->id,
    ]);
});

it('rejects a branch from another tenant when assigning staff', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
    $foreignTenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
    $foreignStore = Store::create([
        'tenant_id' => $foreignTenant->id,
        'store_uuid' => (string) Str::uuid(),
        'name' => 'Private Branch',
        'tax_regime' => 'NON_VAT',
    ]);

    $this->actingAs($owner)
        ->from('/users')
        ->post('/users', [
            'name' => 'Invalid Branch Cashier',
            'email' => 'invalid-branch-cashier@example.test',
            'role' => 'tenant_user',
            'password' => 'StrongPassword123!',
            'is_active' => true,
            'store_uuids' => [$foreignStore->store_uuid],
        ])
        ->assertRedirect('/users')
        ->assertSessionHasErrors('store_uuids.0');

    $this->assertDatabaseMissing('users', ['email' => 'invalid-branch-cashier@example.test']);
});

it('returns a validation error when staff request an unassigned branch bootstrap', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
    $tenantId = (int) $owner->tenant_id;
    $assignedStore = Store::create([
        'tenant_id' => $tenantId,
        'store_uuid' => (string) Str::uuid(),
        'name' => 'Assigned Branch',
        'tax_regime' => 'NON_VAT',
    ]);
    $unassignedStore = Store::create([
        'tenant_id' => $tenantId,
        'store_uuid' => (string) Str::uuid(),
        'name' => 'Unassigned Branch',
        'tax_regime' => 'NON_VAT',
    ]);
    $staff = app(TenantContext::class)->run($tenantId, function () use ($assignedStore, $tenantId): User {
        $user = User::create([
            'name' => 'Branch Restricted Staff',
            'email' => 'branch-restricted-staff@example.test',
            'password' => 'StrongPassword123!',
            'role' => 'tenant_user',
            'is_active' => true,
        ]);
        $user->stores()->attach($assignedStore->id, ['tenant_id' => $tenantId]);

        return $user;
    });

    Sanctum::actingAs($staff);
    $this->getJson('/api/v1/mobile/bootstrap?store_uuid='.$unassignedStore->store_uuid)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('store_uuid');
});

it('silently selects the only authorized store for mobile bootstrap', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $store = Store::query()->where('tenant_id', $owner->tenant_id)->firstOrFail();

    Sanctum::actingAs($owner);

    $this->getJson('/api/v1/mobile/bootstrap')
        ->assertOk()
        ->assertJsonPath('store_settings.store_uuid', $store->store_uuid);
});

it('requires an explicit store selection for multi-store mobile bootstrap', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
    $store = Store::create([
        'tenant_id' => $owner->tenant_id,
        'store_uuid' => (string) Str::uuid(),
        'name' => 'Second Premium Store',
        'tax_regime' => 'NON_VAT',
    ]);

    Sanctum::actingAs($owner);

    $this->getJson('/api/v1/mobile/bootstrap')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('store_uuid');

    $this->getJson('/api/v1/mobile/bootstrap?store_uuid='.$store->store_uuid)
        ->assertOk()
        ->assertJsonPath('store_settings.store_uuid', $store->store_uuid);
});

it('remembers the selected store across web pages and allows switching stores', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
    $firstStore = Store::query()->where('tenant_id', $owner->tenant_id)->orderBy('id')->firstOrFail();
    $secondStore = Store::create([
        'tenant_id' => $owner->tenant_id,
        'store_uuid' => (string) Str::uuid(),
        'name' => 'Remembered Store Branch',
        'tax_regime' => 'NON_VAT',
    ]);

    $this->actingAs($owner)
        ->get('/dashboard?store_uuid='.$firstStore->store_uuid)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('selectedStoreUuid', $firstStore->store_uuid));

    $this->get('/products')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('pos/Products')
            ->where('selectedStoreUuid', $firstStore->store_uuid));

    $this->post('/active-store', [
        'store_uuid' => $secondStore->store_uuid,
        'return_to' => '/products',
    ])->assertRedirect('/products');

    $this->get('/products')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('pos/Products')
            ->where('selectedStoreUuid', $secondStore->store_uuid)
            ->where('activeStoreContext.selectedStoreUuid', $secondStore->store_uuid));

    $this->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('selectedStoreUuid', $secondStore->store_uuid));
});

it('rejects switching to a store outside the active workspace', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
    $foreignStore = Store::query()
        ->where('tenant_id', '!=', $owner->tenant_id)
        ->firstOrFail();

    $this->actingAs($owner)
        ->from('/dashboard')
        ->post('/active-store', [
            'store_uuid' => $foreignStore->store_uuid,
            'return_to' => '/dashboard',
        ])
        ->assertRedirect('/dashboard')
        ->assertSessionHasErrors('store_uuid');
});

it('clears a remembered store when it is no longer authorized', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
    $tenantId = (int) $owner->tenant_id;
    $secondStore = Store::create([
        'tenant_id' => $tenantId,
        'store_uuid' => (string) Str::uuid(),
        'name' => 'Second Active Branch',
        'tax_regime' => 'NON_VAT',
    ]);
    $revokedStore = Store::create([
        'tenant_id' => $tenantId,
        'store_uuid' => (string) Str::uuid(),
        'name' => 'Removed Branch',
        'tax_regime' => 'NON_VAT',
    ]);

    $this->actingAs($owner)
        ->get('/products?store_uuid='.$revokedStore->store_uuid)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('pos/Products')
            ->where('selectedStoreUuid', $revokedStore->store_uuid));

    $revokedStore->delete();

    $this->get('/products')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('pos/StoreSelection')
            ->where('destination', '/products'));
});

it('rejects an unauthorized top-level store selection during mobile sales sync', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
    $authorizedStore = Store::query()->where('tenant_id', $owner->tenant_id)->firstOrFail();
    $foreignStore = Store::query()
        ->where('tenant_id', '!=', $owner->tenant_id)
        ->firstOrFail();

    Sanctum::actingAs($owner);

    $this->postJson('/api/v1/mobile/sales/sync', [
        'store_uuid' => $foreignStore->store_uuid,
        'sales' => [[
            'store_uuid' => $authorizedStore->store_uuid,
            'client_sale_id' => (string) Str::uuid(),
        ]],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('store_uuid');
});

it('keeps stock balances separate between branches while preserving the tenant total', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
    $tenantId = (int) $owner->tenant_id;
    $primaryStore = Store::query()->where('tenant_id', $tenantId)->orderBy('id')->first();
    if (! $primaryStore) {
        $primaryStore = Store::create([
            'tenant_id' => $tenantId,
            'store_uuid' => (string) Str::uuid(),
            'name' => 'Primary Inventory Branch',
            'tax_regime' => 'NON_VAT',
        ]);
    }
    $branchStore = Store::create([
        'tenant_id' => $tenantId,
        'store_uuid' => (string) Str::uuid(),
        'name' => 'Inventory Branch',
        'tax_regime' => 'NON_VAT',
    ]);
    app(TenantContext::class)->run($tenantId, function () use ($primaryStore, $branchStore): void {
        $product = Product::create([
            'name' => 'Shared Catalog Product',
            'selling_price' => 25,
            'stock_qty' => 10,
            'track_inventory' => true,
        ]);
        $inventory = app(StoreInventoryService::class);

        expect($inventory->stockFor($primaryStore, (int) $product->id))->toBe(10.0)
            ->and($inventory->stockFor($branchStore, (int) $product->id))->toBe(0.0)
            ->and($inventory->stockLevelsFor($primaryStore)[(int) $product->id])->toBe(10.0)
            ->and($inventory->stockLevelsFor($branchStore)[(int) $product->id])->toBe(0.0);

        $inventory->change($product, $branchStore, 5);

        expect($inventory->stockFor($primaryStore, (int) $product->id))->toBe(10.0)
            ->and($inventory->stockFor($branchStore, (int) $product->id))->toBe(5.0)
            ->and($inventory->stockLevelsFor($primaryStore)[(int) $product->id])->toBe(10.0)
            ->and($inventory->stockLevelsFor($branchStore)[(int) $product->id])->toBe(5.0);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_qty' => 15]);
    });
});
