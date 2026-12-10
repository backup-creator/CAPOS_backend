<?php

namespace Tests\Feature\MobileSync;

use App\Models\Store;
use App\Models\Tenant;
use App\Support\PayloadSanitizer;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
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
}
