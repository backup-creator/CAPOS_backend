<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\StoreInventoryService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileBackofficeApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_manage_categories_products_and_initial_store_stock(): void
    {
        $owner = $this->owner();
        $this->setTenant($owner);
        $store = $this->storeFor($owner);
        $token = $this->mobileToken($owner);

        $categoryResponse = $this->withMobileToken($token)->postJson('/api/v1/mobile/categories', [
            'name' => 'Mobile Backoffice',
            'color' => '#16a34a',
        ])->assertCreated()
            ->assertJsonPath('category.color', '#16a34a')
            ->assertJsonPath('category.slug', 'mobile-backoffice');
        $categoryId = $categoryResponse->json('category.id');

        $this->withMobileToken($token)->patchJson("/api/v1/mobile/categories/{$categoryId}", [
            'name' => 'Mobile Catalog',
            'color' => '#2563eb',
        ])->assertOk()
            ->assertJsonPath('category.name', 'Mobile Catalog')
            ->assertJsonPath('category.color', '#2563eb');

        $productResponse = $this->withMobileToken($token)->postJson('/api/v1/mobile/products', [
            'store_uuid' => $store->store_uuid,
            'category_id' => $categoryId,
            'name' => 'Mobile Created Product',
            'sku' => 'MOB-001',
            'barcode' => '880000000001',
            'cost_price' => 12.5,
            'selling_price' => 25,
            'reorder_level' => 3,
            'track_inventory' => true,
            'is_active' => true,
            'stock_qty' => 7,
        ])->assertCreated()
            ->assertJsonPath('product.stock_qty', 7)
            ->assertJsonPath('product.reorder_level', '3.0000');
        $productId = $productResponse->json('product.id');

        $this->assertDatabaseHas('store_inventories', [
            'tenant_id' => $owner->homeTenantId(),
            'store_id' => $store->id,
            'product_id' => $productId,
            'stock_qty' => 7,
        ]);
        $this->assertDatabaseHas('inventory_logs', [
            'store_id' => $store->id,
            'product_id' => $productId,
            'user_id' => $owner->id,
            'type' => 'adjustment',
            'qty_change' => 7,
        ]);

        $this->withMobileToken($token)->patchJson("/api/v1/mobile/products/{$productId}", [
            'selling_price' => 27.5,
            'reorder_level' => 4,
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('product.selling_price', '27.50')
            ->assertJsonPath('product.reorder_level', '4.0000')
            ->assertJsonPath('product.is_active', false);

        $this->withMobileToken($token)->deleteJson("/api/v1/mobile/products/{$productId}")
            ->assertOk();
        $this->withMobileToken($token)->deleteJson("/api/v1/mobile/categories/{$categoryId}")
            ->assertOk();

        $this->assertSoftDeleted('products', ['id' => $productId]);
        $this->assertSoftDeleted('categories', ['id' => $categoryId]);
    }

    public function test_product_creation_and_activation_enforce_starter_sku_limit_and_allow_upgrades(): void
    {
        $owner = $this->owner();
        $this->setTenant($owner);
        $this->setPlan($owner, 'starter_free');
        $token = $this->mobileToken($owner);
        $tenantId = (int) $owner->homeTenantId();

        Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->update(['is_active' => false]);

        for ($index = 1; $index <= 15; $index++) {
            $this->createProduct($owner, 'Starter SKU '.$index);
        }
        $inactiveProduct = $this->createProduct($owner, 'Inactive starter SKU', false);

        $this->withMobileToken($token)->postJson('/api/v1/mobile/products', [
            'name' => 'Over-limit starter SKU',
            'selling_price' => 10,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('sku_limit')
            ->assertJsonPath(
                'errors.sku_limit.0',
                'Cloud Starter Free allows up to 15 active SKUs. Upgrade the workspace plan to create or activate more products.',
            );

        $this->withMobileToken($token)->patchJson("/api/v1/mobile/products/{$inactiveProduct->id}", [
            'is_active' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('sku_limit');

        $this->setPlan($owner, 'cloud_standard');
        $this->withMobileToken($token)->postJson('/api/v1/mobile/products', [
            'name' => 'Upgraded-plan SKU',
            'selling_price' => 10,
        ])->assertCreated();

        $this->withMobileToken($token)->patchJson("/api/v1/mobile/products/{$inactiveProduct->id}", [
            'is_active' => true,
        ])->assertOk()
            ->assertJsonPath('product.is_active', true);
    }

    public function test_owner_can_adjust_stock_atomically_and_inventory_log_records_actor_and_delta(): void
    {
        $owner = $this->owner();
        $this->setTenant($owner);
        $store = $this->storeFor($owner);
        $token = $this->mobileToken($owner);
        $productId = $this->withMobileToken($token)->postJson('/api/v1/mobile/products', [
            'store_uuid' => $store->store_uuid,
            'name' => 'Adjustable Mobile Product',
            'selling_price' => 10,
            'stock_qty' => 5,
        ])->assertCreated()->json('product.id');

        $this->withMobileToken($token)->postJson('/api/v1/mobile/inventory/adjust', [
            'store_uuid' => $store->store_uuid,
            'product_id' => $productId,
            'type' => 'stock_in',
            'quantity' => 3,
            'reason' => 'Supplier delivery',
        ])->assertOk()
            ->assertJsonPath('stock_qty', 8)
            ->assertJsonPath('inventory_log.qty_change', '3.00');

        $this->withMobileToken($token)->postJson('/api/v1/mobile/inventory/adjust', [
            'store_uuid' => $store->store_uuid,
            'product_id' => $productId,
            'type' => 'damage',
            'quantity' => 2,
            'reason' => 'Damaged units',
        ])->assertOk()
            ->assertJsonPath('stock_qty', 6)
            ->assertJsonPath('inventory_log.qty_change', '-2.00');

        $this->withMobileToken($token)->postJson('/api/v1/mobile/inventory/adjust', [
            'store_uuid' => $store->store_uuid,
            'product_id' => $productId,
            'type' => 'set',
            'quantity' => 4,
            'reason' => 'Physical count',
        ])->assertOk()
            ->assertJsonPath('stock_qty', 4)
            ->assertJsonPath('inventory_log.qty_change', '-2.00');

        $this->assertSame(4.0, app(StoreInventoryService::class)->stockFor(
            $store,
            (int) $productId,
        ));
        $this->assertDatabaseHas('inventory_logs', [
            'store_id' => $store->id,
            'product_id' => $productId,
            'user_id' => $owner->id,
            'type' => 'set',
            'qty_change' => -2,
            'qty_after' => 4,
            'notes' => 'Physical count',
        ]);
    }

    public function test_owner_can_manage_staff_and_pos_pins_update_mobile_verifier_immediately(): void
    {
        $owner = $this->owner();
        $this->setTenant($owner);
        $store = $this->storeFor($owner);
        $token = $this->mobileToken($owner);

        $this->withMobileToken($token)->getJson('/api/v1/mobile/staff')
            ->assertOk()
            ->assertJsonFragment([
                'store_uuid' => $store->store_uuid,
                'name' => $store->name,
            ]);

        $staffResponse = $this->withMobileToken($token)->postJson('/api/v1/mobile/staff', [
            'name' => 'Mobile Manager',
            'email' => 'mobile-manager@example.test',
            'role' => 'manager',
            'password' => 'DemoPass123!',
            'is_active' => true,
            'store_uuids' => [$store->store_uuid],
            'manager_pin' => '8642',
            'pos_pin' => '7531',
        ])->assertCreated()
            ->assertJsonPath('staff.name', 'Mobile Manager')
            ->assertJsonPath('staff.has_manager_pin', true)
            ->assertJsonPath('staff.has_pos_pin', true);
        $staffId = $staffResponse->json('staff.id');
        $this->assertStringNotContainsString('pin_hash', $staffResponse->getContent());
        $this->assertStringNotContainsString('pos_pin_salt', $staffResponse->getContent());

        $this->withMobileToken($token)->patchJson("/api/v1/mobile/staff/{$staffId}", [
            'name' => 'Updated Mobile Manager',
            'email' => 'mobile-manager@example.test',
            'role' => 'manager',
            'is_active' => true,
        ])->assertOk()
            ->assertJsonPath('staff.name', 'Updated Mobile Manager')
            ->assertJsonPath('staff.store_uuids.0', $store->store_uuid);

        $this->withMobileToken($token)->patchJson("/api/v1/mobile/staff/{$staffId}/pin", [
            'manager_pin' => '9753',
            'pos_pin' => '6420',
        ])->assertOk()
            ->assertJsonPath('staff.has_manager_pin', true)
            ->assertJsonPath('staff.has_pos_pin', true);

        $staff = User::withoutGlobalScopes()->findOrFail($staffId);
        $this->assertTrue(Hash::check('9753', (string) $staff->pin_hash));
        $this->assertTrue(Hash::check('6420', (string) $staff->pos_pin_hash));

        $verification = $this->withMobileToken($token)->postJson('/api/v1/mobile/pin/verify', [
            'pin' => '6420',
            'user_id' => $staffId,
        ])->assertOk()
            ->assertJsonPath('matches.0.user.id', $staffId);
        $verifier = $verification->json('matches.0.offline_verifier');
        $this->assertSame(hash('sha256', $verifier['salt'].':6420'), $verifier['hash']);

        $bootstrap = $this->withMobileToken($token)->getJson('/api/v1/mobile/bootstrap')->assertOk();
        $this->assertSame(
            $verifier,
            collect($bootstrap->json('staff'))->firstWhere('id', $staffId)['offline_verifier'],
        );
        $this->assertStringNotContainsString('pin_hash', $bootstrap->getContent());
    }

    public function test_staff_creation_and_activation_enforce_starter_seat_limit_and_allow_upgrades(): void
    {
        $owner = $this->owner();
        $this->setTenant($owner);
        $this->setPlan($owner, 'starter_free');
        $store = $this->storeFor($owner);
        $token = $this->mobileToken($owner);
        $inactiveStaff = $this->createInactiveStaff($owner);

        $this->withMobileToken($token)->postJson('/api/v1/mobile/staff', [
            'name' => 'Over-limit Staff',
            'email' => 'over-limit-staff@example.test',
            'role' => 'tenant_user',
            'password' => 'DemoPass123!',
            'is_active' => true,
            'store_uuids' => [$store->store_uuid],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('user_limit')
            ->assertJsonPath(
                'errors.user_limit.0',
                'Cloud Starter Free allows up to 3 staff seats. Upgrade the workspace plan to add or activate more staff.',
            );

        $this->withMobileToken($token)->patchJson("/api/v1/mobile/staff/{$inactiveStaff->id}", [
            'name' => $inactiveStaff->name,
            'email' => $inactiveStaff->email,
            'role' => $inactiveStaff->role,
            'is_active' => true,
            'store_uuids' => [$store->store_uuid],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('user_limit');

        $this->setPlan($owner, 'cloud_premium');
        $this->withMobileToken($token)->patchJson("/api/v1/mobile/staff/{$inactiveStaff->id}", [
            'name' => $inactiveStaff->name,
            'email' => $inactiveStaff->email,
            'role' => $inactiveStaff->role,
            'is_active' => true,
            'store_uuids' => [$store->store_uuid],
        ])->assertOk()
            ->assertJsonPath('staff.is_active', true);

        $this->withMobileToken($token)->postJson('/api/v1/mobile/staff', [
            'name' => 'Upgraded-plan Staff',
            'email' => 'upgraded-plan-staff@example.test',
            'role' => 'tenant_user',
            'password' => 'DemoPass123!',
            'is_active' => true,
            'store_uuids' => [$store->store_uuid],
        ])->assertCreated();
    }

    public function test_cashier_has_no_backoffice_capabilities_and_all_backoffice_writes_are_forbidden(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $cashier = User::withoutGlobalScopes()
            ->where('email', 'standard.cashier@posdemo.test')
            ->firstOrFail();
        $this->setTenant($cashier);
        $category = Category::query()->firstOrFail();
        $product = Product::query()->firstOrFail();
        $owner = $this->owner();
        $manager = User::query()->where('tenant_id', $cashier->homeTenantId())
            ->where('role', 'manager')
            ->first();
        $targetUser = $manager ?? $owner;
        $store = $this->storeFor($cashier);
        $token = $this->mobileToken($cashier);

        $this->withMobileToken($token)->getJson('/api/v1/mobile/bootstrap')
            ->assertOk()
            ->assertJsonPath('permissions.can_manage_catalog', false)
            ->assertJsonPath('permissions.can_adjust_stock', false)
            ->assertJsonPath('permissions.can_manage_staff', false);

        $this->withMobileToken($token)->getJson('/api/v1/mobile/staff')->assertForbidden();
        $this->withMobileToken($token)->postJson('/api/v1/mobile/categories', [])->assertForbidden();
        $this->withMobileToken($token)->patchJson("/api/v1/mobile/categories/{$category->id}", [])->assertForbidden();
        $this->withMobileToken($token)->deleteJson("/api/v1/mobile/categories/{$category->id}")->assertForbidden();
        $this->withMobileToken($token)->postJson('/api/v1/mobile/products', [])->assertForbidden();
        $this->withMobileToken($token)->patchJson("/api/v1/mobile/products/{$product->id}", [])->assertForbidden();
        $this->withMobileToken($token)->deleteJson("/api/v1/mobile/products/{$product->id}")->assertForbidden();
        $this->withMobileToken($token)->postJson('/api/v1/mobile/inventory/adjust', [])->assertForbidden();
        $this->withMobileToken($token)->postJson('/api/v1/mobile/staff', [])->assertForbidden();
        $this->withMobileToken($token)->patchJson("/api/v1/mobile/staff/{$targetUser->id}", [])->assertForbidden();
        $this->withMobileToken($token)->patchJson("/api/v1/mobile/staff/{$targetUser->id}/pin", [])->assertForbidden();
    }

    public function test_cross_tenant_records_and_unassigned_store_mutations_are_not_found(): void
    {
        $owner = $this->owner();
        $this->setTenant($owner);
        $store = $this->storeFor($owner);
        $token = $this->mobileToken($owner);
        $foreignStore = Store::query()->where('tenant_id', '!=', $owner->homeTenantId())->firstOrFail();
        $foreignProductId = Product::withoutGlobalScopes()
            ->where('tenant_id', '!=', $owner->homeTenantId())
            ->value('id');

        $this->withMobileToken($token)->patchJson("/api/v1/mobile/products/{$foreignProductId}", [
            'name' => 'Must not update',
        ])->assertNotFound();

        $productId = $this->withMobileToken($token)->postJson('/api/v1/mobile/products', [
            'store_uuid' => $store->store_uuid,
            'name' => 'Scoped stock product',
            'selling_price' => 1,
        ])->assertCreated()->json('product.id');

        $this->withMobileToken($token)->postJson('/api/v1/mobile/inventory/adjust', [
            'store_uuid' => $foreignStore->store_uuid,
            'product_id' => $productId,
            'type' => 'stock_in',
            'quantity' => 1,
            'reason' => 'Must not reach foreign store',
        ])->assertNotFound();

        $this->withMobileToken($token)->postJson('/api/v1/mobile/inventory/adjust', [
            'store_uuid' => $store->store_uuid,
            'product_id' => $foreignProductId,
            'type' => 'stock_in',
            'quantity' => 1,
            'reason' => 'Must not reach foreign product',
        ])->assertNotFound();

        $otherStore = Store::query()->create([
            'tenant_id' => $owner->homeTenantId(),
            'store_uuid' => (string) Str::uuid(),
            'name' => 'Manager restricted branch',
            'tax_regime' => 'NON_VAT',
        ]);
        $manager = app(TenantContext::class)->run((int) $owner->homeTenantId(), function () use ($store, $owner): User {
            $manager = User::query()->create([
                'name' => 'Restricted Branch Manager',
                'email' => 'restricted-branch-manager@example.test',
                'password' => 'DemoPass123!',
                'role' => 'manager',
                'is_active' => true,
            ]);
            $manager->stores()->attach($store->id, ['tenant_id' => $owner->homeTenantId()]);

            return $manager;
        });
        $managerToken = $this->mobileToken($manager);
        $this->withMobileToken($managerToken)->getJson('/api/v1/mobile/bootstrap')
            ->assertOk()
            ->assertJsonPath('permissions.can_manage_catalog', true)
            ->assertJsonPath('permissions.can_adjust_stock', true)
            ->assertJsonPath('permissions.can_manage_staff', false);
        $this->withMobileToken($managerToken)->getJson('/api/v1/mobile/staff')->assertForbidden();

        $this->withMobileToken($managerToken)->postJson('/api/v1/mobile/categories', [
            'name' => 'Manager-created category',
            'color' => '#0f766e',
        ])->assertCreated();
        $managerProductId = $this->withMobileToken($managerToken)->postJson('/api/v1/mobile/products', [
            'store_uuid' => $store->store_uuid,
            'name' => 'Manager-created product',
            'selling_price' => 2,
            'stock_qty' => 1,
        ])->assertCreated()->json('product.id');
        $this->withMobileToken($managerToken)->postJson('/api/v1/mobile/inventory/adjust', [
            'store_uuid' => $store->store_uuid,
            'product_id' => $managerProductId,
            'type' => 'stock_in',
            'quantity' => 1,
            'reason' => 'Manager stock-in',
        ])->assertOk()->assertJsonPath('stock_qty', 2);

        $this->withMobileToken($managerToken)->postJson('/api/v1/mobile/inventory/adjust', [
            'store_uuid' => $otherStore->store_uuid,
            'product_id' => $productId,
            'type' => 'stock_in',
            'quantity' => 1,
            'reason' => 'Unassigned branch',
        ])->assertNotFound();
    }

    private function owner(): User
    {
        return User::withoutGlobalScopes()
            ->where('email', 'standard.admin@posdemo.test')
            ->firstOrFail();
    }

    private function storeFor(User $user): Store
    {
        return Store::query()
            ->where('tenant_id', $user->homeTenantId())
            ->orderBy('id')
            ->firstOrFail();
    }

    private function setPlan(User $owner, string $planCode): void
    {
        TenantSubscription::query()->updateOrCreate(
            ['tenant_id' => $owner->homeTenantId()],
            [
                'plan_code' => $planCode,
                'billing_cycle' => 'monthly',
                'status' => 'active',
            ],
        );
    }

    private function createProduct(User $owner, string $name, bool $isActive = true): Product
    {
        return app(TenantContext::class)->run((int) $owner->homeTenantId(), fn (): Product => Product::query()->create([
            'name' => $name,
            'sku' => Str::slug($name),
            'cost_price' => 1,
            'selling_price' => 2,
            'stock_qty' => 0,
            'low_stock_threshold' => 0,
            'unit_name' => 'pcs',
            'units_per_purchase' => 1,
            'is_active' => $isActive,
        ]));
    }

    private function createInactiveStaff(User $owner): User
    {
        return app(TenantContext::class)->run((int) $owner->homeTenantId(), fn (): User => User::query()->create([
            'name' => 'Inactive Starter Staff',
            'email' => 'inactive-starter-staff@example.test',
            'password' => Hash::make('DemoPass123!'),
            'role' => 'tenant_user',
            'is_active' => false,
        ]));
    }

    private function setTenant(User $user): void
    {
        app(TenantContext::class)->set((int) $user->homeTenantId());
    }

    private function mobileToken(User $user): string
    {
        app(TenantContext::class)->set(null);
        Auth::forgetGuards();

        return $this->postJson('/api/v1/mobile/auth/login', [
            'email' => $user->email,
            'password' => 'DemoPass123!',
            'device_name' => 'backoffice-test-'.Str::random(8),
        ])->assertOk()->json('token');
    }

    private function withMobileToken(string $token): static
    {
        Auth::forgetGuards();

        return $this->withToken($token);
    }
}
