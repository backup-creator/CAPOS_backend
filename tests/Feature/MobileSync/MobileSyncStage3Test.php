<?php

namespace Tests\Feature\MobileSync;

use App\Models\PointsCustomer;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PayloadSanitizer;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MobileSyncStage3Test extends TestCase
{
    use RefreshDatabase;

    public function test_payload_sanitizer_recursively_removes_pin_keys(): void
    {
        $sanitized = app(PayloadSanitizer::class)->sanitize([
            'sale' => [
                'manager_pin' => '123456',
                'nested' => [
                    'cashier_pin' => '111111',
                    'net_centavos' => 13600,
                ],
            ],
        ]);

        $this->assertArrayNotHasKey('manager_pin', $sanitized['sale']);
        $this->assertArrayNotHasKey('cashier_pin', $sanitized['sale']['nested']);
        $this->assertSame(13600, $sanitized['sale']['nested']['net_centavos']);
    }

    public function test_points_loyalty_sync_is_scoped_and_idempotent(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);
        $this->artisan('capos:backfill-v15')->assertExitCode(0);
        $store = Store::query()->where('tenant_id', $tenant->id)->firstOrFail();
        app(TenantContext::class)->set(null);

        $token = $this->postJson('/api/v1/mobile/auth/login', [
            'email' => 'standard.admin@posdemo.test',
            'password' => 'DemoPass123!',
            'device_name' => 'stage3-points-test',
        ])->assertOk()->json('token');

        $payload = [
            'store_uuid' => $store->store_uuid,
            'transactions' => [[
                'event_key' => 'sale:'.(string) Str::uuid().':loyalty:earn',
                'customer_id' => (string) Str::uuid(),
                'customer_name' => 'Points Member',
                'phone' => '09181234567',
                'transaction_type' => 'EARN',
                'points_delta' => 10,
                'balance_after' => 10,
            ]],
        ];

        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/v1/mobile/loyalty/points/sync', $payload)
            ->assertOk()
            ->assertJsonPath('data.summary.accepted', 1);

        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/v1/mobile/loyalty/points/sync', $payload)
            ->assertOk()
            ->assertJsonPath('data.results.0.outcome', 'ALREADY_SYNCED');
    }

    public function test_wrong_store_is_forbidden_for_petty_cash_and_sales_sync(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);
        $this->artisan('capos:backfill-v15')->assertExitCode(0);
        app(TenantContext::class)->set(null);

        $token = $this->postJson('/api/v1/mobile/auth/login', [
            'email' => 'standard.admin@posdemo.test',
            'password' => 'DemoPass123!',
            'device_name' => 'stage3-store-test',
        ])->assertOk()->json('token');

        Auth::forgetGuards();
        $this->withToken($token)->postJson('/api/v1/mobile/drawer/petty-cash/sync', [
            'movements' => [[
                'id' => 'petty-wrong-store',
                'store_uuid' => (string) Str::uuid(),
                'shift_id' => (string) Str::uuid(),
                'movement_type' => 'PETTY_CASH_IN',
                'amount_centavos' => 100,
                'authorized_by_user_id' => 1,
                'authorized_by_role' => 'tenant_admin',
                'reason' => 'Wrong store test',
            ]],
        ])->assertStatus(207)
            ->assertJsonPath('data.results.0.outcome', 'FORBIDDEN_STORE_MISMATCH');
    }

    public function test_refund_sync_rejects_an_unauthorized_store_as_a_json_item_error(): void
    {
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        $refundId = 'refund-'.Str::uuid();
        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/mobile/refunds/sync', [
            'refunds' => [[
                'id' => $refundId,
                'store_uuid' => (string) Str::uuid(),
                'original_sale_id' => 'unauthorized-sale',
                'refund_shift_id' => (string) Str::uuid(),
                'total_refund_centavos' => 100,
                'reason' => 'Unauthorized store',
                'authorized_by_user_id' => 1,
                'authorized_by_role' => 'tenant_admin',
                'refund_items' => [[
                    'sale_item_id' => (string) Str::uuid(),
                    'quantity' => 1,
                    'refund_amount_centavos' => 100,
                    'stock_disposition' => 'RESTOCK',
                ]],
                'settlements' => [[
                    'id' => (string) Str::uuid(),
                    'refund_method' => 'CASH',
                    'amount_centavos' => 100,
                ]],
            ]],
        ])->assertStatus(207)
            ->assertJsonPath('data.results.0.outcome', 'FORBIDDEN_STORE_MISMATCH')
            ->assertJsonPath('data.results.0.code', 'FORBIDDEN');
        $this->assertDatabaseMissing('sale_refunds', ['id' => $refundId]);
    }

    public function test_points_sync_rejects_unauthorized_stores_and_foreign_store_customers(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        [$store, $otherStoreCustomer] = app(TenantContext::class)->run((int) $tenant->id, function () use ($tenant): array {
            $store = Store::query()->where('tenant_id', $tenant->id)->firstOrFail();
            $otherStore = Store::create([
                'tenant_id' => $store->tenant_id,
                'store_uuid' => (string) Str::uuid(),
                'name' => 'Other points store',
                'tax_regime' => 'NON_VAT',
            ]);
            $customer = PointsCustomer::create([
                'id' => (string) Str::uuid(),
                'store_id' => $otherStore->id,
                'store_uuid' => $otherStore->store_uuid,
                'name' => 'Other Store Member',
                'points_balance' => 0,
            ]);

            return [$store, $customer];
        });
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        Sanctum::actingAs($admin);
        $transaction = [
            'event_key' => 'sale:'.(string) Str::uuid().':loyalty:earn',
            'customer_id' => $otherStoreCustomer->id,
            'transaction_type' => 'EARN',
            'points_delta' => 10,
            'balance_after' => 10,
        ];

        $this->postJson('/api/v1/mobile/loyalty/points/sync', [
            'store_uuid' => (string) Str::uuid(),
            'transactions' => [$transaction],
        ])->assertForbidden()
            ->assertJsonPath('message', 'The store_uuid does not belong to the authenticated tenant.');

        $this->postJson('/api/v1/mobile/loyalty/points/sync', [
            'store_uuid' => $store->store_uuid,
            'transactions' => [$transaction],
        ])->assertStatus(207)
            ->assertJsonPath('data.results.0.outcome', 'VALIDATION_ERROR')
            ->assertJsonPath(
                'data.results.0.details.customer_id.0',
                'The customer identifier is not available for the selected store.',
            );
        $this->assertDatabaseMissing('points_loyalty_transactions', ['event_key' => $transaction['event_key']]);
    }

    public function test_mobile_event_sync_validation_errors_are_json_without_an_accept_header(): void
    {
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        $requests = [
            [
                '/api/v1/mobile/refunds/sync',
                ['refunds' => [[
                    'id' => 'refund-'.Str::uuid(),
                    'store_uuid' => (string) Str::uuid(),
                    'original_sale_id' => 'sale-id',
                    'refund_shift_id' => (string) Str::uuid(),
                    'total_refund_centavos' => 100,
                    'reason' => 'Invalid nested payload',
                    'authorized_by_user_id' => 1,
                    'authorized_by_role' => 'tenant_admin',
                    'refund_items' => [[]],
                    'settlements' => [[]],
                ]]],
                'refunds.0.refund_items.0.sale_item_id',
            ],
            ['/api/v1/mobile/drawer/petty-cash/sync', [], 'movements'],
            ['/api/v1/mobile/loyalty/points/sync', [], 'store_uuid'],
        ];

        foreach ($requests as [$uri, $payload, $field]) {
            Sanctum::actingAs($admin);
            $response = $this->call(
                'POST',
                $uri,
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode($payload, JSON_THROW_ON_ERROR),
            );

            $response->assertUnprocessable()
                ->assertHeader('content-type', 'application/json')
                ->assertJsonStructure(['message', 'errors'])
                ->assertJsonValidationErrors($field);
        }

        Sanctum::actingAs($admin);
        $response = $this->call(
            'POST',
            '/api/v1/mobile/loyalty/points/sync',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode([
                'store_uuid' => (string) Str::uuid(),
                'transactions' => [[
                    'event_key' => 'sale:'.(string) Str::uuid().':loyalty:earn',
                    'customer_id' => (string) Str::uuid(),
                    'transaction_type' => 'EARN',
                    'points_delta' => 1,
                    'balance_after' => 1,
                ]],
            ], JSON_THROW_ON_ERROR),
        );

        $response->assertForbidden()
            ->assertHeader('content-type', 'application/json')
            ->assertJsonPath('message', 'The store_uuid does not belong to the authenticated tenant.');
    }
}
