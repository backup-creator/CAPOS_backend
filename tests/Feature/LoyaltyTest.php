<?php

use App\Models\Category;
use App\Models\Customer;
use App\Models\LoyaltyProgram;
use App\Models\LoyaltyTransaction;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Support\StoreArchetypes;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function loyaltyTenant(string $slug): Tenant
{
    return Tenant::query()->where('slug', $slug)->firstOrFail();
}

function loyaltyAdmin(Tenant $tenant): User
{
    return User::withoutGlobalScopes()
        ->where('tenant_id', $tenant->id)
        ->where('role', 'tenant_admin')
        ->firstOrFail();
}

function loyaltyLogin($test, User $user, int $tenantId): void
{
    app(TenantContext::class)->set(null);
    $token = $test->postJson('/api/auth/login', [
        'email' => $user->email,
        'password' => 'DemoPass123!',
    ])->assertOk()->json('token');
    app(TenantContext::class)->set($tenantId);
    $test->withToken($token);
}

function loyaltyProduct(string $name, float $price, int $categoryId): Product
{
    return Product::create([
        'category_id' => $categoryId,
        'name' => $name,
        'cost_price' => 20,
        'selling_price' => $price,
        'stock_qty' => 100,
        'low_stock_threshold' => 5,
        'unit_name' => 'cup',
        'units_per_purchase' => 1,
        'track_inventory' => false,
        'is_active' => true,
    ]);
}

function loyaltySalePayload(Product $product, Shift $shift, Customer $customer, int $quantity, array $overrides = []): array
{
    $saleUuid = (string) Str::uuid();
    $itemUuid = (string) Str::uuid();
    $subtotal = round((float) $product->selling_price * $quantity, 2);
    $discount = (float) ($overrides['discount_amount'] ?? 0);
    $grandTotal = round($subtotal - $discount, 2);

    return [
        'uuid' => $saleUuid,
        'shift_uuid' => $shift->uuid,
        'order_number' => 'LOYALTY-'.$saleUuid,
        'subtotal' => $subtotal,
        'discount_amount' => $discount,
        'grand_total' => $grandTotal,
        'sold_at' => now()->toIso8601String(),
        'offline_queued' => true,
        'customer_id' => $customer->id,
        'loyalty_redeem' => (bool) ($overrides['loyalty_redeem'] ?? false),
        'loyalty_discount_php' => (float) ($overrides['loyalty_discount_php'] ?? 0),
        'loyalty_reward_item_uuid' => $overrides['loyalty_reward_item_uuid'] ?? null,
        'sale_items' => [[
            'uuid' => $itemUuid,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => $quantity,
            'unit_cost' => $product->cost_price,
            'unit_price' => $product->selling_price,
            'line_total' => $subtotal,
        ]],
        'payments' => [[
            'uuid' => (string) Str::uuid(),
            'method' => 'cash',
            'amount' => $grandTotal,
            'amount_tendered' => $grandTotal,
            'change_amount' => 0,
            'paid_at' => now()->toIso8601String(),
        ]],
    ];
}

function loyaltyShift(User $cashier): Shift
{
    return Shift::create([
        'uuid' => (string) Str::uuid(),
        'cashier_id' => $cashier->id,
        'opened_at' => now()->subHour(),
        'opening_cash' => 100,
        'expected_cash' => 100,
        'status' => 'open',
    ]);
}

test('loyalty is gated to paid plans and customers remain tenant scoped', function () {
    $freeTenant = loyaltyTenant('free-demo');
    $freeAdmin = loyaltyAdmin($freeTenant);
    app(TenantContext::class)->set($freeTenant->id);

    expect(StoreArchetypes::availableModulesForPlan($freeTenant->currentSubscription()->plan))
        ->not->toContain('loyalty');

    $this->actingAs($freeAdmin)
        ->get('/loyalty')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('pos/LoyaltySettings')
            ->where('canUseLoyalty', false));

    $this->post('/loyalty', [
        'is_enabled' => true,
        'program_name' => 'Free Stamp Card',
        'stamps_required' => 10,
        'reward_type' => 'fixed_discount',
        'reward_value' => 100,
        'qualifying_category_ids' => null,
    ])->assertSessionHasErrors('enabled_modules');

    $standardTenant = loyaltyTenant('standard-demo');
    app(TenantContext::class)->set($standardTenant->id);
    $standardMember = Customer::factory()->create(['phone' => '09171110001']);
    $standardAdmin = loyaltyAdmin($standardTenant);
    app(TenantContext::class)->set($freeTenant->id);

    $this->actingAs($freeAdmin)
        ->get('/loyalty')
        ->assertInertia(fn (Assert $page) => $page
            ->where('members.data', []));

    expect($standardMember->tenant_id)->toBe($standardTenant->id)
        ->and($standardAdmin->tenant_id)->toBe($standardTenant->id);
});

