<?php

namespace Tests\Feature;

use App\Models\BusinessDay;
use App\Models\Customer;
use App\Models\InventoryLog;
use App\Models\LoyaltyTransaction;
use App\Models\Payment;
use App\Models\PosCartVoidLog;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shift;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BusinessDayReadingService;
use App\Services\PosPinService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PosVoidControlsTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_settings_control_overselling_without_blocking_untracked_items(): void
    {
        [$tenantId, $owner] = $this->standardOwner();
        $this->setTenant($tenantId);
        $settings = StoreSetting::query()->firstOrFail();
        $settings->update(['allow_negative_stock' => false]);

        $product = Product::query()->where('name', 'Bottled Water 500ml')->firstOrFail();
        $product->update(['stock_qty' => 0, 'track_inventory' => true, 'selling_price' => 10]);
        $store = Store::query()->where('tenant_id', $tenantId)->orderBy('id')->firstOrFail();
        DB::table('store_inventories')
            ->where('store_id', $store->id)
            ->where('product_id', $product->id)
            ->update(['stock_qty' => 0]);
        app(TenantContext::class)->set(null);
        $token = $this->login($owner);

        $shift = $this->withToken($token)->postJson('/api/pos/shifts/start', [
            'uuid' => (string) Str::uuid(),
            'pin' => '123456',
            'opening_cash' => 100,
        ])->assertCreated()->json('shift.uuid');

        $this->syncSale($token, $shift, $product, 1)
            ->assertJsonPath('errors.sales.0.message', "Insufficient stock for {$product->name}.");
        $this->setTenant($tenantId);
        $this->assertSame(0.0, (float) $product->fresh()->stock_qty);

        $this->setTenant($tenantId);
        $settings->update(['allow_negative_stock' => true]);
        app(TenantContext::class)->set(null);
        $this->syncSale($token, $shift, $product, 2)->assertJsonCount(1, 'synced_uuids.sales');
        $this->setTenant($tenantId);
        $this->assertSame(-1.0, (float) $product->fresh()->stock_qty);

        $product->update(['track_inventory' => false]);
        $this->syncSale($token, $shift, $product, 3)->assertJsonCount(1, 'synced_uuids.sales');
        $this->setTenant($tenantId);
        $this->assertSame(-1.0, (float) $product->fresh()->stock_qty);
    }

    public function test_cart_removals_are_logged_and_manager_pin_is_required_when_configured(): void
    {
        [$tenantId, $owner, $cashier] = $this->standardOwnerAndCashier();
        $this->setTenant($tenantId);
        StoreSetting::query()->firstOrFail()->update(['require_pin_for_line_void' => false]);
        $businessDay = BusinessDay::query()->where('status', 'open')->firstOrFail();
        $product = Product::query()->where('name', 'Bottled Water 500ml')->firstOrFail();
        $shift = $this->openShift($businessDay, $cashier);

        $this->actingAs($cashier)->postJson('/pos/terminal/cart-void', $this->cartVoidPayload($product, $shift))
            ->assertOk();
        $this->assertDatabaseHas('pos_cart_void_logs', [
            'cashier_user_id' => $cashier->id,
            'authorized_by_user_id' => null,
            'product_id' => $product->id,
            'qty_removed' => 1,
            'amount_voided' => 20,
            'action_type' => 'remove_item',
        ]);

        StoreSetting::query()->firstOrFail()->update(['require_pin_for_line_void' => true]);
        $this->actingAs($cashier)->postJson('/pos/terminal/cart-void', $this->cartVoidPayload($product, $shift))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('manager_pin');

        $payload = $this->cartVoidPayload($product, $shift);
        $payload['manager_pin'] = '123456';
        $payload['reason'] = 'Wrong scan';
        $this->actingAs($cashier)->postJson('/pos/terminal/cart-void', $payload)->assertOk();

        $this->assertDatabaseHas('pos_cart_void_logs', [
            'cashier_user_id' => $cashier->id,
            'authorized_by_user_id' => $owner->id,
            'product_id' => $product->id,
            'reason' => 'Wrong scan',
        ]);
    }

    public function test_strict_stock_quick_restoration_requires_a_manager_pin_and_records_inventory(): void
    {
        [$tenantId, , $cashier] = $this->standardOwnerAndCashier();
        $this->setTenant($tenantId);
        StoreSetting::query()->firstOrFail()->update(['allow_negative_stock' => false]);
        $product = Product::query()->where('name', 'Bottled Water 500ml')->firstOrFail();
        $product->update(['stock_qty' => 0, 'track_inventory' => true]);
        $store = Store::query()->where('tenant_id', $tenantId)->orderBy('id')->firstOrFail();
        DB::table('store_inventories')
            ->where('store_id', $store->id)
            ->where('product_id', $product->id)
            ->update(['stock_qty' => 0]);

        $this->actingAs($cashier)->postJson('/pos/terminal/inventory/quick-stock-in', [
            'product_id' => $product->id,
            'quantity' => 3,
            'manager_pin' => '111111',
        ])->assertUnprocessable()->assertJsonValidationErrors('manager_pin');

        $this->actingAs($cashier)->postJson('/pos/terminal/inventory/quick-stock-in', [
            'product_id' => $product->id,
            'quantity' => 3,
            'manager_pin' => '123456',
        ])->assertOk()->assertJsonPath('product.stock_qty', '3.00');

        $this->setTenant($tenantId);
        $this->assertSame(3.0, (float) $product->fresh()->stock_qty);
        $this->assertDatabaseHas('inventory_logs', [
            'product_id' => $product->id,
            'user_id' => User::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('role', 'tenant_admin')->value('id'),
            'type' => 'stock_in',
            'qty_change' => 3,
            'qty_after' => 3,
        ]);
    }

    public function test_sale_void_requires_owner_pin_is_idempotent_and_reconciles_inventory_loyalty_and_cash(): void
    {
        [$tenantId, $owner] = $this->standardOwner();
        $this->setTenant($tenantId);
        $businessDay = BusinessDay::query()->where('status', 'open')->firstOrFail();
        $shift = $this->openShift($businessDay, $owner, [
            'opening_cash' => 100,
            'total_cash_sales' => 50,
            'expected_cash' => 150,
        ]);
        $product = Product::query()->where('name', 'Bottled Water 500ml')->firstOrFail();
        $product->update(['stock_qty' => 8, 'track_inventory' => true]);
        $customer = Customer::create([
            'name' => 'Void Test Customer',
            'phone' => '09990000001',
            'stamps_balance' => 12,
            'lifetime_stamps' => 22,
            'total_visits' => 6,
            'privacy_consent_at' => now(),
        ]);
        $sale = $this->createSale($businessDay, $shift, $owner, $product, [
            'customer_id' => $customer->id,
            'loyalty_stamps_earned' => 2,
            'loyalty_stamps_redeemed' => 10,
        ]);
        LoyaltyTransaction::create([
            'customer_id' => $customer->id,
            'sale_id' => $sale->id,
            'type' => 'earn',
            'stamps_delta' => 2,
        ]);
        LoyaltyTransaction::create([
            'customer_id' => $customer->id,
            'sale_id' => $sale->id,
            'type' => 'redeem',
            'stamps_delta' => -10,
        ]);

        $this->actingAs($owner)->postJson('/pos/terminal/sales/'.$sale->uuid.'/void', [
            'manager_pin' => '111111',
            'void_reason' => 'Wrong sale',
        ])->assertUnprocessable()->assertJsonValidationErrors('manager_pin');
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame(8.0, (float) $product->fresh()->stock_qty);

        $this->actingAs($owner)->postJson('/pos/terminal/sales/'.$sale->uuid.'/void', [
            'manager_pin' => '123456',
            'void_reason' => 'Wrong sale',
        ])->assertOk()
            ->assertJsonPath('sale.status', 'voided')
            ->assertJsonPath('sale.inventory_restored', true);

        $this->setTenant($tenantId);
        $this->assertSame(10.0, (float) $product->fresh()->stock_qty);
        $this->assertDatabaseHas('inventory_logs', [
            'reference_uuid' => $sale->uuid,
            'type' => 'void_restore',
            'qty_change' => 2,
        ]);
        $this->assertSame(100.0, (float) $shift->fresh()->expected_cash);
        $this->assertSame(20, (int) $customer->fresh()->stamps_balance);
        $this->assertSame(20, (int) $customer->fresh()->lifetime_stamps);
        $this->assertSame(5, (int) $customer->fresh()->total_visits);
        $this->assertDatabaseHas('loyalty_transactions', [
            'sale_id' => $sale->id,
            'type' => 'void_reversal',
            'stamps_delta' => 8,
        ]);
        $this->assertSame(1, LoyaltyTransaction::query()->where('sale_id', $sale->id)->where('type', 'void_reversal')->count());

        $this->actingAs($owner)->postJson('/pos/terminal/sales/'.$sale->uuid.'/void', [
            'manager_pin' => '123456',
            'void_reason' => 'Duplicate attempt',
        ])->assertUnprocessable();
        $this->assertSame(1, InventoryLog::query()->where('reference_uuid', $sale->uuid)->where('type', 'void_restore')->count());
    }

    public function test_manager_pin_can_void_a_current_shift_sale_but_not_a_prior_shift_sale(): void
    {
        [$tenantId, $owner, $cashier] = $this->standardOwnerAndCashier();
        $this->setTenant($tenantId);
        $businessDay = BusinessDay::query()->where('status', 'open')->firstOrFail();
        $manager = User::create([
            'name' => 'Void Test Manager',
            'email' => 'void-manager@example.test',
            'password' => 'password',
            'role' => 'manager',
            'is_active' => true,
            ...app(PosPinService::class)->pinAttributesFor('2222'),
        ]);
        $store = Store::query()->where('tenant_id', $tenantId)->orderBy('id')->firstOrFail();
        $manager->stores()->attach($store->id, ['tenant_id' => $tenantId]);
        $product = Product::query()->where('name', 'Bottled Water 500ml')->firstOrFail();
        $currentShift = $this->openShift($businessDay, $cashier);
        $currentSale = $this->createSale($businessDay, $currentShift, $cashier, $product, [
            'order_number' => 'MANAGER-CURRENT-SHIFT',
        ]);

        $this->actingAs($owner)->postJson('/pos/terminal/sales/'.$currentSale->uuid.'/void', [
            'manager_pin' => '2222',
            'void_reason' => 'Current shift correction',
        ])->assertOk()
            ->assertJsonPath('sale.status', 'voided');
        $this->assertDatabaseHas('sales', [
            'uuid' => $currentSale->uuid,
            'voided_by' => $manager->id,
            'voided_on_prior_shift' => false,
        ]);

        $priorShift = $this->openShift($businessDay, $cashier, ['status' => 'closed', 'closed_at' => now()]);
        $priorSale = $this->createSale($businessDay, $priorShift, $cashier, $product, [
            'order_number' => 'MANAGER-PRIOR-SHIFT',
        ]);

        $this->actingAs($owner)->postJson('/pos/terminal/sales/'.$priorSale->uuid.'/void', [
            'manager_pin' => '2222',
            'void_reason' => 'Prior shift correction',
        ])->assertUnprocessable()->assertJsonValidationErrors('manager_pin');
        $this->assertSame('completed', $priorSale->fresh()->status);

        $this->actingAs($owner)->postJson('/pos/terminal/sales/'.$priorSale->uuid.'/void', [
            'manager_pin' => '123456',
            'void_reason' => 'Owner approved prior shift correction',
        ])->assertOk()
            ->assertJsonPath('sale.status', 'voided');
        $this->assertDatabaseHas('sales', [
            'uuid' => $priorSale->uuid,
            'voided_by' => $owner->id,
            'voided_on_prior_shift' => true,
        ]);
    }

    public function test_sale_void_can_skip_inventory_restore_and_reports_exclude_voided_payments(): void
    {
        [$tenantId, $owner] = $this->standardOwner();
        $this->setTenant($tenantId);
        $businessDay = BusinessDay::query()->where('status', 'open')->firstOrFail();
        $baseline = app(BusinessDayReadingService::class)->businessDayTotals($businessDay);
        $shift = $this->openShift($businessDay, $owner, [
            'opening_cash' => 100,
            'total_cash_sales' => 140,
            'expected_cash' => 240,
        ]);
        $product = Product::query()->where('name', 'Bottled Water 500ml')->firstOrFail();
        $product->update(['stock_qty' => 8, 'track_inventory' => true]);
        $completed = $this->createSale($businessDay, $shift, $owner, $product, [
            'subtotal' => 100,
            'grand_total' => 90,
            'discount_amount' => 10,
            'payment_amount' => 90,
            'order_number' => 'READING-COMPLETED',
        ]);
        $completed->update([
            'daily_order_no' => 900001,
            'taxable_sales_total' => 100,
            'vat_amount' => 12,
        ]);
        $voided = $this->createSale($businessDay, $shift, $owner, $product, [
            'subtotal' => 50,
            'grand_total' => 50,
            'payment_amount' => 50,
            'order_number' => 'READING-VOIDED',
        ]);
        $voided->update([
            'daily_order_no' => 900002,
            'taxable_sales_total' => 50,
            'vat_amount' => 6,
        ]);
        $this->actingAs($owner)->postJson('/pos/terminal/sales/'.$voided->uuid.'/void', [
            'manager_pin' => '123456',
            'void_reason' => 'Damaged item',
            'inventory_restored' => false,
        ])->assertOk()->assertJsonPath('sale.inventory_restored', false);
        $this->setTenant($tenantId);
        $this->assertSame(8.0, (float) $product->fresh()->stock_qty);

        PosCartVoidLog::create([
            'uuid' => (string) Str::uuid(),
            'business_day_id' => $businessDay->id,
            'shift_id' => $shift->id,
            'cashier_user_id' => $owner->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'qty_removed' => 1,
            'unit_price' => 15,
            'amount_voided' => 15,
            'reason' => 'Wrong scan',
            'action_type' => 'remove_item',
            'occurred_at' => now(),
        ]);

        $xReading = $this->actingAs($owner)->getJson('/pos/terminal/shifts/current/x-reading')->assertOk();
        $this->assertEquals(150, $xReading->json('totals.gross_sales'));
        $this->assertEquals(90, $xReading->json('totals.net_sales'));
        $this->assertSame(1, $xReading->json('totals.voided_count'));
        $this->assertEquals(50, $xReading->json('totals.voided_sales_total'));
        $this->assertEquals(90, $xReading->json('totals.cash_sales'));
        $this->assertEquals(190, $xReading->json('totals.expected_cash'));
        $this->assertSame(1, $xReading->json('totals.cart_void_count'));
        $this->assertEquals(15, $xReading->json('totals.cart_void_total'));

        $zReading = $this->actingAs($owner)->getJson('/pos/terminal/business-day/z-reading-preview')->assertOk();
        $this->assertEquals($baseline['gross_sales'] + 150, $zReading->json('business_day.live_totals.gross_sales'));
        $this->assertEquals($baseline['net_sales'] + 90, $zReading->json('business_day.live_totals.net_sales'));
        $this->assertSame($baseline['voided_count'] + 1, $zReading->json('business_day.live_totals.voided_count'));
        $this->assertEquals($baseline['voided_sales_total'] + 50, $zReading->json('business_day.live_totals.voided_sales_total'));
        $this->assertEquals($baseline['cart_void_total'] + 15, $zReading->json('business_day.live_totals.cart_void_total'));
        $this->assertEquals($baseline['taxable_sales_total'] + 100, $zReading->json('business_day.live_totals.taxable_sales_total'));
        $this->assertEquals($baseline['vat_amount_total'] + 12, $zReading->json('business_day.live_totals.vat_amount_total'));
        $this->assertSame(
            $baseline['first_receipt_no'] ?? 'READING-COMPLETED',
            $zReading->json('business_day.live_totals.first_receipt_no'),
        );
        $this->assertSame('READING-COMPLETED', $zReading->json('business_day.live_totals.last_receipt_no'));
        $this->assertSame('completed', $completed->fresh()->status);

        Shift::query()->where('business_day_id', $businessDay->id)->where('status', 'open')->update([
            'status' => 'closed',
            'closed_at' => now(),
            'actual_cash' => 0,
        ]);
        $finalReading = $this->actingAs($owner)->postJson('/api/pos/business-day/end', [
            'pin' => '123456',
        ])->assertOk()
            ->assertJsonPath('business_day.voided_count', $baseline['voided_count'] + 1)
            ->assertJsonPath('business_day.first_receipt_no', $baseline['first_receipt_no'] ?? 'READING-COMPLETED')
            ->assertJsonPath('business_day.last_receipt_no', 'READING-COMPLETED');
        $this->assertEquals($baseline['net_sales'] + 90, $finalReading->json('business_day.net_sales'));
        $this->assertEquals($baseline['vat_amount_total'] + 12, $finalReading->json('business_day.vat_amount_total'));
    }

    public function test_sale_void_cannot_access_another_tenants_sale(): void
    {
        [$tenantId, $owner] = $this->standardOwner();
        $this->setTenant($tenantId);
        $businessDay = BusinessDay::query()->where('status', 'open')->firstOrFail();
        $shift = $this->openShift($businessDay, $owner);
        $product = Product::query()->where('name', 'Bottled Water 500ml')->firstOrFail();
        $sale = $this->createSale($businessDay, $shift, $owner, $product);

        $freeOwner = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        $this->actingAs($freeOwner)->postJson('/pos/terminal/sales/'.$sale->uuid.'/void', [
            'manager_pin' => '123456',
            'void_reason' => 'Cross-tenant attempt',
        ])->assertNotFound();

        $this->setTenant($tenantId);
        $this->assertSame('completed', $sale->fresh()->status);
    }

    public function test_vat_registered_sales_require_tax_categories_and_record_senior_pwd_exemption(): void
    {
        [$tenantId, $owner] = $this->standardOwner();
        $this->setTenant($tenantId);
        StoreSetting::query()->firstOrFail()->update(['vat_registered' => true, 'vat_rate' => 12]);
        $product = Product::query()->where('name', 'Bottled Water 500ml')->firstOrFail();
        $product->update([
            'stock_qty' => 20,
            'track_inventory' => false,
            'tax_category' => 'standard',
            'selling_price' => 112,
        ]);
        app(TenantContext::class)->set(null);
        $token = $this->login($owner);
        $shift = $this->withToken($token)->postJson('/api/pos/shifts/start', [
            'uuid' => (string) Str::uuid(),
            'pin' => '123456',
            'opening_cash' => 0,
        ])->assertCreated()->json('shift.uuid');

        $this->syncSale($token, $shift, $product, 4, [
            'discount_amount' => 32,
            'discount_reason' => 'Senior/PWD 20%',
            'grand_total' => 80,
            'line_total' => 112,
        ])->assertJsonCount(1, 'synced_uuids.sales');

        $this->setTenant($tenantId);
        $sale = Sale::query()->where('order_number', 'SALE-4')->firstOrFail();
        $this->assertSame(0.0, (float) $sale->taxable_sales_total);
        $this->assertSame(0.0, (float) $sale->vat_amount);
        $this->assertSame(80.0, (float) $sale->vat_exempt_sales_total);
        $this->assertSame(32.0, (float) $sale->senior_pwd_discount_amount);
        $reading = $this->actingAs($owner)->getJson('/pos/terminal/shifts/current/x-reading')->assertOk();
        $this->assertEquals(80, $reading->json('totals.vat_exempt_sales_total'));
        $this->assertEquals(32, $reading->json('totals.senior_pwd_discount_total'));

        $product->update(['tax_category' => null]);
        $this->syncSale($token, $shift, $product, 5, [
            'discount_amount' => 0,
            'discount_reason' => null,
            'grand_total' => 112,
            'line_total' => 112,
        ])->assertJsonPath('errors.sales.0.message', "Assign a tax category to {$product->name} before selling it in a VAT-registered store.");
    }

    /**
     * @return array{int, User}
     */
    private function standardOwner(): array
    {
        $tenantId = (int) Tenant::query()->where('slug', 'standard-demo')->value('id');
        $this->setTenant($tenantId);

        return [
            $tenantId,
            User::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('role', 'tenant_admin')->firstOrFail(),
        ];
    }

    /**
     * @return array{int, User, User}
     */
    private function standardOwnerAndCashier(): array
    {
        [$tenantId, $owner] = $this->standardOwner();

        return [
            $tenantId,
            $owner,
            User::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('role', 'tenant_user')->firstOrFail(),
        ];
    }

    private function setTenant(int $tenantId): void
    {
        app(TenantContext::class)->set($tenantId);
    }

    private function login(User $user): string
    {
        app(TenantContext::class)->set(null);

        return $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'DemoPass123!',
        ])->assertOk()->json('token');
    }

    private function syncSale(string $token, string $shiftUuid, Product $product, int $sequence, array $overrides = []): TestResponse
    {
        $lineTotal = (float) ($overrides['line_total'] ?? $product->selling_price);
        $discount = (float) ($overrides['discount_amount'] ?? 0);
        $grandTotal = (float) ($overrides['grand_total'] ?? ($lineTotal - $discount));
        $saleUuid = (string) Str::uuid();

        return $this->withToken($token)->postJson('/api/sync/push', ['sales' => [[
            'uuid' => $saleUuid,
            'shift_uuid' => $shiftUuid,
            'order_number' => 'SALE-'.$sequence,
            'subtotal' => $lineTotal,
            'discount_amount' => $discount,
            'discount_reason' => $overrides['discount_reason'] ?? null,
            'grand_total' => $grandTotal,
            'sold_at' => now()->toIso8601String(),
            'offline_queued' => false,
            'sale_items' => [[
                'uuid' => (string) Str::uuid(),
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => 1,
                'unit_cost' => $product->cost_price,
                'unit_price' => $lineTotal,
                'line_total' => $lineTotal,
            ]],
            'payments' => [[
                'uuid' => (string) Str::uuid(),
                'method' => 'cash',
                'amount' => $grandTotal,
                'amount_tendered' => $grandTotal,
                'change_amount' => 0,
                'paid_at' => now()->toIso8601String(),
            ]],
        ]]]);
    }

    private function openShift(BusinessDay $businessDay, User $cashier, array $overrides = []): Shift
    {
        return Shift::create([
            'uuid' => (string) Str::uuid(),
            'store_id' => Store::query()->where('tenant_id', $businessDay->tenant_id)->orderBy('id')->value('id'),
            'cashier_id' => $cashier->id,
            'business_day_id' => $businessDay->id,
            'opened_at' => now(),
            'opening_cash' => 0,
            'total_cash_sales' => 0,
            'total_ewallet_sales' => 0,
            'expected_cash' => 0,
            'status' => 'open',
            ...$overrides,
        ]);
    }

    private function cartVoidPayload(Product $product, Shift $shift): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'shift_uuid' => $shift->uuid,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'qty_removed' => 1,
            'unit_price' => 20,
            'amount_voided' => 20,
            'action_type' => 'remove_item',
            'reason' => null,
            'occurred_at' => now()->toIso8601String(),
        ];
    }

    private function createSale(
        BusinessDay $businessDay,
        Shift $shift,
        User $cashier,
        Product $product,
        array $overrides = [],
    ): Sale {
        $subtotal = (float) ($overrides['subtotal'] ?? 50);
        $sale = Sale::create([
            'uuid' => (string) Str::uuid(),
            'store_id' => $shift->store_id,
            'shift_id' => $shift->id,
            'business_day_id' => $businessDay->id,
            'cashier_id' => $cashier->id,
            'order_number' => $overrides['order_number'] ?? 'VOID-'.Str::upper(Str::random(6)),
            'daily_order_no' => random_int(100, 99999),
            'subtotal' => $subtotal,
            'discount_amount' => $overrides['discount_amount'] ?? 0,
            'grand_total' => $overrides['grand_total'] ?? 50,
            'total_cost' => 10,
            'status' => 'completed',
            'sold_at' => now(),
            'customer_id' => $overrides['customer_id'] ?? null,
            'loyalty_stamps_earned' => $overrides['loyalty_stamps_earned'] ?? 0,
            'loyalty_stamps_redeemed' => $overrides['loyalty_stamps_redeemed'] ?? 0,
        ]);
        SaleItem::create([
            'uuid' => (string) Str::uuid(),
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => $subtotal / 25,
            'unit_cost' => 5,
            'unit_price' => 25,
            'line_total' => $subtotal,
            'batch_number' => $product->batch_number,
            'expiry_date' => $product->expiry_date,
        ]);
        Payment::create([
            'uuid' => (string) Str::uuid(),
            'sale_id' => $sale->id,
            'method' => 'cash',
            'amount' => $overrides['payment_amount'] ?? 50,
            'paid_at' => now(),
        ]);

        return $sale;
    }
}
