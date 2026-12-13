<?php

namespace Tests\Feature;

use App\Models\BusinessDay;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BusinessDayTest extends TestCase
{
    use RefreshDatabase;

    public function test_start_and_end_of_day_require_an_admin_pin(): void
    {
        [$admin, $cashier] = $this->standardUsers();
        $this->closeSeededBusinessDay();
        $this->travelTo(now()->addDay());

        $this->actingAs($admin)->postJson('/api/pos/business-day/start', [
            'pin' => '111111',
        ])->assertUnprocessable();

        $this->actingAs($admin)->postJson('/api/pos/business-day/start', [
            'pin' => '123456',
        ])->assertCreated();

        $this->actingAs($admin)->postJson('/api/pos/business-day/end', [
            'pin' => '111111',
        ])->assertUnprocessable();

        $this->assertSame('tenant_user', $cashier->role);
    }

    public function test_starting_a_business_day_rejects_an_open_day_and_a_reused_business_date(): void
    {
        [$admin] = $this->standardUsers();

        $this->actingAs($admin)->postJson('/api/pos/business-day/start', [
            'pin' => '123456',
        ])->assertUnprocessable()->assertJsonValidationErrors('business_day');

        BusinessDay::query()->where('status', 'open')->firstOrFail()
            ->update(['business_date' => today()->toDateString()]);
        $this->closeSeededBusinessDay();

        $this->actingAs($admin)->postJson('/api/pos/business-day/start', [
            'pin' => '123456',
        ])->assertUnprocessable()->assertJsonValidationErrors('business_day');
    }

    public function test_two_stores_can_open_and_close_business_days_independently_on_the_same_date(): void
    {
        [$admin] = $this->standardUsers();
        $stores = collect(['Main Branch', 'Second Branch'])->map(fn (string $name): Store => Store::create([
            'tenant_id' => $admin->tenant_id,
            'store_uuid' => (string) Str::uuid(),
            'name' => $name,
            'tax_regime' => 'NON_VAT',
        ]));

        foreach ($stores as $store) {
            $this->actingAs($admin)->postJson('/api/pos/business-day/start', [
                'pin' => '123456',
                'store_uuid' => $store->store_uuid,
            ])->assertCreated()
                ->assertJsonPath('business_day.store_uuid', $store->store_uuid)
                ->assertJsonPath('business_day.status', 'open');
        }

        foreach ($stores as $store) {
            $this->actingAs($admin)->postJson('/api/pos/business-day/end', [
                'pin' => '123456',
                'store_uuid' => $store->store_uuid,
            ])->assertOk()
                ->assertJsonPath('business_day.status', 'closed');
        }

        $this->assertSame(
            2,
            BusinessDay::query()
                ->whereIn('store_id', $stores->pluck('id'))
                ->whereDate('business_date', today(config('app.timezone')))
                ->where('status', 'closed')
                ->count(),
        );
    }

    public function test_x_reading_and_z_reading_snapshot_totals_and_next_day_resets_live_totals(): void
    {
        [$admin, $cashier] = $this->standardUsers();
        $this->closeSeededBusinessDay();
        $this->travelTo(now()->addDay());
        $this->actingAs($admin)->postJson('/api/pos/business-day/start', [
            'pin' => '123456',
        ])->assertCreated();
        $businessDay = BusinessDay::query()->where('status', 'open')->firstOrFail();

        $shift = Shift::create([
            'uuid' => (string) Str::uuid(),
            'store_id' => Store::query()->where('tenant_id', $admin->tenant_id)->orderBy('id')->value('id'),
            'cashier_id' => $cashier->id,
            'business_day_id' => $businessDay->id,
            'opened_at' => now(),
            'opening_cash' => 100,
            'total_cash_sales' => 20,
            'total_ewallet_sales' => 6,
            'expected_cash' => 120,
            'status' => 'open',
        ]);
        $sale = Sale::create([
            'uuid' => (string) Str::uuid(),
            'shift_id' => $shift->id,
            'business_day_id' => $businessDay->id,
            'cashier_id' => $cashier->id,
            'order_number' => 'BD-001',
            'daily_order_no' => 1,
            'subtotal' => 30,
            'discount_amount' => 3,
            'loyalty_discount_php' => 1,
            'grand_total' => 26,
            'total_cost' => 10,
            'status' => 'completed',
            'sold_at' => now(),
        ]);
        Payment::create([
            'uuid' => (string) Str::uuid(),
            'sale_id' => $sale->id,
            'method' => 'cash',
            'amount' => 20,
            'paid_at' => now(),
        ]);
        Payment::create([
            'uuid' => (string) Str::uuid(),
            'sale_id' => $sale->id,
            'method' => 'gcash',
            'amount' => 6,
            'paid_at' => now(),
        ]);

        $this->actingAs($admin)->getJson('/api/pos/shifts/current/x-reading')
            ->assertOk()
            ->assertJsonPath('totals.cash_sales', 20)
            ->assertJsonPath('totals.gcash_sales', 6)
            ->assertJsonPath('totals.expected_cash', 120)
            ->assertJsonPath('totals.transactions_count', 1);
        $this->actingAs($admin)->getJson('/api/pos/business-day/z-reading-preview')
            ->assertOk()
            ->assertJsonPath('can_close', false)
            ->assertJsonPath('open_shifts_count', 1);

        $this->actingAs($admin)->postJson('/api/pos/business-day/end', [
            'pin' => '123456',
        ])->assertUnprocessable()->assertJsonValidationErrors('shifts');

        $this->actingAs($cashier)->postJson('/api/pos/shifts/'.$shift->uuid.'/end', [
            'pin' => '111111',
            'actual_cash' => 119,
        ])->assertOk();

        $previousReadings = BusinessDay::query()
            ->where('status', 'closed')
            ->whereNotNull('z_reading_number');
        $previousCumulative = (float) $previousReadings->max('cumulative_grand_total');
        $previousZReading = (int) $previousReadings->max('z_reading_number');
        $closed = $this->actingAs($admin)->postJson('/api/pos/business-day/end', [
            'pin' => '123456',
        ])->assertOk()
            ->assertJsonPath('business_day.gross_sales', '30.00')
            ->assertJsonPath('business_day.discounts_total', '2.00')
            ->assertJsonPath('business_day.loyalty_discounts_total', '1.00')
            ->assertJsonPath('business_day.net_sales', '26.00')
            ->assertJsonPath('business_day.cash_total', '20.00')
            ->assertJsonPath('business_day.gcash_total', '6.00')
            ->assertJsonPath('business_day.expected_cash_total', '120.00')
            ->assertJsonPath('business_day.actual_cash_total', '119.00')
            ->assertJsonPath('business_day.cash_variance_total', '-1.00')
            ->assertJsonPath('business_day.transactions_count', 1);

        $this->assertEquals($previousCumulative + 26, (float) $closed->json('business_day.cumulative_grand_total'));
        $this->assertSame($previousZReading + 1, (int) $closed->json('business_day.z_reading_number'));
        $this->assertDatabaseHas('sales', ['id' => $sale->id, 'business_day_id' => $businessDay->id]);

        $this->travelTo(now()->addDay());
        $this->actingAs($admin)->postJson('/api/pos/business-day/start', [
            'pin' => '123456',
        ])->assertCreated();
        $this->actingAs($admin)->getJson('/api/pos/business-day/current')
            ->assertOk()
            ->assertJsonPath('business_day.live_totals.net_sales', 0)
            ->assertJsonPath('business_day.live_totals.daily_order_count', 0);
        $this->assertDatabaseHas('sales', ['id' => $sale->id]);
    }

    public function test_same_day_reopen_preserves_z_history_and_continues_receipt_numbering(): void
    {
        [$admin, $cashier] = $this->standardUsers();
        $businessDay = $this->closeTodayWithZReading($admin);
        $shift = Shift::query()->where('business_day_id', $businessDay->id)->firstOrFail();
        $previousCumulative = (float) BusinessDay::query()
            ->whereNotNull('z_reading_number')
            ->whereDate('business_date', '<', $businessDay->business_date->toDateString())
            ->orderByDesc('z_reading_number')
            ->value('cumulative_grand_total');
        $oldSaleUuid = (string) Str::uuid();
        Sale::create([
            'uuid' => $oldSaleUuid,
            'shift_id' => $shift->id,
            'business_day_id' => $businessDay->id,
            'cashier_id' => $cashier->id,
            'order_number' => 'OLD-RECEIPT-007',
            'daily_order_no' => 7,
            'subtotal' => 100,
            'discount_amount' => 0,
            'grand_total' => 100,
            'total_cost' => 50,
            'status' => 'completed',
            'sold_at' => now()->subMinute(),
        ]);
        $existingDayNetSales = (float) Sale::query()
            ->where('business_day_id', $businessDay->id)
            ->where('status', 'completed')
            ->sum('grand_total');
        $businessDay->update([
            'gross_sales' => $existingDayNetSales,
            'net_sales' => $existingDayNetSales,
            'transactions_count' => Sale::query()
                ->where('business_day_id', $businessDay->id)
                ->where('status', 'completed')
                ->count(),
            'first_receipt_no' => 'OLD-RECEIPT-007',
            'last_receipt_no' => 'OLD-RECEIPT-007',
            'cumulative_grand_total' => $previousCumulative + $existingDayNetSales,
        ]);
        $reason = 'Correcting a finalized day';

        $this->actingAs($admin)->postJson('/pos/terminal/business-day/reopen', [
            'pin' => '123456',
            'reason' => $reason,
        ])->assertOk()
            ->assertJsonPath('business_day.status', 'open')
            ->assertJsonPath('business_day.z_reading_number', null)
            ->assertJsonPath('latest_z_reading.business_date', $businessDay->business_date->toDateString())
            ->assertJsonPath('latest_z_reading.z_reading_number', $businessDay->z_reading_number)
            ->assertJsonPath('latest_z_reading.last_receipt_no', 'OLD-RECEIPT-007')
            ->assertJsonPath('latest_z_reading.reopen_reason', $reason);

        $this->assertDatabaseHas('business_days', [
            'id' => $businessDay->id,
            'status' => 'open',
            'z_reading_number' => null,
        ]);
        $this->assertDatabaseHas('sales', [
            'uuid' => $oldSaleUuid,
            'business_day_id' => $businessDay->id,
            'daily_order_no' => 7,
        ]);
        $auditEntry = DB::table('tenant_audit_logs')
            ->where('tenant_id', $admin->tenant_id)
            ->where('action', 'business_day.reopened')
            ->first();
        $this->assertNotNull($auditEntry);
        $auditMetadata = json_decode($auditEntry->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($reason, $auditMetadata['reason']);
        $this->assertSame($businessDay->z_reading_number, $auditMetadata['reading_snapshot']['z_reading_number']);

        $this->actingAs($admin)->get('/eod-reports')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('pos/BusinessDayReports')
            ->where('readings.data.0.z_reading_number', $businessDay->z_reading_number)
            ->where('readings.data.0.reopen_reason', $reason));

        $adminToken = $this->postJson('/api/v1/mobile/auth/login', [
            'email' => $admin->email,
            'password' => 'DemoPass123!',
            'device_name' => 'business-day-reopen-admin',
        ])->assertOk()->json('token');
        $cashierToken = $this->postJson('/api/v1/mobile/auth/login', [
            'email' => $cashier->email,
            'password' => 'DemoPass123!',
            'device_name' => 'business-day-reopen-cashier',
        ])->assertOk()->json('token');
        $product = Product::query()->where('is_active', true)->firstOrFail();
        $newShiftUuid = (string) Str::uuid();

        $this->withBearerToken($cashierToken)->postJson('/api/v1/mobile/shifts/start', [
            'uuid' => $newShiftUuid,
            'pin' => '111111',
            'opening_cash' => 0,
        ])->assertCreated();

        $saleAmount = (float) $product->selling_price;
        $newSale = $this->withBearerToken($cashierToken)->postJson('/api/v1/mobile/sales/sync', [
            'sale' => [
                'client_sale_id' => (string) Str::uuid(),
                'shift_uuid' => $newShiftUuid,
                'order_number' => 'REOPENED-DAY-NEXT-SALE',
                'subtotal' => $saleAmount,
                'discount_amount' => 0,
                'grand_total' => $saleAmount,
                'sold_at' => now()->toIso8601String(),
                'offline_queued' => true,
                'sale_items' => [[
                    'uuid' => (string) Str::uuid(),
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => 1,
                    'unit_cost' => $product->cost_price,
                    'unit_price' => $saleAmount,
                    'line_total' => $saleAmount,
                ]],
                'payments' => [[
                    'uuid' => (string) Str::uuid(),
                    'method' => 'cash',
                    'amount' => $saleAmount,
                    'amount_tendered' => $saleAmount,
                    'change_amount' => 0,
                    'paid_at' => now()->toIso8601String(),
                ]],
            ],
        ])->assertOk()
            ->assertJsonPath('sales.0.sale.daily_order_no', 8);

        $this->withBearerToken($cashierToken)->postJson('/api/v1/mobile/shifts/end', [
            'shift_uuid' => $newShiftUuid,
            'pin' => '111111',
            'actual_cash' => $saleAmount,
        ])->assertOk();

        $closedReading = $this->withBearerToken($adminToken)->postJson('/api/v1/mobile/business-day/end', [
            'pin' => '123456',
        ])->assertOk()
            ->assertJsonPath('business_day.z_reading_number', $businessDay->z_reading_number + 1)
            ->assertJsonPath('latest_z_reading.z_reading_number', $businessDay->z_reading_number + 1)
            ->assertJsonPath('business_date_today', $businessDay->business_date->toDateString())
            ->assertJsonPath('business_day.last_receipt_no', $newSale->json('sales.0.receipt_no'));

        $this->assertEquals(
            $previousCumulative + $existingDayNetSales + $saleAmount,
            (float) $closedReading->json('business_day.cumulative_grand_total'),
        );
        $this->assertDatabaseHas('sales', ['uuid' => $oldSaleUuid, 'daily_order_no' => 7]);
        $this->actingAs($admin)->get('/eod-reports')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('pos/BusinessDayReports')
            ->where('readings.data.0.z_reading_number', $businessDay->z_reading_number + 1)
            ->where('readings.data.1.z_reading_number', $businessDay->z_reading_number)
            ->where('readings.data.1.reopen_reason', $reason));
    }

    public function test_reopening_requires_a_manager_pin_reason_and_closed_shifts(): void
    {
        [$admin, $cashier] = $this->standardUsers();
        $businessDay = $this->closeTodayWithZReading($admin);
        $shift = Shift::query()->where('business_day_id', $businessDay->id)->firstOrFail();

        $this->actingAs($admin)->postJson('/api/pos/business-day/reopen', [
            'pin' => '123456',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');

        $this->actingAs($admin)->postJson('/api/pos/business-day/reopen', [
            'pin' => '123456',
            'reason' => '     ',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');

        $this->actingAs($admin)->postJson('/api/pos/business-day/reopen', [
            'pin' => '111111',
            'reason' => 'Correcting a finalized day',
        ])->assertUnprocessable()->assertJsonValidationErrors('pin');

        $this->actingAs($cashier)->postJson('/api/pos/business-day/reopen', [
            'pin' => '123456',
            'reason' => 'Correcting a finalized day',
        ])->assertForbidden();

        Shift::create([
            'uuid' => (string) Str::uuid(),
            'cashier_id' => $cashier->id,
            'business_day_id' => $businessDay->id,
            'opened_at' => now(),
            'opening_cash' => 0,
            'expected_cash' => 0,
            'status' => 'open',
            'is_v15_immutable' => true,
        ]);
        $this->actingAs($admin)->postJson('/api/pos/business-day/reopen', [
            'pin' => '123456',
            'reason' => 'Correcting a finalized day',
        ])->assertUnprocessable()->assertJsonValidationErrors('shifts');

        $this->assertDatabaseHas('business_days', [
            'id' => $businessDay->id,
            'status' => 'closed',
            'z_reading_number' => $businessDay->z_reading_number,
        ]);
        $this->assertDatabaseMissing('tenant_audit_logs', [
            'tenant_id' => $admin->tenant_id,
            'action' => 'business_day.reopened',
        ]);
    }

    private function closeTodayWithZReading(User $admin): BusinessDay
    {
        $this->closeSeededBusinessDay();
        $businessDay = BusinessDay::query()->where('status', 'closed')->latest('id')->firstOrFail();
        $zReadingNumber = (int) BusinessDay::query()->whereNotNull('z_reading_number')->max('z_reading_number') + 1;
        $businessDay->update([
            'business_date' => now(config('app.timezone'))->toDateString(),
            'z_reading_number' => $zReadingNumber,
            'closed_by' => $admin->id,
            'closed_at' => now(),
        ]);

        return $businessDay->refresh();
    }

    private function withBearerToken(string $token): static
    {
        Auth::forgetGuards();

        return $this->withToken($token);
    }

    private function standardUsers(): array
    {
        $tenantId = (int) Tenant::query()->where('slug', 'standard-demo')->value('id');
        app(TenantContext::class)->set($tenantId);

        return [
            User::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('role', 'tenant_admin')->firstOrFail(),
            User::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('role', 'tenant_user')->firstOrFail(),
        ];
    }

    private function closeSeededBusinessDay(): void
    {
        $businessDay = BusinessDay::query()->where('status', 'open')->firstOrFail();
        Shift::query()->where('business_day_id', $businessDay->id)->update([
            'status' => 'closed',
            'closed_at' => now(),
            'actual_cash' => 1000,
        ]);
        $businessDay->update(['status' => 'closed', 'closed_at' => now()]);
    }
}