test('tenant admins can create consented members and the server records consent', function () {
    $tenant = loyaltyTenant('standard-demo');
    app(TenantContext::class)->set($tenant->id);
    $admin = loyaltyAdmin($tenant);

    $this->actingAs($admin)->postJson('/pos/terminal/customers', [
        'name' => 'Mara Coffee',
        'phone' => '09172223334',
        'privacy_consent' => true,
    ])->assertCreated()
        ->assertJsonPath('customer.name', 'Mara Coffee')
        ->assertJsonPath('customer.phone', '09172223334')
        ->assertJsonPath('customer.stamps_balance', 0)
        ->assertJsonPath('customer.points_balance', 0);

    $this->assertDatabaseHas('customers', [
        'tenant_id' => $tenant->id,
        'phone' => '09172223334',
    ]);
    expect(Customer::query()->where('phone', '09172223334')->firstOrFail()->privacy_consent_at)->not->toBeNull();

    $this->actingAs($admin)->postJson('/pos/terminal/customers', [
        'name' => 'No Consent',
        'phone' => '09172223335',
    ])->assertUnprocessable();
});

test('sales award one stamp per qualifying whole unit and no stamps for other categories', function () {
    $tenant = loyaltyTenant('standard-demo');
    app(TenantContext::class)->set($tenant->id);
    $admin = loyaltyAdmin($tenant);
    $program = LoyaltyProgram::query()->firstOrFail();
    $coffee = Category::create(['name' => 'Loyalty Coffee', 'slug' => 'loyalty-coffee', 'is_active' => true]);
    $snacks = Category::create(['name' => 'Loyalty Snacks', 'slug' => 'loyalty-snacks', 'is_active' => true]);
    $program->update(['qualifying_category_ids' => [$coffee->id]]);
    $coffeeProduct = loyaltyProduct('Qualifying Coffee', 80, $coffee->id);
    $snackProduct = loyaltyProduct('Non-qualifying Snack', 30, $snacks->id);
    $member = Customer::factory()->create(['phone' => '09173334445']);
    $shift = loyaltyShift($admin);
    loyaltyLogin($this, $admin, $tenant->id);

    $sale = loyaltySalePayload($coffeeProduct, $shift, $member, 3);
    $sale['subtotal'] = 300;
    $sale['grand_total'] = 300;
    $sale['sale_items'][] = [
        'uuid' => (string) Str::uuid(),
        'product_id' => $snackProduct->id,
        'product_name' => $snackProduct->name,
        'quantity' => 2,
        'unit_cost' => $snackProduct->cost_price,
        'unit_price' => $snackProduct->selling_price,
        'line_total' => 60,
    ];
    $sale['payments'][0]['amount'] = 300;
    $sale['payments'][0]['amount_tendered'] = 300;

    $this->postJson('/api/sync/push', ['sales' => [$sale]])
        ->assertOk()
        ->assertJsonPath('errors.sales', [])
        ->assertJsonPath('synced_uuids.sales.0', $sale['uuid']);

    expect($member->fresh()->stamps_balance)->toBe(3)
        ->and($member->fresh()->lifetime_stamps)->toBe(3)
        ->and($member->fresh()->total_visits)->toBe(1);
    $this->assertDatabaseHas('loyalty_transactions', [
        'sale_id' => Sale::query()->where('uuid', $sale['uuid'])->value('id'),
        'type' => 'earn',
        'stamps_delta' => 3,
    ]);
});

