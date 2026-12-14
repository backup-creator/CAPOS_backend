<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryLog;
use App\Models\Modifier;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shift;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PosPinService;
use App\Services\TenantMediaService;
use App\Support\TenantContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PosApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_owner_can_log_in_to_the_admin_panel(): void
    {
        $this->post('/login', [
            'email' => 'free.admin@posdemo.test',
            'password' => 'DemoPass123!',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticated();
    }

    public function test_api_login_and_delta_pull_return_store_and_staff_data(): void
    {
        $login = $this->postJson('/api/auth/login', [
            'email' => 'standard.admin@posdemo.test',
            'password' => 'DemoPass123!',
            'device_name' => 'test-device',
        ])->assertOk()->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'role'], 'store_settings']);

        app(TenantContext::class)->set(null);
        $pull = $this->withToken($login->json('token'))->getJson('/api/sync/pull')
            ->assertOk()
            ->assertJsonPath('store_settings.store_name', 'Demo Kape & Eatery')
            ->assertJsonStructure(['categories', 'products', 'product_variants', 'modifiers', 'synced_at']);

        $owner = collect($pull->json('staff'))->firstWhere('name', 'Demo Kape & Eatery Owner');
        $this->assertArrayNotHasKey('pin_hash', $owner);
        app(TenantContext::class)->set((int) Tenant::query()->where('slug', 'standard-demo')->value('id'));
    }

    public function test_pos_pins_can_be_set_by_users_and_tenant_admins_without_exposing_hashes(): void
    {
        $tenantId = (int) Tenant::query()->where('slug', 'free-demo')->value('id');
        app(TenantContext::class)->set($tenantId);
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        $cashier = User::withoutGlobalScopes()->where('email', 'free.cashier@posdemo.test')->firstOrFail();

        $this->actingAs($admin)->put('/users/'.$cashier->id, [
            'name' => $cashier->name,
            'email' => $cashier->email,
            'role' => 'tenant_user',
            'password' => '',
            'pin' => '',
            'clear_pin' => false,
            'pos_pin' => '2222',
            'clear_pos_pin' => false,
            'is_active' => true,
            'commission_rate' => 0,
        ])->assertRedirect();
        $this->assertTrue(Hash::check('2222', $cashier->fresh()->pos_pin_hash));
        $this->assertNotEmpty($cashier->fresh()->pos_pin_salt);

        $this->actingAs($cashier)->post('/settings/profile/pos-pin', [
            'pos_pin' => '7654',
            'pos_pin_confirmation' => '7654',
        ])->assertRedirect('/settings/profile');
        $this->assertTrue(Hash::check('7654', $cashier->fresh()->pos_pin_hash));

        $token = $this->postJson('/api/auth/login', [
            'email' => $cashier->email,
            'password' => 'DemoPass123!',
        ])->assertOk()->json('token');

        $verified = $this->withToken($token)->postJson('/api/pos/pin/verify', ['pin' => '7654'])
            ->assertOk()
            ->assertJsonPath('matches.0.user.id', $cashier->id)
            ->assertJsonMissingPath('matches.0.user.pos_pin_hash')
            ->assertJsonMissingPath('matches.0.user.pos_pin_salt');
        $salt = $cashier->fresh()->pos_pin_salt;
        $this->assertSame([
            'user' => $cashier->only(['id', 'name', 'role']),
            'offline_verifier' => [
                'salt' => $salt,
                'hash' => hash('sha256', $salt.':7654'),
            ],
        ], $verified->json('matches.0'));

        $this->withToken($token)->postJson('/api/pos/pin/verify', ['pin' => '0000'])->assertUnprocessable();
    }

    public function test_tenant_admin_pos_pin_can_be_updated_with_an_empty_store_list(): void
    {
        $tenantId = (int) Tenant::query()->where('slug', 'free-demo')->value('id');
        app(TenantContext::class)->set($tenantId);
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();

        $this->actingAs($admin)->from('/users')->put('/users/'.$admin->id, [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => 'tenant_admin',
            'password' => '',
            'pin' => '',
            'clear_pin' => false,
            'pos_pin' => '8642',
            'clear_pos_pin' => false,
            'is_active' => true,
            'commission_rate' => 0,
            'store_uuids' => [],
        ])->assertRedirect('/users')
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('8642', $admin->fresh()->pos_pin_hash));
    }

    public function test_users_page_exposes_pin_status_without_exposing_hashes(): void
    {
        $tenantId = (int) Tenant::query()->where('slug', 'free-demo')->value('id');
        app(TenantContext::class)->set($tenantId);
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        $manager = User::create([
            'name' => 'PIN Status Manager',
            'email' => 'pin-status-manager@example.test',
            'password' => 'DemoPass123!',
            'role' => 'manager',
            'pin_hash' => Hash::make('726419'),
            'pos_pin_hash' => Hash::make('396174'),
            'is_active' => true,
        ]);

        $this->actingAs($admin)->get('/users')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('pos/Users')
                ->where('users', function ($users) use ($manager): bool {
                    $serializedManager = collect($users)->firstWhere('id', $manager->id);

                    return is_array($serializedManager)
                        && $serializedManager['has_pin'] === true
                        && $serializedManager['has_pos_pin'] === true
                        && ! array_key_exists('pin_hash', $serializedManager)
                        && ! array_key_exists('pos_pin_hash', $serializedManager);
                }));
    }

    public function test_tenant_user_cannot_retain_or_set_a_manager_pin(): void
    {
        $tenantId = (int) Tenant::query()->where('slug', 'free-demo')->value('id');
        app(TenantContext::class)->set($tenantId);
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        $staff = User::create([
            'name' => 'Regular Staff With Legacy PIN',
            'email' => 'regular-staff-pin@example.test',
            'password' => 'DemoPass123!',
            'role' => 'tenant_user',
            'pin_hash' => Hash::make('135792'),
            'is_active' => true,
        ]);

        $this->actingAs($admin)->from('/users')->put('/users/'.$staff->id, [
            'name' => $staff->name,
            'email' => $staff->email,
            'role' => 'tenant_user',
            'password' => '',
            'pin' => '864209',
            'clear_pin' => false,
            'is_active' => true,
        ])->assertRedirect('/users')
            ->assertSessionHasNoErrors();

        $this->assertNull($staff->fresh()->pin_hash);
    }

    public function test_duplicate_manager_and_pos_pins_return_field_validation_errors(): void
    {
        $tenantId = (int) Tenant::query()->where('slug', 'free-demo')->value('id');
        app(TenantContext::class)->set($tenantId);
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        User::create([
            'name' => 'PIN Holder',
            'email' => 'duplicate-pin-holder@example.test',
            'password' => 'DemoPass123!',
            'role' => 'manager',
            'pin_hash' => Hash::make('726419'),
            'pos_pin_hash' => Hash::make('396174'),
            'is_active' => true,
        ]);
        $target = User::create([
            'name' => 'PIN Target',
            'email' => 'duplicate-pin-target@example.test',
            'password' => 'DemoPass123!',
            'role' => 'manager',
            'is_active' => true,
        ]);

        $this->actingAs($admin)->from('/users')->put('/users/'.$target->id, [
            'name' => 'Updated PIN Target',
            'email' => $target->email,
            'role' => 'manager',
            'password' => '',
            'pin' => '726419',
            'pos_pin' => '396174',
            'is_active' => true,
        ])->assertRedirect('/users')
            ->assertSessionHasErrors([
                'pin' => 'This Manager PIN is already assigned to another active user.',
                'pos_pin' => 'This POS PIN is already assigned to another active user.',
            ]);

        $freshTarget = $target->fresh();
        $this->assertSame('PIN Target', $freshTarget->name);
        $this->assertNull($freshTarget->pin_hash);
        $this->assertNull($freshTarget->pos_pin_hash);
    }

    public function test_a_user_can_save_their_own_existing_pins_when_updating_other_details(): void
    {
        $tenantId = (int) Tenant::query()->where('slug', 'free-demo')->value('id');
        app(TenantContext::class)->set($tenantId);
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        $manager = User::create([
            'name' => 'Existing PIN Manager',
            'email' => 'existing-pin-manager@example.test',
            'password' => 'DemoPass123!',
            'role' => 'manager',
            'pin_hash' => Hash::make('726419'),
            'pos_pin_hash' => Hash::make('396174'),
            'is_active' => true,
        ]);

        $this->actingAs($admin)->from('/users')->put('/users/'.$manager->id, [
            'name' => 'Updated Existing PIN Manager',
            'email' => $manager->email,
            'role' => 'manager',
            'password' => '',
            'pin' => '726419',
            'pos_pin' => '396174',
            'is_active' => true,
        ])->assertRedirect('/users')
            ->assertSessionHasNoErrors();

        $this->assertSame('Updated Existing PIN Manager', $manager->fresh()->name);
        $this->assertTrue(Hash::check('726419', $manager->fresh()->pin_hash));
        $this->assertTrue(Hash::check('396174', $manager->fresh()->pos_pin_hash));
    }

    public function test_pos_shifts_require_a_pin_and_online_sales_require_an_open_shift(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        $product = Product::query()->where('name', 'Bottled Water 500ml')->firstOrFail();
        app(TenantContext::class)->set(null);

        $token = $this->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'DemoPass123!',
        ])->assertOk()->json('token');
        $shiftUuid = (string) Str::uuid();

        $this->withToken($token)->postJson('/api/pos/shifts/start', [
            'uuid' => $shiftUuid,
            'pin' => '0000',
            'opening_cash' => 100,
        ])->assertUnprocessable();

        $this->withToken($token)->postJson('/api/pos/shifts/start', [
            'uuid' => $shiftUuid,
            'pin' => '123456',
            'opening_cash' => 100,
        ])->assertCreated()
            ->assertJsonPath('shift.cashier_id', $admin->id)
            ->assertJsonPath('shift.expected_cash', '100.00');

        $this->withToken($token)->postJson('/api/pos/shifts/'.$shiftUuid.'/end', [
            'pin' => '0000',
            'actual_cash' => 95,
        ])->assertUnprocessable();

        $this->withToken($token)->postJson('/api/pos/shifts/'.$shiftUuid.'/end', [
            'pin' => '123456',
            'actual_cash' => 95,
        ])->assertOk()
            ->assertJsonPath('shift.expected_cash', '100.00')
            ->assertJsonPath('shift.short_over', '-5.00')
            ->assertJsonPath('digital_payment_total', '0.00');

        $saleUuid = (string) Str::uuid();
        $total = (float) $product->selling_price;
        $response = $this->withToken($token)->postJson('/api/sync/push', ['sales' => [[
            'uuid' => $saleUuid,
            'shift_uuid' => $shiftUuid,
            'order_number' => 'CLOSED-SHIFT-ONLINE',
            'subtotal' => $total,
            'discount_amount' => 0,
            'grand_total' => $total,
            'sold_at' => now()->toIso8601String(),
            'offline_queued' => false,
            'sale_items' => [[
                'uuid' => (string) Str::uuid(),
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => 1,
                'unit_cost' => $product->cost_price,
                'unit_price' => $product->selling_price,
                'line_total' => $total,
            ]],
            'payments' => [[
                'uuid' => (string) Str::uuid(),
                'method' => 'cash',
                'amount' => $total,
                'amount_tendered' => $total,
                'change_amount' => 0,
                'paid_at' => now()->toIso8601String(),
            ]],
        ]]]);
        $response->assertOk()
            ->assertJsonPath('errors.sales.0.uuid', $saleUuid)
            ->assertJsonPath('errors.sales.0.message', 'Open a shift before completing an online sale.');
        $this->assertDatabaseMissing('sales', ['uuid' => $saleUuid]);
    }

    public function test_cashier_lands_on_the_pos_terminal_and_syncs_with_its_web_session(): void
    {
        $this->post('/login', [
            'email' => 'free.cashier@posdemo.test',
            'password' => 'DemoPass123!',
        ])->assertRedirect('/pos/terminal');

        $this->get('/pos/terminal')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('pos/Terminal')
                ->where('userRole', 'tenant_user')
                ->has('products')
                ->has('categories'));

        $this->getJson('/pos/terminal/sync/pull')
            ->assertOk()
            ->assertJsonStructure(['products', 'categories', 'synced_at']);

        $this->postJson('/pos/terminal/sync/push', ['shifts' => [], 'cash_movements' => [], 'sales' => []])
            ->assertOk()
            ->assertJsonPath('synced_uuids.sales', []);
    }

    public function test_terminal_sync_pull_accepts_the_selected_store_for_a_multi_store_owner(): void
    {
        $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
        $tenantId = (int) $owner->homeTenantId();
        $store = app(TenantContext::class)->run($tenantId, fn (): Store => Store::create([
            'tenant_id' => $tenantId,
            'store_uuid' => (string) Str::uuid(),
            'name' => 'Terminal Pull Branch',
            'tax_regime' => 'NON_VAT',
        ]));

        $this->actingAs($owner)
            ->getJson('/pos/terminal/sync/pull?store_uuid='.$store->store_uuid)
            ->assertOk()
            ->assertJsonStructure(['products', 'categories', 'synced_at']);
    }

    public function test_product_edits_accept_method_spoofed_form_posts(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);
        $category = Category::create([
            'name' => 'Product Edit Category',
            'slug' => 'product-edit-category',
            'color' => '#dc2626',
            'is_active' => true,
        ]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Product Before Edit',
            'cost_price' => 0,
            'selling_price' => 10,
            'stock_qty' => 0,
            'low_stock_threshold' => 5,
            'unit_name' => 'pcs',
            'units_per_purchase' => 1,
            'track_inventory' => true,
            'is_active' => true,
        ]);

        $this->actingAs($admin)->from('/products')->post('/products/'.$product->id, [
            '_method' => 'put',
            'category_id' => $category->id,
            'name' => 'Product After Edit',
            'cost_price' => 0,
            'selling_price' => 10000,
            'stock_qty' => 0,
            'low_stock_threshold' => 5,
            'unit_name' => 'pcs',
            'units_per_purchase' => 1,
            'track_inventory' => true,
            'is_active' => true,
        ])->assertRedirect('/products')
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'category_id' => $category->id,
            'name' => 'Product After Edit',
            'selling_price' => 10000,
        ]);
    }

    public function test_sync_pull_includes_deleted_variant_and_modifier_tombstones(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);
        $product = Product::query()->where('name', 'Bottled Water 500ml')->firstOrFail();
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Temporary Pack',
            'cost_price' => 10,
            'selling_price' => 15,
            'is_active' => true,
        ]);
        $modifier = Modifier::create([
            'name' => 'Temporary Add-on',
            'additional_price' => 5,
            'is_active' => true,
        ]);
        $product->modifiers()->attach($modifier->id, ['tenant_id' => $tenant->id]);
        $lastSyncedAt = '2020-01-01T00:00:00+00:00';

        $this->actingAs($admin)->delete('/variants/'.$variant->id)->assertRedirect();
        $this->delete('/modifiers/'.$modifier->id)->assertRedirect();
        $this->assertSoftDeleted('product_variants', ['id' => $variant->id]);
        $this->assertSoftDeleted('modifiers', ['id' => $modifier->id]);
        app(TenantContext::class)->set(null);

        $token = $this->postJson('/api/auth/login', [
            'email' => $admin->email,
            'password' => 'DemoPass123!',
        ])->assertOk()->json('token');
        $response = $this->withToken($token)
            ->getJson('/api/sync/pull?last_synced_at='.urlencode($lastSyncedAt))
            ->assertOk();

        $variantTombstone = collect($response->json('product_variants'))->firstWhere('id', $variant->id);
        $modifierTombstone = collect($response->json('modifiers'))->firstWhere('id', $modifier->id);
        $this->assertNotNull($variantTombstone['deleted_at'] ?? null);
        $this->assertNotNull($modifierTombstone['deleted_at'] ?? null);
    }

    public function test_sync_pull_includes_records_equal_to_the_sync_cursor(): void
    {
        $tenantId = (int) Tenant::query()->where('slug', 'standard-demo')->value('id');
        app(TenantContext::class)->set($tenantId);
        $productId = (int) DB::table('products')
            ->where('tenant_id', $tenantId)
            ->where('name', 'Bottled Water 500ml')
            ->value('id');
        $cursor = '2030-01-02T03:04:05+00:00';
        DB::table('products')->where('id', $productId)->update(['updated_at' => '2030-01-02 03:04:05']);

        app(TenantContext::class)->set(null);
        $token = $this->postJson('/api/auth/login', [
            'email' => 'standard.admin@posdemo.test',
            'password' => 'DemoPass123!',
        ])->assertOk()->json('token');

        $response = $this->withToken($token)
            ->getJson('/api/sync/pull?last_synced_at='.urlencode($cursor))
            ->assertOk();

        $this->assertTrue(collect($response->json('products'))->contains('id', $productId));
    }

    public function test_shift_summary_does_not_expose_loaded_sales_or_cost_details(): void
    {
        app(TenantContext::class)->set((int) Tenant::query()->where('slug', 'standard-demo')->value('id'));
        $shift = Shift::query()->where('uuid', 'standard-demo-sample-shift')->firstOrFail();
        $user = User::withoutGlobalScopes()->where('email', 'standard.cashier@posdemo.test')->firstOrFail();
        app(TenantContext::class)->set(null);

        $token = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'DemoPass123!',
        ])->assertOk()->json('token');

        $response = $this->withToken($token)
            ->getJson('/api/shifts/'.$shift->uuid.'/summary')
            ->assertOk()
            ->assertJsonPath('reading', 'X-Reading')
            ->assertJsonMissingPath('shift.sales')
            ->assertJsonMissingPath('shift.cashier');

        $this->assertStringNotContainsString('unit_cost', $response->getContent());
        $this->assertStringNotContainsString('total_cost', $response->getContent());
    }

    public function test_reseeding_does_not_deduct_the_sample_sale_inventory_twice(): void
    {
        $tenantId = (int) Tenant::query()->where('slug', 'standard-demo')->value('id');
        app(TenantContext::class)->set($tenantId);
        $product = Product::query()->where('name', 'Bottled Water 500ml')->firstOrFail();
        $stockBefore = (float) $product->stock_qty;
        $logsBefore = InventoryLog::query()->where('reference_uuid', 'standard-demo-sample-sale')->count();

        $this->seed(DatabaseSeeder::class);

        app(TenantContext::class)->set($tenantId);
        $this->assertSame($stockBefore, (float) $product->fresh()->stock_qty);
        $this->assertSame(
            $logsBefore,
            InventoryLog::query()->where('reference_uuid', 'standard-demo-sample-sale')->count(),
        );
    }

    public function test_retried_sale_uuid_only_deducts_inventory_once(): void
    {
        $tenantId = Tenant::query()->where('slug', 'standard-demo')->value('id');
        app(TenantContext::class)->set((int) $tenantId);
        $salesBefore = Sale::count();
        $itemsBefore = SaleItem::count();
        $paymentsBefore = Payment::count();
        $logsBefore = InventoryLog::count();
        $user = User::create([
            'name' => 'Test Cashier',
            'email' => 'cashier@example.test',
            'password' => Hash::make('password'),
            'role' => 'tenant_user',
            'pin_hash' => Hash::make('1234'),
            'is_active' => true,
        ]);
        $store = Store::query()->where('tenant_id', $tenantId)->orderBy('id')->firstOrFail();
        $user->stores()->attach($store->id, ['tenant_id' => $tenantId]);
        User::create([
            'name' => 'Store Owner',
            'email' => 'owner@example.test',
            'password' => Hash::make('password'),
            'role' => 'tenant_admin',
            'pin_hash' => Hash::make('1234'),
            'is_active' => true,
            ...app(PosPinService::class)->pinAttributesFor('1234'),
        ]);
        $product = Product::create([
            'name' => 'Test Water',
            'cost_price' => 5,
            'selling_price' => 10,
            'stock_qty' => 10,
            'low_stock_threshold' => 2,
            'unit_name' => 'bottle',
            'units_per_purchase' => 1,
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $shiftUuid = (string) Str::uuid();
        $saleUuid = (string) Str::uuid();
        $shift = Shift::create([
            'uuid' => $shiftUuid,
            'cashier_id' => $user->id,
            'opened_at' => now(),
            'opening_cash' => 100,
            'closed_at' => now()->addMinute(),
            'actual_cash' => 120,
            'status' => 'closed',
            'is_v15_immutable' => false,
        ]);

        app(TenantContext::class)->set(null);
        $token = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->json('token');

        $payload = [
            'sales' => [[
                'uuid' => $saleUuid,
                'shift_uuid' => $shiftUuid,
                'order_number' => 'T-0001',
                'subtotal' => 20,
                'discount_amount' => 0,
                'grand_total' => 20,
                'total_cost' => 10,
                'sold_at' => now()->toIso8601String(),
                'sale_items' => [[
                    'uuid' => (string) Str::uuid(),
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => 2,
                    'unit_cost' => 5,
                    'unit_price' => 10,
                    'line_total' => 20,
                ]],
                'payments' => [[
                    'uuid' => (string) Str::uuid(),
                    'method' => 'cash',
                    'amount' => 20,
                    'amount_tendered' => 20,
                    'change_amount' => 0,
                    'paid_at' => now()->toIso8601String(),
                ]],
            ]],
        ];

        $this->withToken($token)->postJson('/api/sync/push', $payload)
            ->assertOk()
            ->assertJsonPath('synced_uuids.sales.0', $saleUuid)
            ->assertJsonPath("shift_summaries.{$shiftUuid}.total_cash_sales", '20.00')
            ->assertJsonPath('errors.sales', []);

        $this->withToken($token)->postJson('/api/sync/push', $payload)
            ->assertOk()
            ->assertJsonPath('synced_uuids.sales.0', $saleUuid)
            ->assertJsonPath('errors.sales', []);

        app(TenantContext::class)->set((int) $tenantId);
        $this->assertSame($salesBefore + 1, DB::table('sales')->where('tenant_id', $tenantId)->count());
        $this->assertSame($itemsBefore + 1, DB::table('sale_items')->where('tenant_id', $tenantId)->count());
        $this->assertSame($paymentsBefore + 1, DB::table('payments')->where('tenant_id', $tenantId)->count());
        $this->assertSame($logsBefore + 1, DB::table('inventory_logs')->where('tenant_id', $tenantId)->count());
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_qty' => 8]);
        $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'total_cash_sales' => 20]);
        $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'expected_cash' => 120, 'short_over' => 0]);

        $voidPayload = $payload;
        $voidPayload['sales'][0]['status'] = 'voided';
        $voidPayload['sales'][0]['void_reason'] = 'Duplicate order';
        $voidPayload['sales'][0]['manager_pin'] = '0000';
        $this->withToken($token)->postJson('/api/sync/push', $voidPayload)
            ->assertOk()
            ->assertJsonPath('synced_uuids.sales', [])
            ->assertJsonPath('errors.sales.0.uuid', $saleUuid);
        $this->assertDatabaseHas('sales', ['uuid' => $saleUuid, 'status' => 'completed']);

        $voidPayload['sales'][0]['manager_pin'] = '1234';
        $this->withToken($token)->postJson('/api/sync/push', $voidPayload)
            ->assertOk()
            ->assertJsonPath('synced_uuids.sales.0', $saleUuid)
            ->assertJsonPath('errors.sales', []);
        $this->withToken($token)->postJson('/api/sync/push', $voidPayload)
            ->assertOk()
            ->assertJsonPath('synced_uuids.sales.0', $saleUuid)
            ->assertJsonPath('errors.sales', []);

        $this->assertSame($salesBefore + 1, DB::table('sales')->where('tenant_id', $tenantId)->count());
        $this->assertSame($logsBefore + 2, DB::table('inventory_logs')->where('tenant_id', $tenantId)->count());
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_qty' => 10]);
        $this->assertDatabaseHas('sales', ['uuid' => $saleUuid, 'status' => 'voided', 'void_reason' => 'Duplicate order']);
        $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'total_cash_sales' => 0]);
        $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'expected_cash' => 100, 'short_over' => 20]);
    }

    public function test_stock_in_history_includes_the_user_who_recorded_the_movement(): void
    {
        $owner = User::create([
            'name' => 'Store Owner',
            'email' => 'owner@example.test',
            'password' => Hash::make('password'),
            'role' => 'tenant_admin',
            'is_active' => true,
        ]);
        $owner->markEmailAsVerified();
        $product = Product::create([
            'name' => 'Case Product',
            'cost_price' => 1,
            'selling_price' => 2,
            'stock_qty' => 5,
            'unit_name' => 'pcs',
            'purchase_unit_name' => 'case',
            'units_per_purchase' => 12,
            'track_inventory' => true,
            'is_active' => true,
        ]);

        $this->actingAs($owner)->post('/inventory/stock-in', [
            'product_id' => $product->id,
            'quantity' => 2,
            'purchase_unit' => true,
            'notes' => 'Supplier delivery',
        ])->assertRedirect();

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_qty' => 29]);
        $this->assertDatabaseHas('inventory_logs', [
            'product_id' => $product->id,
            'type' => 'stock_in',
            'qty_change' => 24,
            'qty_after' => 29,
        ]);

        $this->actingAs($owner)->get('/inventory')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('pos/Inventory')
                ->where('logs.data.0.user.name', 'Store Owner'));
    }

    public function test_cashiers_cannot_open_management_pages(): void
    {
        $cashier = User::create([
            'name' => 'Cashier',
            'email' => 'cashier@example.test',
            'password' => Hash::make('password'),
            'role' => 'tenant_user',
            'is_active' => true,
        ]);
        $cashier->markEmailAsVerified();
        $store = Store::query()->where('tenant_id', $cashier->tenant_id)->orderBy('id')->firstOrFail();
        $cashier->stores()->attach($store->id, ['tenant_id' => $cashier->tenant_id]);

        $this->actingAs($cashier)->get('/store-settings')->assertForbidden();
        $this->actingAs($cashier)->get('/users')->assertForbidden();
        $this->actingAs($cashier)->get('/products')->assertForbidden();
        $this->actingAs($cashier)->get('/inventory')->assertForbidden();
        $this->actingAs($cashier)->post('/inventory/stock-in', [])->assertForbidden();
        $this->actingAs($cashier)->get('/shifts')->assertOk();
    }

    public function test_cashier_reports_only_include_their_own_sales_and_shifts(): void
    {
        $tenantId = (int) Tenant::query()->where('slug', 'standard-demo')->value('id');
        app(TenantContext::class)->set($tenantId);
        $cashier = User::withoutGlobalScopes()->where('email', 'standard.cashier@posdemo.test')->firstOrFail();
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        $adminShift = Shift::create([
            'uuid' => (string) Str::uuid(),
            'cashier_id' => $admin->id,
            'opened_at' => now(),
            'opening_cash' => 0,
            'status' => 'closed',
            'closed_at' => now(),
        ]);
        $adminSale = Sale::create([
            'uuid' => (string) Str::uuid(),
            'shift_id' => $adminShift->id,
            'cashier_id' => $admin->id,
            'order_number' => 'ADMIN-PRIVATE-001',
            'subtotal' => 900,
            'grand_total' => 900,
            'total_cost' => 500,
            'status' => 'completed',
            'sold_at' => now(),
        ]);
        Payment::create([
            'uuid' => (string) Str::uuid(),
            'sale_id' => $adminSale->id,
            'method' => 'cash',
            'amount' => 900,
            'paid_at' => now(),
        ]);
        app(TenantContext::class)->set(null);

        $this->actingAs($cashier)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('metrics.gross_sales', 20)
            ->missing('metrics.net_profit')
            ->where('activeShift.cashier.id', $cashier->id));
        $this->actingAs($cashier)->get('/sales')->assertInertia(fn (Assert $page) => $page
            ->has('sales.data', 1)
            ->where('sales.data.0.cashier_id', $cashier->id));
        $this->actingAs($cashier)->get('/shifts')->assertInertia(fn (Assert $page) => $page
            ->has('shifts.data', 1)
            ->where('shifts.data.0.cashier_id', $cashier->id));
    }

    public function test_image_upload_rejects_dimensions_that_could_exhaust_memory(): void
    {
        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is required to generate the oversized image fixture.');
        }

        $upload = UploadedFile::fake()->image('oversized.jpg', 4001, 3000);

        $this->expectException(ValidationException::class);
        app(TenantMediaService::class)->store($upload, 'products');
    }

    public function test_registration_applies_a_preset_and_rejects_modules_outside_the_selected_plan(): void
    {
        $this->from('/register')->post('/register', [
            'organization_name' => 'Restricted Service Shop',
            'store_name' => 'Restricted Service Shop',
            'name' => 'Test Owner',
            'email' => 'restricted-service@example.test',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
            'plan_code' => 'starter_free',
            'store_mode' => 'service',
            'terms_accepted' => 'yes',
            'website' => '',
        ])->assertSessionHasErrors('store_mode');

        $this->post('/register', [
            'organization_name' => 'New Eatery',
            'store_name' => 'New Eatery',
            'name' => 'Eatery Owner',
            'email' => 'eatery-owner@example.test',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
            'plan_code' => 'cloud_standard',
            'store_mode' => 'restaurant',
            'terms_accepted' => 'yes',
            'website' => '',
        ])->assertRedirect('/dashboard');

        $tenant = Tenant::query()->where('name', 'New Eatery')->firstOrFail();
        $this->assertSame('restaurant', $tenant->store_mode);
        app(TenantContext::class)->set((int) $tenant->id);
        $this->assertSame(['restaurant'], StoreSetting::query()->firstOrFail()->enabled_modules);
    }

    public function test_store_settings_cannot_enable_modules_outside_the_plan(): void
    {
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        $tenantId = (int) $admin->tenant_id;

        $this->actingAs($admin)->from('/store-settings')->post('/store-settings', [
            'store_name' => 'Demo Tyangge',
            'store_mode' => 'retail',
            'enabled_modules' => ['retail', 'service'],
            'receipt_footer' => 'Internal use only',
            'receipt_paper_width' => '58mm',
            'payment_config' => ['cash' => ['enabled' => true]],
        ])->assertSessionHasErrors('enabled_modules');

        app(TenantContext::class)->set($tenantId);
        $this->assertSame(['retail'], StoreSetting::query()->firstOrFail()->enabled_modules);
    }

    public function test_sync_preserves_restaurant_and_service_metadata_and_snapshots_commission(): void
    {
        $tenant = Tenant::query()->where('slug', 'premium-demo')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);
        $staff = User::withoutGlobalScopes()->where('email', 'premium.cashier@posdemo.test')->firstOrFail();
        $staff->update(['commission_rate' => 12.5]);
        StoreSetting::query()->firstOrFail()->update([
            'enabled_modules' => ['retail', 'restaurant', 'service', 'specialty_expiry'],
        ]);
        $product = Product::create([
            'name' => 'Haircut',
            'cost_price' => 0,
            'selling_price' => 100,
            'stock_qty' => 0,
            'unit_name' => 'service',
            'units_per_purchase' => 1,
            'track_inventory' => false,
            'is_active' => true,
        ]);
        $shiftUuid = (string) Str::uuid();
        Shift::create([
            'uuid' => $shiftUuid,
            'cashier_id' => $staff->id,
            'opened_at' => now(),
            'opening_cash' => 0,
            'status' => 'open',
        ]);
        app(TenantContext::class)->set(null);

        $token = $this->postJson('/api/auth/login', [
            'email' => $staff->email,
            'password' => 'DemoPass123!',
        ])->assertOk()->json('token');
        $saleUuid = (string) Str::uuid();
        $this->withToken($token)->postJson('/api/sync/push', ['sales' => [[
            'uuid' => $saleUuid,
            'shift_uuid' => $shiftUuid,
            'order_number' => 'EATERY-101',
            'order_type' => 'dine_in',
            'table_label' => 'Table 7',
            'subtotal' => 100,
            'discount_amount' => 0,
            'grand_total' => 100,
            'sold_at' => now()->toIso8601String(),
            'sale_items' => [[
                'uuid' => (string) Str::uuid(),
                'product_id' => $product->id,
                'product_name' => 'Haircut',
                'quantity' => 1,
                'unit_cost' => 0,
                'unit_price' => 100,
                'line_total' => 100,
                'assigned_staff_id' => $staff->id,
                'service_status' => 'pending',
                'item_note' => 'Walk-in appointment',
            ]],
            'payments' => [[
                'uuid' => (string) Str::uuid(),
                'method' => 'cash',
                'amount' => 100,
                'amount_tendered' => 100,
                'change_amount' => 0,
                'paid_at' => now()->toIso8601String(),
            ]],
        ]]])->assertOk()
            ->assertJsonPath('synced_uuids.sales.0', $saleUuid)
            ->assertJsonPath('errors.sales', []);

        app(TenantContext::class)->set((int) $tenant->id);
        $sale = Sale::query()->where('uuid', $saleUuid)->with('items')->firstOrFail();
        $this->assertSame('dine_in', $sale->order_type);
        $this->assertSame('Table 7', $sale->table_label);
        $this->assertSame('pending', $sale->items->first()->service_status);
        $this->assertSame('Walk-in appointment', $sale->items->first()->item_note);
        $this->assertSame('12.50', $sale->items->first()->commission_amount);
    }

    public function test_expiring_stock_in_batches_are_saved_and_shown_on_the_dashboard(): void
    {
        $tenant = Tenant::query()->where('slug', 'premium-demo')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);
        $admin = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
        $product = Product::query()->where('sku', 'PH-001')->firstOrFail();
        $expiryDate = today()->addDays(10)->toDateString();

        $this->actingAs($admin)->post('/inventory/stock-in', [
            'product_id' => $product->id,
            'quantity' => 3,
            'batch_number' => 'TEST-EXP-001',
            'expiry_date' => $expiryDate,
            'notes' => 'Expiry alert test',
        ])->assertRedirect();

        $this->assertDatabaseHas('inventory_logs', [
            'product_id' => $product->id,
            'type' => 'stock_in',
            'batch_number' => 'TEST-EXP-001',
            'expiry_date' => $expiryDate,
        ]);
        $this->actingAs($admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('enabledModules', ['retail', 'specialty_expiry'])
            ->where('expiringSoon.0.batch_number', 'TEST-EXP-001'));
    }

    public function test_receipt_settings_are_saved_per_tenant(): void
    {
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        $tenantId = (int) $admin->tenant_id;

        $this->actingAs($admin)->post('/store-settings', [
            'store_name' => 'Receipt Demo Store',
            'store_address' => 'Old address',
            'contact_number' => '09991234567',
            'store_mode' => 'retail',
            'enabled_modules' => ['retail'],
            'receipt_footer' => 'Legacy footer',
            'receipt_header_note' => 'Salamat sa pagbisita!',
            'receipt_address' => '123 Market Road, Iloilo City',
            'receipt_contact' => '09998887777',
            'receipt_tin' => '123-456-789-000',
            'receipt_footer_note' => 'Thank you for supporting local!',
            'receipt_paper_width' => '80mm',
            'payment_config' => ['cash' => ['enabled' => true]],
        ])->assertRedirect();

        app(TenantContext::class)->set($tenantId);
        $this->assertDatabaseHas('store_settings', [
            'tenant_id' => $tenantId,
            'receipt_header_note' => 'Salamat sa pagbisita!',
            'receipt_address' => '123 Market Road, Iloilo City',
            'receipt_contact' => '09998887777',
            'receipt_tin' => '123-456-789-000',
            'receipt_footer_note' => 'Thank you for supporting local!',
            'receipt_paper_width' => '80mm',
        ]);
    }

    public function test_receipt_settings_reject_unsupported_paper_widths(): void
    {
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();

        $this->from('/store-settings')->actingAs($admin)->post('/store-settings', [
            'store_name' => 'Receipt Demo Store',
            'store_mode' => 'retail',
            'enabled_modules' => ['retail'],
            'receipt_paper_width' => '76mm',
        ])->assertSessionHasErrors('receipt_paper_width');
    }

    public function test_sales_history_includes_complete_receipt_data_and_audits_reprints(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        $cashier = User::withoutGlobalScopes()->where('email', 'standard.cashier@posdemo.test')->firstOrFail();
        $shift = Shift::query()->where('uuid', 'standard-demo-sample-shift')->firstOrFail();
        $product = Product::query()->firstOrFail();
        $customer = Customer::create([
            'name' => 'Receipt Member',
            'phone' => '09990001111',
            'stamps_balance' => 9,
            'lifetime_stamps' => 19,
            'total_visits' => 12,
            'privacy_consent_at' => now(),
        ]);
        $sale = Sale::create([
            'uuid' => (string) Str::uuid(),
            'store_id' => $shift->store_id,
            'shift_id' => $shift->id,
            'business_day_id' => $shift->business_day_id,
            'cashier_id' => $cashier->id,
            'order_number' => 'RECEIPT-TEST-001',
            'daily_order_no' => 991,
            'subtotal' => 180,
            'discount_amount' => 30,
            'discount_reason' => 'Senior/PWD (20%)',
            'loyalty_discount_php' => 10,
            'grand_total' => 150,
            'total_cost' => 90,
            'status' => 'completed',
            'sold_at' => now()->addSecond(),
            'customer_id' => $customer->id,
            'loyalty_balance_after' => 9,
            'loyalty_stamps_earned' => 1,
            'loyalty_stamps_redeemed' => 0,
            'loyalty_stamps_required' => 10,
        ]);
        SaleItem::create([
            'uuid' => (string) Str::uuid(),
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => 'Receipt Test Rice',
            'quantity' => 0.5,
            'unit_name' => 'kg',
            'unit_cost' => 90,
            'unit_price' => 180,
            'line_total' => 180,
            'batch_number' => 'RICE-2026-01',
            'expiry_date' => today()->addMonths(6)->toDateString(),
        ]);
        Payment::create([
            'uuid' => (string) Str::uuid(),
            'sale_id' => $sale->id,
            'method' => 'cash',
            'amount' => 150,
            'amount_tendered' => 200,
            'change_amount' => 50,
            'paid_at' => now(),
        ]);

        $this->actingAs($admin)->get('/sales')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('pos/Sales')
            ->where('sales.data.0.daily_order_no', 991)
            ->where('sales.data.0.discount_reason', 'Senior/PWD (20%)')
            ->where('sales.data.0.loyalty_discount_php', '10.00')
            ->where('sales.data.0.items.0.unit_name', 'kg')
            ->where('sales.data.0.items.0.batch_number', 'RICE-2026-01')
            ->where('sales.data.0.payments.0.amount_tendered', '200.00')
            ->where('sales.data.0.payments.0.change_amount', '50.00')
            ->where('sales.data.0.receipt_loyalty.stamps_balance', 9)
            ->where('sales.data.0.receipt_loyalty.stamps_required', 10)
            ->where('receiptSettings.receipt_paper_width', '58mm'));

        app(TenantContext::class)->set((int) $tenant->id);
        $this->actingAs($admin)->post('/sales/'.$sale->id.'/receipt/reprint')->assertRedirect();

        $this->assertDatabaseHas('tenant_audit_logs', [
            'tenant_id' => $tenant->id,
            'actor_user_id' => $admin->id,
            'action' => 'sales.receipt_reprinted',
        ]);
    }
}
