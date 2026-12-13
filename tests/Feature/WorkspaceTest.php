<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\TenantWorkspaceService;
use App\Support\TenantContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

test('owner can create and switch to an isolated business workspace under one subscription', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $root = Tenant::query()->findOrFail($owner->tenant_id);
    TenantSubscription::query()->where('tenant_id', $root->id)->update(['plan_code' => 'cloud_premium']);
    $catalogProduct = app(TenantContext::class)->run((int) $root->id, fn (): Product => Product::create([
        'name' => 'Sari-sari only product',
        'selling_price' => 12,
        'stock_qty' => 4,
        'track_inventory' => true,
        'is_active' => true,
    ]));
    $catalogCategory = app(TenantContext::class)->run((int) $root->id, fn (): Category => Category::create([
        'name' => 'Sari-sari only category',
        'slug' => 'sari-sari-only-category',
        'is_active' => true,
    ]));

    $this->actingAs($owner)->post('/workspaces', [
        'name' => 'Coffee Corner',
        'store_mode' => 'cafe',
    ])->assertRedirect('/dashboard')
        ->assertSessionHasNoErrors();

    $workspace = Tenant::query()->where('owner_tenant_id', $root->id)->firstOrFail();
    $this->assertDatabaseHas('stores', [
        'tenant_id' => $workspace->id,
        'name' => 'Coffee Corner',
    ]);
    $this->assertDatabaseHas('store_settings', [
        'tenant_id' => $workspace->id,
        'store_mode' => 'cafe',
        'theme_key' => 'default',
    ]);
    $workspaceSettings = app(TenantContext::class)->run(
        (int) $workspace->id,
        fn (): StoreSetting => StoreSetting::query()->firstOrFail(),
    );
    expect($workspaceSettings->payment_config['cash']['enabled'])->toBeTrue();
    $this->assertDatabaseMissing('tenant_subscriptions', ['tenant_id' => $workspace->id]);

    $this->get('/products')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('pos/Products')
        ->where('storeMode', 'cafe')
        ->has('products', 0)
        ->has('categories', 0));
    $this->assertDatabaseHas('users', [
        'id' => $owner->id,
        'tenant_id' => $root->id,
    ]);
    $this->get('/workspaces')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('usage.workspaces', 2)
        ->where('limits.max_workspaces', null));

    $this->post('/workspaces/switch', [
        'workspace_uuid' => $root->uuid,
        'return_to' => '/products?filter=active',
    ])->assertRedirect('/products?filter=active');
    $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('currentWorkspaceUuid', $root->uuid));
    $this->get('/products')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('pos/Products')
        ->where('products', fn ($products) => $products->contains(
            fn (array $product): bool => $product['name'] === $catalogProduct->name,
        ))
        ->where('categories', fn ($categories) => $categories->contains(
            fn (array $category): bool => $category['name'] === $catalogCategory->name,
        )));

    $this->post('/workspaces/switch', [
        'workspace_uuid' => $workspace->uuid,
        'return_to' => '/products?filter=active',
    ])->assertRedirect('/products?filter=active');
    $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('currentWorkspaceUuid', $workspace->uuid));
    $this->get('/products')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('pos/Products')
        ->has('products', 0));

    $this->post('/workspaces/switch', [
        'workspace_uuid' => $root->uuid,
        'return_to' => 'https://example.com',
    ])->assertRedirect('/dashboard');
});

test('workspace creation rejects business presets unavailable on the account plan', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();

    try {
        app(TenantWorkspaceService::class)->create($owner, 'Pharmacy Workspace', 'specialty_expiry');
        $this->fail('A preset unavailable on the plan must be rejected.');
    } catch (ValidationException $exception) {
        $this->assertArrayHasKey('store_mode', $exception->errors());
    }

    $this->assertDatabaseMissing('tenants', [
        'name' => 'Pharmacy Workspace',
    ]);
});

test('workspace limit is shared by the owner account and other tenants cannot be selected', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $cashier = User::withoutGlobalScopes()->where('email', 'free.cashier@posdemo.test')->firstOrFail();
    $foreignTenant = Tenant::query()->where('slug', 'premium-demo')->firstOrFail();

    $this->actingAs($owner)->postJson('/workspaces', [
        'name' => 'Second Business',
        'store_mode' => 'cafe',
    ])->assertStatus(402)
        ->assertJsonPath('error.limit_key', 'max_workspaces');

    $this->postJson('/workspaces/switch', [
        'workspace_uuid' => $foreignTenant->uuid,
    ])->assertNotFound();

    $this->actingAs($cashier)->postJson('/workspaces', [
        'name' => 'Cashier Business',
        'store_mode' => 'retail',
    ])->assertForbidden();
});

test('counts a new business workspace first store against the Premium location limit', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $root = Tenant::query()->findOrFail($owner->tenant_id);
    TenantSubscription::query()->where('tenant_id', $root->id)->update(['plan_code' => 'cloud_premium']);

    $this->actingAs($owner)->post('/workspaces', [
        'name' => 'Business Two',
        'store_mode' => 'retail',
    ])->assertRedirect('/dashboard')
        ->assertSessionHasNoErrors();
    $this->actingAs($owner)->post('/workspaces', [
        'name' => 'Business Three',
        'store_mode' => 'cafe',
    ])->assertRedirect('/dashboard')
        ->assertSessionHasNoErrors();

    $this->from('/workspaces')->actingAs($owner)->post('/workspaces', [
        'name' => 'Business Four',
        'store_mode' => 'restaurant',
    ])->assertRedirect('/workspaces')
        ->assertSessionHasErrors('max_stores');
});

test('a session falls back to the owner workspace after its selected workspace is removed', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $root = Tenant::query()->findOrFail($owner->tenant_id);
    $workspace = app(TenantWorkspaceService::class)->create($owner, 'Removed Test Workspace', 'retail');
    $workspace->delete();

    $this->actingAs($owner)
        ->withSession(['active_workspace_uuid' => $workspace->uuid])
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('currentWorkspaceUuid', $root->uuid)
            ->where('workspaces', fn ($workspaces) => ! $workspaces->contains(
                'uuid',
                $workspace->uuid,
            )))
        ->assertSessionMissing('active_workspace_uuid');
});