test('points loyalty earns from spend, redeems as cash, and reverses correctly for retail stores', function () {
    $tenant = loyaltyTenant('standard-demo');
    $tenant->update(['store_mode' => 'retail']);
    app(TenantContext::class)->set($tenant->id);
    StoreSetting::query()->firstOrFail()->update(['store_mode' => 'retail']);

    $admin = loyaltyAdmin($tenant);
    $this->actingAs($admin)->post('/loyalty', [
        'is_enabled' => true,
        'program_name' => 'Retail Points',
        'program_type' => 'points',
        'stamps_required' => 10,
        'reward_type' => 'fixed_discount',
        'reward_value' => 120,
        'spend_per_point' => 100,
        'point_value_php' => 1,
        'qualifying_category_ids' => null,
    ])->assertSessionHasNoErrors();

    $program = LoyaltyProgram::query()->firstOrFail();
    expect($program->program_type)->toBe('points')
        ->and((float) $program->spend_per_point)->toBe(100.0)
        ->and((float) $program->point_value_php)->toBe(1.0);

    $category = Category::create(['name' => 'Retail Goods', 'slug' => 'retail-goods', 'is_active' => true]);
    $product = loyaltyProduct('Retail Product', 100, $category->id);
    $member = Customer::factory()->create([
        'phone' => '09176667778',
        'stamps_balance' => 3,
        'points_balance' => 1,
        'lifetime_points' => 4,
    ]);
    $shift = loyaltyShift($admin);
    loyaltyLogin($this, $admin, $tenant->id);

    $sale = loyaltySalePayload($product, $shift, $member, 2, [
        'discount_amount' => 1,
        'loyalty_discount_php' => 1,
        'loyalty_redeem' => true,
    ]);
    $sale['loyalty_points_redeemed'] = 1;
    $this->postJson('/api/sync/push', ['sales' => [$sale]])
        ->assertOk()
        ->assertJsonPath('errors.sales', []);

    $savedSale = Sale::query()->where('uuid', $sale['uuid'])->firstOrFail();
    expect($member->fresh()->points_balance)->toBe(1)
        ->and($member->fresh()->lifetime_points)->toBe(5)
        ->and($member->fresh()->stamps_balance)->toBe(3)
        ->and($savedSale->loyalty_program_type)->toBe('points')
        ->and($savedSale->loyalty_points_earned)->toBe(1)
        ->and($savedSale->loyalty_points_redeemed)->toBe(1)
        ->and((float) $savedSale->loyalty_discount_php)->toBe(1.0);

    $this->actingAs($admin)->postJson('/pos/terminal/sales/'.$sale['uuid'].'/void', [
        'manager_pin' => '123456',
        'void_reason' => 'Points redemption test',
    ])->assertOk();

    expect($member->fresh()->points_balance)->toBe(1)
        ->and($member->fresh()->lifetime_points)->toBe(4)
        ->and($member->fresh()->stamps_balance)->toBe(3);
    $this->assertDatabaseHas('loyalty_transactions', [
        'sale_id' => $savedSale->id,
        'type' => 'void_reversal',
        'stamps_delta' => 0,
        'points_delta' => 0,
    ]);
});

test('points redemption cannot exceed member balance or cash value', function () {
    $tenant = loyaltyTenant('standard-demo');
    app(TenantContext::class)->set($tenant->id);
    $admin = loyaltyAdmin($tenant);
    LoyaltyProgram::query()->firstOrFail()->update([
        'program_type' => 'points',
        'spend_per_point' => 100,
        'point_value_php' => 1,
        'qualifying_category_ids' => null,
    ]);
    $category = Category::create(['name' => 'Points Goods', 'slug' => 'points-goods', 'is_active' => true]);
    $product = loyaltyProduct('Points Product', 100, $category->id);
    $member = Customer::factory()->create(['phone' => '09177778889', 'points_balance' => 1]);
    $shift = loyaltyShift($admin);
    loyaltyLogin($this, $admin, $tenant->id);

    $sale = loyaltySalePayload($product, $shift, $member, 1, [
        'discount_amount' => 2,
        'loyalty_discount_php' => 2,
        'loyalty_redeem' => true,
    ]);
    $sale['loyalty_points_redeemed'] = 2;
    $this->postJson('/api/sync/push', ['sales' => [$sale]])
        ->assertOk()
        ->assertJsonCount(1, 'errors.sales');

    $this->assertDatabaseMissing('sales', ['uuid' => $sale['uuid']]);
    expect($member->fresh()->points_balance)->toBe(1);
});

