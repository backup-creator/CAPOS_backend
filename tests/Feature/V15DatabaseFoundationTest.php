<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class V15DatabaseFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_v15_schema_columns_and_backfill_are_present_and_idempotent(): void
    {
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('stores'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('drawer_movements'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('sale_refunds'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('sale_refund_items'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('refund_settlements'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('points_customers'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('points_loyalty_transactions'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('license_public_keys'));
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('license_signing_requests'));

        $this->assertTrue(DB::getSchemaBuilder()->hasColumns('sales', [
            'client_sale_id', 'store_id', 'tax_regime', 'gross_centavos',
            'net_centavos', 'receipt_json',
        ]));
        $this->assertTrue(DB::getSchemaBuilder()->hasColumns('sale_items', [
            'line_index', 'is_open_price', 'gross_centavos',
            'net_centavos', 'unit_cost_centavos',
        ]));
        $this->assertTrue(DB::getSchemaBuilder()->hasColumns('payments', [
            'tender_method', 'tendered_centavos', 'applied_centavos', 'change_centavos',
        ]));
        $this->assertTrue(DB::getSchemaBuilder()->hasColumns('shifts', [
            'store_id', 'opening_float_cents', 'opening_float_event_key',
            'z_snapshot_json', 'is_v15_immutable',
        ]));
        $this->assertTrue(DB::getSchemaBuilder()->hasColumns('products', [
            'cost_price_centavos', 'reorder_level', 'is_sc_pwd_eligible',
        ]));

        $this->artisan('capos:backfill-v15')->assertExitCode(0);
        $salesBefore = DB::table('sales')->sum('net_centavos');
        $shiftsBefore = DB::table('shifts')->sum('opening_float_cents');

        $this->artisan('capos:backfill-v15')->assertExitCode(0);

        $this->assertSame($salesBefore, DB::table('sales')->sum('net_centavos'));
        $this->assertSame($shiftsBefore, DB::table('shifts')->sum('opening_float_cents'));
        $this->artisan('capos:reconcile-v15')->assertExitCode(0);

        $this->assertGreaterThanOrEqual(
            DB::table('tenants')->count(),
            DB::table('stores')->count(),
        );
    }

    public function test_store_uuid_is_immutable_on_mysql_or_mariadb(): void
    {
        $this->requireDatabaseTriggers();
        $this->artisan('capos:backfill-v15')->assertExitCode(0);
        $store = DB::table('stores')->first();

        try {
            DB::table('stores')->where('id', $store->id)->update([
                'store_uuid' => (string) Str::uuid(),
            ]);
            $this->fail('Expected store_uuid mutation to raise SQLSTATE 45000.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('immutable', mb_strtolower($exception->getMessage()));
        }
    }

    public function test_closed_immutable_shift_cannot_be_updated_or_deleted_on_mysql_or_mariadb(): void
    {
        $this->requireDatabaseTriggers();
        $this->artisan('capos:backfill-v15')->assertExitCode(0);
        $store = DB::table('stores')->first();
        $tenant = DB::table('tenants')->where('id', $store->tenant_id)->first();
        $cashier = DB::table('users')->where('tenant_id', $tenant->id)->first();

        $shiftUuid = (string) Str::uuid();
        $shiftId = DB::table('shifts')->insertGetId([
            'uuid' => $shiftUuid,
            'device_name' => 'trigger-test',
            'cashier_id' => $cashier->id,
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'opened_at' => now(),
            'closed_at' => now(),
            'opening_cash' => 100,
            'opening_float_cents' => 10000,
            'status' => 'closed',
            'is_v15_immutable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            DB::table('shifts')->where('id', $shiftId)->update(['notes' => 'must fail']);
            $this->fail('Expected closed immutable shift update to raise SQLSTATE 45000.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('immutable', mb_strtolower($exception->getMessage()));
        }

        try {
            DB::table('shifts')->where('id', $shiftId)->delete();
            $this->fail('Expected closed immutable shift delete to raise SQLSTATE 45000.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('immutable', mb_strtolower($exception->getMessage()));
        }
    }

    public function test_append_only_ledgers_reject_updates_and_deletes_on_mysql_or_mariadb(): void
    {
        $this->requireDatabaseTriggers();
        $this->artisan('capos:backfill-v15')->assertExitCode(0);
        $store = DB::table('stores')->first();
        $shift = DB::table('shifts')
            ->where('store_id', $store->id)
            ->where('status', 'open')
            ->first();
        if (! $shift) {
            $tenant = DB::table('tenants')->where('id', $store->tenant_id)->first();
            $cashier = DB::table('users')->where('tenant_id', $tenant->id)->first();
            $shiftUuid = (string) Str::uuid();
            DB::table('shifts')->insert([
                'uuid' => $shiftUuid,
                'cashier_id' => $cashier->id,
                'tenant_id' => $tenant->id,
                'store_id' => $store->id,
                'opened_at' => now(),
                'opening_cash' => 100,
                'opening_float_cents' => 10000,
                'status' => 'open',
                'is_v15_immutable' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $shift = DB::table('shifts')->where('uuid', $shiftUuid)->first();
        }
        $eventKey = 'drawer-append-test';
        $drawerId = DB::table('drawer_movements')->insertGetId([
            'store_id' => $store->id,
            'store_uuid' => $store->store_uuid,
            'shift_id' => $shift->uuid,
            'event_key' => $eventKey,
            'movement_type' => 'PETTY_CASH_IN',
            'amount_centavos' => 100,
            'source_type' => 'PETTY_CASH',
            'source_id' => 'petty-test',
            'reason' => 'test',
            'created_at' => now(),
        ]);

        $this->assertTriggerRejects(fn () => DB::table('drawer_movements')->where('id', $drawerId)->update(['reason' => 'changed']));
        $this->assertTriggerRejects(fn () => DB::table('drawer_movements')->where('id', $drawerId)->delete());
        $this->assertUniqueConstraintViolation(fn () => DB::table('drawer_movements')->insert([
            'store_id' => $store->id,
            'store_uuid' => $store->store_uuid,
            'shift_id' => $shift->uuid,
            'event_key' => $eventKey,
            'movement_type' => 'PETTY_CASH_OUT',
            'amount_centavos' => -100,
            'source_type' => 'PETTY_CASH',
            'source_id' => 'petty-test-duplicate',
            'reason' => 'duplicate event test',
            'created_at' => now(),
        ]));

        $refundId = (string) Str::uuid();
        DB::table('sale_refunds')->insert([
            'id' => $refundId,
            'store_id' => $store->id,
            'store_uuid' => $store->store_uuid,
            'original_sale_id' => 'sale-test',
            'refund_shift_id' => $shift->uuid,
            'total_refund_centavos' => 100,
            'reason' => 'test',
            'authorized_by_user_id' => 1,
            'authorized_by_role' => 'tenant_admin',
            'created_at' => now(),
        ]);
        $this->assertTriggerRejects(fn () => DB::table('sale_refunds')->where('id', $refundId)->update(['reason' => 'changed']));
        $this->assertTriggerRejects(fn () => DB::table('sale_refunds')->where('id', $refundId)->delete());

        $refundItemId = DB::table('sale_refund_items')->insertGetId([
            'refund_id' => $refundId,
            'sale_item_id' => 'item-test',
            'quantity' => 1,
            'refund_amount_centavos' => 100,
            'stock_disposition' => 'DAMAGED',
            'is_open_price' => false,
        ]);
        $this->assertTriggerRejects(fn () => DB::table('sale_refund_items')->where('id', $refundItemId)->update(['quantity' => 2]));
        $this->assertTriggerRejects(fn () => DB::table('sale_refund_items')->where('id', $refundItemId)->delete());

        $customerId = (string) Str::uuid();
        DB::table('points_customers')->insert([
            'id' => $customerId,
            'store_id' => $store->id,
            'store_uuid' => $store->store_uuid,
            'name' => 'Points Test',
            'points_balance' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pointsId = DB::table('points_loyalty_transactions')->insertGetId([
            'store_id' => $store->id,
            'store_uuid' => $store->store_uuid,
            'event_key' => 'sale:points-test:loyalty:earn',
            'points_customer_id' => $customerId,
            'transaction_type' => 'EARN',
            'points_delta' => 10,
            'balance_after' => 10,
            'created_at' => now(),
        ]);
        $this->assertTriggerRejects(fn () => DB::table('points_loyalty_transactions')->where('id', $pointsId)->update(['points_delta' => 11]));
        $this->assertTriggerRejects(fn () => DB::table('points_loyalty_transactions')->where('id', $pointsId)->delete());
        $this->assertUniqueConstraintViolation(fn () => DB::table('points_loyalty_transactions')->insert([
            'store_id' => $store->id,
            'store_uuid' => $store->store_uuid,
            'event_key' => 'sale:points-test:loyalty:earn',
            'points_customer_id' => $customerId,
            'transaction_type' => 'EARN',
            'points_delta' => 5,
            'balance_after' => 15,
            'created_at' => now(),
        ]));
    }

    public function test_opening_float_duplicate_and_settlement_transition_rules_on_mysql_or_mariadb(): void
    {
        $this->requireDatabaseTriggers();
        $this->artisan('capos:backfill-v15')->assertExitCode(0);
        $store = DB::table('stores')->first();
        $tenant = Tenant::query()->whereKey($store->tenant_id)->firstOrFail();
        $cashier = DB::table('users')->where('tenant_id', $tenant->id)->first();

        $shiftUuid = (string) Str::uuid();
        $shiftId = DB::table('shifts')->insertGetId([
            'uuid' => $shiftUuid,
            'cashier_id' => $cashier->id,
            'tenant_id' => $tenant->id,
            'store_id' => $store->id,
            'opened_at' => now(),
            'opening_cash' => 100,
            'opening_float_cents' => 10000,
            'status' => 'open',
            'is_v15_immutable' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertGreaterThan(0, $shiftId);

        $event = [
            'store_id' => $store->id,
            'store_uuid' => $store->store_uuid,
            'shift_id' => $shiftUuid,
            'movement_type' => 'OPENING_FLOAT',
            'amount_centavos' => 10000,
            'source_type' => 'SHIFT',
            'source_id' => $shiftUuid,
            'created_at' => now(),
        ];
        DB::table('drawer_movements')->insert([...$event, 'event_key' => 'opening-one']);
        $this->assertTriggerRejects(fn () => DB::table('drawer_movements')->insert([
            ...$event,
            'event_key' => 'opening-two',
        ]));

        $refundId = (string) Str::uuid();
        DB::table('sale_refunds')->insert([
            'id' => $refundId,
            'store_id' => $store->id,
            'store_uuid' => $store->store_uuid,
            'original_sale_id' => 'sale-test',
            'refund_shift_id' => $shiftUuid,
            'total_refund_centavos' => 100,
            'reason' => 'test',
            'authorized_by_user_id' => $cashier->id,
            'authorized_by_role' => 'tenant_admin',
            'created_at' => now(),
        ]);
        $settlementId = (string) Str::uuid();
        DB::table('refund_settlements')->insert([
            'id' => $settlementId,
            'refund_id' => $refundId,
            'refund_method' => 'GCASH',
            'amount_centavos' => 100,
            'settlement_state' => 'PENDING',
            'created_at' => now(),
        ]);

        DB::table('refund_settlements')->where('id', $settlementId)->update([
            'settlement_state' => 'CONFIRMED',
            'confirmed_at' => now(),
        ]);
        $this->assertTriggerRejects(fn () => DB::table('refund_settlements')->where('id', $settlementId)->update([
            'settlement_state' => 'PENDING',
        ]));
        $this->assertTriggerRejects(fn () => DB::table('refund_settlements')->where('id', $settlementId)->update([
            'amount_centavos' => 99,
        ]));
        $this->assertTriggerRejects(fn () => DB::table('refund_settlements')->where('id', $settlementId)->delete());
    }

    private function requireDatabaseTriggers(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL/MariaDB trigger enforcement is only available outside the SQLite test driver.');
        }
    }

    private function assertTriggerRejects(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected a database trigger to raise SQLSTATE 45000.');
        } catch (\Throwable $exception) {
            $this->assertTrue(
                str_contains(mb_strtolower($exception->getMessage()), '45000')
                    || str_contains(mb_strtolower($exception->getMessage()), 'append-only')
                    || str_contains(mb_strtolower($exception->getMessage()), 'immutable')
                    || str_contains(mb_strtolower($exception->getMessage()), 'transition')
                    || str_contains(mb_strtolower($exception->getMessage()), 'opening')
                    || str_contains(mb_strtolower($exception->getMessage()), 'cannot be deleted'),
                $exception->getMessage(),
            );
        }
    }

    private function assertUniqueConstraintViolation(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected a duplicate event_key unique-constraint violation.');
        } catch (\Throwable $exception) {
            $message = mb_strtolower($exception->getMessage());
            $this->assertTrue(
                str_contains($message, 'sqlstate[23000]')
                    || str_contains($message, '1062')
                    || str_contains($message, 'duplicate entry')
                    || str_contains($message, 'unique'),
                $exception->getMessage(),
            );
        }
    }
}