test('fixed discount rewards use the configured value and consume the required stamps', function () {
    $tenant = loyaltyTenant('standard-demo');
    app(TenantContext::class)->set($tenant->id);
    $admin = loyaltyAdmin($tenant);
    $program = LoyaltyProgram::query()->firstOrFail();
    $category = Category::create(['name' => 'Reward Coffee', 'slug' => 'reward-coffee', 'is_active' => true]);
    $program->update([
        'reward_type' => 'fixed_discount',
        'reward_value' => 60,
        'qualifying_category_ids' => [],
    ]);
    $product = loyaltyProduct('Reward Coffee', 100, $category->id);
    $member = Customer::factory()->create([
        'phone' => '09174445556',
        'stamps_balance' => 10,
        'lifetime_stamps' => 10,
    ]);
    $shift = loyaltyShift($admin);
    loyaltyLogin($this, $admin, $tenant->id);

    $sale = loyaltySalePayload($product, $shift, $member, 1, [
        'discount_amount' => 60,
        'loyalty_discount_php' => 60,
        'loyalty_redeem' => true,
    ]);

    $this->postJson('/api/sync/push', ['sales' => [$sale]])
        ->assertOk()
        ->assertJsonPath('errors.sales', []);

    expect($member->fresh()->stamps_balance)->toBe(0)
        ->and($member->fresh()->total_visits)->toBe(1)
        ->and(LoyaltyTransaction::query()->where('customer_id', $member->id)->where('type', 'redeem')->value('stamps_delta'))->toBe(-10);
});

test('offline free-item redemption and stamp earnings are idempotent on a retried sale', function () {
    $tenant = loyaltyTenant('standard-demo');
    app(TenantContext::class)->set($tenant->id);
    $admin = loyaltyAdmin($tenant);
    $program = LoyaltyProgram::query()->firstOrFail();
    $category = Category::create(['name' => 'Cafe Drinks', 'slug' => 'cafe-drinks', 'is_active' => true]);
    $program->update([
        'reward_type' => 'free_item',
        'reward_value' => 120,
        'qualifying_category_ids' => [$category->id],
    ]);
    $product = loyaltyProduct('Milk Tea', 100, $category->id);
    $member = Customer::factory()->create([
        'phone' => '09175556667',
        'stamps_balance' => 10,
        'lifetime_stamps' => 10,
    ]);
    $shift = loyaltyShift($admin);
    loyaltyLogin($this, $admin, $tenant->id);

    $sale = loyaltySalePayload($product, $shift, $member, 2, [
        'discount_amount' => 100,
        'loyalty_discount_php' => 100,
        'loyalty_redeem' => true,
    ]);
    $sale['loyalty_reward_item_uuid'] = $sale['sale_items'][0]['uuid'];
    $sale['grand_total'] = 100;
    $sale['payments'][0]['amount'] = 100;
    $sale['payments'][0]['amount_tendered'] = 100;

    $this->postJson('/api/sync/push', ['sales' => [$sale]])
        ->assertOk()
        ->assertJsonPath('errors.sales', []);
    $this->postJson('/api/sync/push', ['sales' => [$sale]])
        ->assertOk()
        ->assertJsonPath('errors.sales', []);

    expect($member->fresh()->stamps_balance)->toBe(2)
        ->and($member->fresh()->lifetime_stamps)->toBe(12)
        ->and($member->fresh()->total_visits)->toBe(1)
        ->and(LoyaltyTransaction::query()->where('customer_id', $member->id)->whereNotNull('sale_id')->count())->toBe(2);
});

test('tenant deletion anonymizes loyalty member details and disables the program', function () {
    $tenant = loyaltyTenant('standard-demo');
    app(TenantContext::class)->set($tenant->id);
    $customer = Customer::factory()->create([
        'name' => 'Private Loyalty Member',
        'phone' => '09175556667',
        'stamps_balance' => 4,
        'lifetime_stamps' => 12,
        'total_visits' => 8,
    ]);
    $program = LoyaltyProgram::query()->firstOrFail();

    $tenant->update([
        'status' => 'pending_deletion',
        'deletion_requested_at' => now()->subDays(31),
    ]);

    $this->artisan('saas:process-deletions')->assertExitCode(0);

    $redactedCustomer = DB::table('customers')->where('id', $customer->id)->first();
    expect($redactedCustomer->name)->toBe('Deleted customer')
        ->and($redactedCustomer->phone)->not->toBe('09175556667')
        ->and($redactedCustomer->stamps_balance)->toBe(0)
        ->and($redactedCustomer->lifetime_stamps)->toBe(0)
        ->and($redactedCustomer->total_visits)->toBe(0);
    $this->assertDatabaseHas('loyalty_programs', [
        'id' => $program->id,
        'is_enabled' => false,
    ]);
});
