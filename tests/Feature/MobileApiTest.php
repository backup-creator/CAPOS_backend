<?php

namespace Tests\Feature;

use App\Models\BusinessDay;
use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryLog;
use App\Models\LoyaltyTransaction;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shift;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\TenantApiUsageDaily;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\PosPinService;
use App\Services\TenantWorkspaceService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MobileApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_mobile_login_rotates_device_tokens_and_me_logout_work(): void
    {
        app(TenantContext::class)->set(null);
        $credentials = [
            'email' => 'standard.admin@posdemo.test',
            'password' => 'DemoPass123!',
            'device_name' => 'android-register-01',
        ];

        $first = $this->postJson('/api/v1/mobile/auth/login', $credentials)
            ->assertOk()
            ->assertJsonStructure([
                'token',
                'user' => ['id', 'name', 'email', 'role'],
                'tenant' => ['id', 'name', 'slug', 'store_archetype'],
                'permissions' => ['can_manage_catalog', 'can_adjust_stock', 'can_manage_staff'],
                'entitlements' => ['plan', 'available_modules', 'enabled_modules'],
                'subscription' => ['status', 'cancel_at_period_end', 'trial_ends_at', 'current_period_end', 'grace_period_ends_at'],
                'stores' => [['store_uuid', 'name', 'tenant_uuid', 'tenant_name', 'is_child_workspace']],
                'receipt_settings' => ['store_name', 'receipt_footer_note', 'receipt_paper_width'],
            ]);
        $this->assertEqualsCanonicalizing(
            ['token', 'user', 'permissions', 'stores', 'tenant', 'entitlements', 'subscription', 'store_settings', 'receipt_settings'],
            array_keys($first->json()),
        );
        $firstToken = $first->json('token');
        $admin = User::withoutGlobalScopes()->where('email', $credentials['email'])->firstOrFail();

        $this->withToken($firstToken)->getJson('/api/v1/mobile/auth/me')
            ->assertOk()
            ->assertJsonPath('tenant.slug', 'standard-demo')
            ->assertJsonPath('user.id', $admin->id);

        $second = $this->postJson('/api/v1/mobile/auth/login', $credentials)->assertOk();
        $this->assertNotSame($firstToken, $second->json('token'));
        $this->assertSame(1, $admin->tokens()->where('name', $credentials['device_name'])->count());
        $this->assertDatabaseMissing('personal_access_tokens', [
            'token' => hash('sha256', explode('|', $firstToken, 2)[1]),
        ]);
        Auth::forgetGuards();
        $this->withMobileToken($firstToken)->getJson('/api/v1/mobile/auth/me')->assertUnauthorized();

        Auth::forgetGuards();
        $this->withMobileToken($second->json('token'))->postJson('/api/v1/mobile/auth/logout')->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', [
            'token' => hash('sha256', explode('|', $second->json('token'), 2)[1]),
        ]);
        Auth::forgetGuards();
        $this->withMobileToken($second->json('token'))->getJson('/api/v1/mobile/auth/me')->assertUnauthorized();
    }

    public function test_mobile_login_and_me_return_all_authorized_stores_for_multi_store_users(): void
    {
        app(TenantContext::class)->set(null);
        $tenantId = (int) Tenant::query()->where('slug', 'standard-demo')->value('id');
        $tenant = Tenant::query()->findOrFail($tenantId);
        $firstStore = Store::create([
            'tenant_id' => $tenantId,
            'store_uuid' => (string) Str::uuid(),
            'name' => 'Mobile Identity Branch A',
            'tax_regime' => 'NON_VAT',
        ]);
        $secondStore = Store::create([
            'tenant_id' => $tenantId,
            'store_uuid' => (string) Str::uuid(),
            'name' => 'Mobile Identity Branch B',
            'tax_regime' => 'NON_VAT',
        ]);
        $user = app(TenantContext::class)->run($tenantId, function () use ($firstStore, $secondStore, $tenantId): User {
            $user = User::create([
                'name' => 'Multi-Store Mobile Staff',
                'email' => 'multi-store-mobile@example.test',
                'password' => 'DemoPass123!',
                'role' => 'tenant_user',
                'is_active' => true,
            ]);
            $user->stores()->attach([
                $firstStore->id => ['tenant_id' => $tenantId],
                $secondStore->id => ['tenant_id' => $tenantId],
            ]);

            return $user;
        });
        $expectedStores = [
            [
                'store_uuid' => $firstStore->store_uuid,
                'name' => $firstStore->name,
                'tenant_uuid' => $tenant->uuid,
                'tenant_name' => $tenant->name,
                'is_child_workspace' => false,
            ],
            [
                'store_uuid' => $secondStore->store_uuid,
                'name' => $secondStore->name,
                'tenant_uuid' => $tenant->uuid,
                'tenant_name' => $tenant->name,
                'is_child_workspace' => false,
            ],
        ];

        $login = $this->postJson('/api/v1/mobile/auth/login', [
            'email' => $user->email,
            'password' => 'DemoPass123!',
            'device_name' => 'multi-store-mobile',
        ])->assertOk()
            ->assertJsonPath('stores', $expectedStores);
        $token = $login->json('token');

        $this->withMobileToken($token)->getJson('/api/v1/mobile/auth/me')
            ->assertOk()
            ->assertJsonPath('stores', $expectedStores);
    }

    public function test_mobile_owner_can_select_a_child_workspace_store_from_login_and_bootstrap(): void
    {
        app(TenantContext::class)->set(null);
        $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
        $root = Tenant::query()->findOrFail($owner->homeTenantId());
        $workspace = app(TenantWorkspaceService::class)->create($owner, 'Mobile Child Workspace', 'retail');
        $childStore = Store::query()->where('tenant_id', $workspace->id)->firstOrFail();
        $rootStore = Store::query()->where('tenant_id', $root->id)->firstOrFail();

        $login = $this->postJson('/api/v1/mobile/auth/login', [
            'email' => $owner->email,
            'password' => 'DemoPass123!',
            'device_name' => 'mobile-child-workspace',
        ])->assertOk()
            ->assertJsonPath('stores.0.store_uuid', $rootStore->store_uuid)
            ->assertJsonPath('stores.0.is_child_workspace', false)
            ->assertJsonPath('stores.1.store_uuid', $childStore->store_uuid)
            ->assertJsonPath('stores.1.tenant_uuid', $workspace->uuid)
            ->assertJsonPath('stores.1.tenant_name', $workspace->name)
            ->assertJsonPath('stores.1.is_child_workspace', true);

        $this->withMobileToken($login->json('token'))
            ->getJson('/api/v1/mobile/bootstrap?store_uuid='.$childStore->store_uuid)
            ->assertOk()
            ->assertJsonPath('tenant.uuid', $workspace->uuid)
            ->assertJsonPath('store_settings.store_uuid', $childStore->store_uuid);
    }

    public function test_mobile_bootstrap_is_tenant_scoped_and_contains_safe_offline_and_loyalty_data(): void
    {
        app(TenantContext::class)->set(null);
        $token = $this->mobileToken('standard.admin@posdemo.test');
        $response = $this->withMobileToken($token)->getJson('/api/v1/mobile/bootstrap')
            ->assertOk()
            ->assertJsonPath('tenant.slug', 'standard-demo')
            ->assertJsonPath('tenant.store_archetype', 'restaurant')
            ->assertJsonPath('permissions.can_manage_catalog', true)
            ->assertJsonPath('permissions.can_adjust_stock', true)
            ->assertJsonPath('permissions.can_manage_staff', true)
            ->assertJsonPath('entitlements.plan.slug', 'standard')
            ->assertJsonPath('entitlements.plan.code', 'cloud_standard')
            ->assertJsonPath('entitlements.features.cloud_hq_reports', true)
            ->assertJsonPath('subscription.status', 'trialing')
            ->assertJsonPath('store_settings.allow_negative_stock', true)
            ->assertJsonPath('store_settings.require_pin_for_line_void', false)
            ->assertJsonPath('store_settings.vat_registered', false)
            ->assertJsonPath('receipt_settings.receipt_paper_width', '58mm')
            ->assertJsonPath('loyalty_program.is_enabled', true)
            ->assertJsonStructure([
                'categories' => [['id', 'name', 'slug']],
                'products' => [[
                    'id', 'name', 'wholesale_price', 'unit_name', 'allows_decimal_quantity',
                    'stock_qty', 'notes', 'active_batches',
                ]],
                'staff' => [['id', 'name', 'role', 'offline_verifier' => ['salt', 'hash']]],
                'loyalty_customers' => [['id', 'name', 'phone', 'stamps_balance', 'lifetime_stamps']],
                'business_day',
                'current_shift',
                'latest_z_reading',
            ]);
        $this->assertEqualsCanonicalizing([
            'tenant', 'entitlements', 'permissions', 'subscription', 'store_settings', 'stores', 'receipt_settings',
            'categories', 'products', 'staff', 'loyalty_program', 'loyalty_customers',
            'business_day', 'current_shift', 'latest_z_reading', 'synced_at',
        ], array_keys($response->json()));

        $staffNames = collect($response->json('staff'))->pluck('name');
        $this->assertNotContains('Demo Tyangge Owner', $staffNames);
        $this->assertNotEmpty($response->json('staff.0.offline_verifier.hash'));
        $this->assertStringNotContainsString('pos_pin_hash', $response->getContent());
        $this->assertStringNotContainsString('123456', $response->getContent());

        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        $this->assertNotSame(
            $admin->pos_pin_hash,
            $response->json('staff.0.offline_verifier.hash'),
        );

        $premiumToken = $this->mobileToken('premium.admin@posdemo.test');
        $this->withMobileToken($premiumToken)->getJson('/api/v1/mobile/bootstrap')
            ->assertOk()
            ->assertJsonPath('entitlements.plan.slug', 'premium')
            ->assertJsonPath('entitlements.plan.code', 'cloud_premium')
            ->assertJsonPath('entitlements.features.multi_branch', true)
            ->assertJsonPath('entitlements.limits.max_stores', 3)
            ->assertJsonPath('subscription.status', 'trialing');

        $this->withMobileToken($token)->postJson('/api/v1/mobile/loyalty/customers', [
            'name' => 'Mobile Member',
            'phone' => '09189999999',
            'privacy_consent' => false,
        ])->assertUnprocessable();

        $this->withMobileToken($token)->postJson('/api/v1/mobile/loyalty/customers', [
            'name' => 'Mobile Member',
            'phone' => '09189999999',
            'privacy_consent' => true,
        ])->assertCreated()
            ->assertJsonPath('customer.name', 'Mobile Member');

        $this->withMobileToken($token)->getJson('/api/v1/mobile/loyalty/customers?search=Mobile')
            ->assertOk()
            ->assertJsonPath('customers.0.phone', '09189999999');

        $freeSaleId = app(TenantContext::class)->run(
            (int) Tenant::query()->where('slug', 'free-demo')->value('id'),
            fn (): int => Sale::query()->value('id'),
        );
        $this->withMobileToken($token)->getJson("/api/v1/mobile/sales/{$freeSaleId}/receipt")->assertNotFound();
    }

    public function test_mobile_bootstrap_includes_category_color(): void
    {
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        app(TenantContext::class)->set((int) $admin->tenant_id);
        $category = Category::create([
            'name' => 'Mobile Category Color',
            'slug' => 'mobile-category-color',
            'color' => '#16a34a',
            'is_active' => true,
        ]);
        $token = $this->mobileToken($admin->email);

        $this->withMobileToken($token)->getJson('/api/v1/mobile/bootstrap')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $category->id,
                'color' => '#16a34a',
            ]);
    }

    public function test_mobile_pin_verification_rejects_invalid_and_inactive_staff_pins(): void
    {
        $tenantId = (int) Tenant::query()->where('slug', 'standard-demo')->value('id');
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        $inactiveManager = app(TenantContext::class)->run($tenantId, fn (): User => User::create([
            'name' => 'Inactive Manager',
            'email' => 'inactive-manager@example.test',
            'password' => 'password',
            'role' => 'manager',
            'is_active' => false,
            ...app(PosPinService::class)->pinAttributesFor('4321'),
        ]));
        $token = $this->mobileToken($admin->email);

        $this->withMobileToken($token)->postJson('/api/v1/mobile/pin/verify', [
            'pin' => '999999',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('pin');

        $this->withMobileToken($token)->postJson('/api/v1/mobile/pin/verify', [
            'pin' => '4321',
            'user_id' => $inactiveManager->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('pin');
    }

    public function test_mobile_sales_sync_is_blocked_by_the_free_plan_api_quota(): void
    {
        $token = $this->mobileToken('free.admin@posdemo.test');

        $this->withMobileToken($token)->postJson('/api/v1/mobile/sales/sync', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sales.0');

        $this->assertDatabaseHas('plans', [
            'slug' => 'free',
            'max_api_calls_per_day' => 250,
        ]);

        $freeTenantId = (int) Tenant::query()->where('slug', 'free-demo')->value('id');
        TenantApiUsageDaily::updateOrCreate(
            ['tenant_id' => $freeTenantId, 'usage_date' => today()->toDateString()],
            ['request_count' => 250],
        );
        $this->withMobileToken($token)->postJson('/api/v1/mobile/sales/sync', [])
            ->assertStatus(402)
            ->assertJsonPath('error.limit_key', 'api_calls_per_day')
            ->assertJsonPath('error.limit_value', 250);

        $premiumTenantId = (int) Tenant::query()->where('slug', 'premium-demo')->value('id');
        [$premiumCashier, $premiumShift, $premiumProduct] = app(TenantContext::class)->run(
            $premiumTenantId,
            function (): array {
                $cashier = User::query()->where('email', 'premium.cashier@posdemo.test')->firstOrFail();
                $shift = Shift::query()->where('cashier_id', $cashier->id)->where('status', 'open')->firstOrFail();
                $shift->update(['uuid' => (string) Str::uuid()]);
                $product = Product::query()->where('is_active', true)->firstOrFail();

                return [$cashier, $shift, $product];
            },
        );
        $premiumToken = $this->mobileToken($premiumCashier->email);
        $premiumAmount = (float) $premiumProduct->selling_price;
        $premiumClientSaleId = 'premium-quota-'.Str::uuid();
        $premiumSync = $this->withMobileToken($premiumToken)->postJson('/api/v1/mobile/sales/sync', [
            'sale' => [
                'client_sale_id' => $premiumClientSaleId,
                'shift_uuid' => $premiumShift->uuid,
                'order_number' => 'PREMIUM-QUOTA-'.$premiumClientSaleId,
                'subtotal' => $premiumAmount,
                'discount_amount' => 0,
                'grand_total' => $premiumAmount,
                'sold_at' => now()->toIso8601String(),
                'offline_queued' => true,
                'sale_items' => [[
                    'uuid' => (string) Str::uuid(),
                    'product_id' => $premiumProduct->id,
                    'product_name' => $premiumProduct->name,
                    'quantity' => 1,
                    'unit_cost' => $premiumProduct->cost_price,
                    'unit_price' => $premiumAmount,
                    'line_total' => $premiumAmount,
                ]],
                'payments' => [[
                    'uuid' => (string) Str::uuid(),
                    'method' => 'cash',
                    'amount' => $premiumAmount,
                    'amount_tendered' => $premiumAmount,
                    'change_amount' => 0,
                    'paid_at' => now()->toIso8601String(),
                ]],
            ],
        ])->assertOk();
        $this->assertSame([], $premiumSync->json('errors'), json_encode($premiumSync->json()));
        $this->assertSame($premiumClientSaleId, $premiumSync->json('sales.0.client_sale_id'));
    }

    public function test_mobile_tenant_cannot_read_or_mutate_another_tenants_pos_records(): void
    {
        $standardTenantId = (int) Tenant::query()->where('slug', 'standard-demo')->value('id');
        $freeTenantId = (int) Tenant::query()->where('slug', 'free-demo')->value('id');
        $standardAdmin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        $foreignData = app(TenantContext::class)->run($freeTenantId, function (): array {
            $businessDay = BusinessDay::query()->where('status', 'open')->firstOrFail();
            $shift = Shift::query()->where('business_day_id', $businessDay->id)->where('status', 'open')->firstOrFail();
            $product = Product::query()->where('is_active', true)->firstOrFail();
            $customer = Customer::query()->first() ?? Customer::create([
                'name' => 'Tenant Boundary Customer',
                'phone' => '09998887777',
                'privacy_consent_at' => now(),
            ]);
            $sale = Sale::query()->where('status', 'completed')->firstOrFail();
            $sale->update(['uuid' => (string) Str::uuid()]);

            return [
                'business_day_id' => $businessDay->id,
                'shift_uuid' => $shift->uuid,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'product_price' => (float) $product->selling_price,
                'product_stock' => (float) $product->stock_qty,
                'customer_id' => $customer->id,
                'customer_phone' => $customer->phone,
                'customer_stamps' => (int) $customer->stamps_balance,
                'sale_uuid' => $sale->uuid,
            ];
        });
        $standardBusinessDayId = app(TenantContext::class)->run(
            $standardTenantId,
            fn (): int => (int) BusinessDay::query()->where('status', 'open')->value('id'),
        );
        $token = $this->mobileToken($standardAdmin->email);

        $bootstrap = $this->withMobileToken($token)->getJson('/api/v1/mobile/bootstrap')
            ->assertOk()
            ->assertJsonPath('tenant.id', $standardTenantId);
        $this->assertNotContains(
            $foreignData['product_id'],
            collect($bootstrap->json('products'))->pluck('id')->all(),
        );
        $this->withMobileToken($token)->getJson('/api/v1/mobile/business-day/current')
            ->assertOk()
            ->assertJsonPath('business_day.id', $standardBusinessDayId);
        app(TenantContext::class)->run($standardTenantId, function (): void {
            Shift::query()->where('status', 'open')->update([
                'status' => 'closed',
                'closed_at' => now(),
                'actual_cash' => 0,
            ]);
        });
        $this->withMobileToken($token)->postJson('/api/v1/mobile/business-day/end', [
            'pin' => '123456',
            'business_day_id' => $foreignData['business_day_id'],
        ])->assertOk()
            ->assertJsonPath('business_day.id', $standardBusinessDayId)
            ->assertJsonPath('business_day.status', 'closed');
        app(TenantContext::class)->run($freeTenantId, function () use ($foreignData): void {
            $this->assertSame(
                'open',
                BusinessDay::query()->findOrFail($foreignData['business_day_id'])->status,
            );
        });
        $this->withMobileToken($token)->getJson(
            '/api/v1/mobile/shifts/current/x-reading?shift_uuid='.$foreignData['shift_uuid'],
        )->assertNotFound();
        $this->withMobileToken($token)->getJson(
            '/api/v1/mobile/loyalty/customers?search='.urlencode($foreignData['customer_phone']),
        )->assertOk()->assertJsonCount(0, 'customers');
        $this->withMobileToken($token)->getJson(
            '/api/v1/mobile/sales/'.$foreignData['sale_uuid'].'/receipt',
        )->assertNotFound();
        $this->withMobileToken($token)->postJson('/api/v1/mobile/shifts/end', [
            'shift_uuid' => $foreignData['shift_uuid'],
            'pin' => '123456',
            'actual_cash' => 0,
        ])->assertNotFound();

        $crossTenantOrderNumber = 'CROSS-TENANT-'.$foreignData['sale_uuid'];
        $this->withMobileToken($token)->postJson('/api/v1/mobile/sales/sync', [
            'sale' => [
                'uuid' => $foreignData['sale_uuid'],
                'shift_uuid' => $foreignData['shift_uuid'],
                'order_number' => $crossTenantOrderNumber,
                'subtotal' => $foreignData['product_price'],
                'discount_amount' => 0,
                'grand_total' => $foreignData['product_price'],
                'sold_at' => now()->toIso8601String(),
                'status' => 'voided',
                'void_reason' => 'Cross-tenant void attempt',
                'manager_pin' => '123456',
                'customer_id' => $foreignData['customer_id'],
                'sale_items' => [[
                    'uuid' => (string) Str::uuid(),
                    'product_id' => $foreignData['product_id'],
                    'product_name' => $foreignData['product_name'],
                    'quantity' => 1,
                    'unit_cost' => 0,
                    'unit_price' => $foreignData['product_price'],
                    'line_total' => $foreignData['product_price'],
                ]],
                'payments' => [[
                    'uuid' => (string) Str::uuid(),
                    'method' => 'cash',
                    'amount' => $foreignData['product_price'],
                    'paid_at' => now()->toIso8601String(),
                ]],
            ],
        ])->assertStatus(207)
            ->assertJsonCount(0, 'sales')
            ->assertJsonCount(1, 'errors');

        $this->assertDatabaseMissing('sales', ['order_number' => $crossTenantOrderNumber]);
        app(TenantContext::class)->run($freeTenantId, function () use ($foreignData): void {
            $this->assertSame(
                $foreignData['product_stock'],
                (float) Product::query()->findOrFail($foreignData['product_id'])->stock_qty,
            );
            $this->assertSame(
                $foreignData['customer_stamps'],
                (int) Customer::query()->findOrFail($foreignData['customer_id'])->stamps_balance,
            );
            $this->assertSame(
                'completed',
                Sale::query()->where('uuid', $foreignData['sale_uuid'])->firstOrFail()->status,
            );
        });
    }

    public function test_mobile_pin_gated_business_day_and_shift_workflows_reuse_pos_rules(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        $tenantId = (int) $tenant->id;
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        $cashier = User::withoutGlobalScopes()->where('email', 'standard.cashier@posdemo.test')->firstOrFail();
        $shift = app(TenantContext::class)->run(
            $tenantId,
            fn (): Shift => Shift::query()->where('cashier_id', $cashier->id)->where('status', 'open')->firstOrFail(),
        );
        app(TenantContext::class)->set(null);
        $adminToken = $this->mobileToken($admin->email);
        $cashierToken = $this->mobileToken($cashier->email);

        $this->withMobileToken($cashierToken)->postJson('/api/v1/mobile/shifts/end', [
            'shift_uuid' => $shift->uuid,
            'pin' => '111111',
            'actual_cash' => 1000,
        ])->assertOk();

        app(TenantContext::class)->run($tenantId, function (): void {
            BusinessDay::query()->where('status', 'open')->firstOrFail()
                ->update(['business_date' => today()->subDay()->toDateString()]);
        });

        $this->withMobileToken($adminToken)->postJson('/api/v1/mobile/business-day/end', ['pin' => '123456'])
            ->assertOk()
            ->assertJsonPath('business_day.status', 'closed');

        $this->withMobileToken($adminToken)->postJson('/api/v1/mobile/business-day/start', ['pin' => '111111'])
            ->assertUnprocessable();
        $this->withMobileToken($adminToken)->postJson('/api/v1/mobile/business-day/start', ['pin' => '123456'])
            ->assertCreated()
            ->assertJsonPath('business_day.status', 'open');

        $newShiftUuid = (string) Str::uuid();
        $this->withMobileToken($cashierToken)->postJson('/api/v1/mobile/shifts/start', [
            'uuid' => $newShiftUuid,
            'pin' => '111111',
            'opening_cash' => 250,
            'device_name' => 'mobile-test',
        ])->assertCreated();

        $this->withMobileToken($cashierToken)->getJson('/api/v1/mobile/shifts/current/x-reading')
            ->assertOk()
            ->assertJsonPath('reading', 'X-Reading')
            ->assertJsonPath('shift.uuid', $newShiftUuid);

        $this->withMobileToken($adminToken)->postJson('/api/v1/mobile/business-day/end', ['pin' => '123456'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('shifts');

        $this->withMobileToken($cashierToken)->postJson('/api/v1/mobile/shifts/end', [
            'shift_uuid' => $newShiftUuid,
            'pin' => '111111',
            'actual_cash' => 250,
        ])->assertOk();

        $this->withMobileToken($adminToken)->postJson('/api/v1/mobile/business-day/end', ['pin' => '123456'])
            ->assertOk()
            ->assertJsonPath('business_day.status', 'closed')
            ->assertJsonPath('business_day.z_reading_number', 2);
    }

    public function test_mobile_manager_can_reopen_a_closed_business_day(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        $tenantId = (int) $tenant->id;
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        $zReadingNumber = app(TenantContext::class)->run($tenantId, function () use ($admin): int {
            $businessDay = BusinessDay::query()->where('status', 'open')->firstOrFail();
            Shift::query()->where('business_day_id', $businessDay->id)->update([
                'status' => 'closed',
                'closed_at' => now(),
                'actual_cash' => 1000,
            ]);
            $businessDay->update([
                'business_date' => now(config('app.timezone'))->toDateString(),
                'status' => 'closed',
                'closed_by' => $admin->id,
                'closed_at' => now(),
                'z_reading_number' => (int) BusinessDay::query()->whereNotNull('z_reading_number')->max('z_reading_number') + 1,
            ]);

            return (int) $businessDay->z_reading_number;
        });
        app(TenantContext::class)->set(null);
        $token = $this->mobileToken($admin->email);

        $this->withMobileToken($token)->postJson('/api/v1/mobile/business-day/reopen', [
            'pin' => '123456',
            'reason' => 'Correcting a finalized reading',
        ])->assertOk()
            ->assertJsonPath('business_day.status', 'open')
            ->assertJsonPath('latest_z_reading.z_reading_number', $zReadingNumber)
            ->assertJsonPath('latest_z_reading.reopen_reason', 'Correcting a finalized reading');

        $this->withMobileToken($token)->postJson('/api/v1/mobile/business-day/end', [
            'pin' => '123456',
        ])->assertOk()
            ->assertJsonPath('business_day.z_reading_number', $zReadingNumber + 1);
    }

    public function test_mobile_sales_sync_accepts_single_and_batch_payloads_and_deduplicates_client_ids(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        $tenantId = (int) $tenant->id;
        [$cashier, $shift, $product, $customer] = app(TenantContext::class)->run($tenantId, function (): array {
            $cashier = User::query()->where('email', 'standard.cashier@posdemo.test')->firstOrFail();
            $shift = Shift::query()->where('cashier_id', $cashier->id)->where('status', 'open')->firstOrFail();
            $product = Product::query()->where('is_active', true)->firstOrFail();
            $product->update(['track_inventory' => true, 'stock_qty' => 20]);
            StoreSetting::query()->firstOrFail()->update(['allow_negative_stock' => false]);
            $customer = Customer::query()->firstOrFail();

            return [$cashier, $shift, $product, $customer];
        });
        app(TenantContext::class)->set(null);
        $token = $this->mobileToken($cashier->email);
        $this->withMobileToken($token)->postJson('/api/v1/mobile/shifts/end', [
            'shift_uuid' => $shift->uuid,
            'pin' => '111111',
            'actual_cash' => 1000,
        ])->assertOk();

        $shiftUuid = (string) Str::uuid();
        $this->withMobileToken($token)->postJson('/api/v1/mobile/shifts/start', [
            'uuid' => $shiftUuid,
            'pin' => '111111',
            'opening_cash' => 1000,
        ])->assertCreated();
        $shift->uuid = $shiftUuid;

        $makeSale = function (string $clientId) use ($shift, $product, $customer): array {
            $amount = (float) $product->selling_price;

            return [
                'client_sale_id' => $clientId,
                'shift_uuid' => $shift->uuid,
                'order_number' => 'MOBILE-'.$clientId,
                'subtotal' => $amount,
                'discount_amount' => 0,
                'grand_total' => $amount,
                'sold_at' => now()->toIso8601String(),
                'offline_queued' => true,
                'customer_id' => $customer->id,
                'sale_items' => [[
                    'uuid' => (string) Str::uuid(),
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => 1,
                    'unit_cost' => $product->cost_price,
                    'unit_price' => $amount,
                    'line_total' => $amount,
                ]],
                'payments' => [[
                    'uuid' => (string) Str::uuid(),
                    'method' => 'cash',
                    'amount' => $amount,
                    'amount_tendered' => $amount,
                    'change_amount' => 0,
                    'paid_at' => now()->toIso8601String(),
                ]],
            ];
        };

        $singleSale = $makeSale('mobile-sale-one');
        $first = $this->withMobileToken($token)->postJson('/api/v1/mobile/sales/sync', ['sale' => $singleSale])
            ->assertOk();
        $this->assertEqualsCanonicalizing(
            ['sales', 'errors', 'synced_uuids', 'summary', 'results'],
            array_keys($first->json()),
        );
        $this->assertSame([], $first->json('errors'), json_encode($first->json()));
        $first
            ->assertJsonPath('sales.0.client_sale_id', 'mobile-sale-one')
            ->assertJsonPath('sales.0.receipt_no', 'MOBILE-mobile-sale-one')
            ->assertJsonPath('sales.0.sale.daily_order_no', 2)
            ->assertJsonPath('sales.0.payment_breakdown.0.method', 'cash');

        $saleUuid = $first->json('sales.0.sale.uuid');
        $firstBalance = $first->json('sales.0.loyalty.stamps_balance');
        $readSaleEffects = fn (): array => app(TenantContext::class)->run($tenantId, function () use ($saleUuid, $product, $customer): array {
            $sale = Sale::query()->where('uuid', $saleUuid)->firstOrFail();

            return [
                'sales' => Sale::query()->where('uuid', $saleUuid)->count(),
                'items' => SaleItem::query()->where('sale_id', $sale->id)->count(),
                'payments' => Payment::query()->where('sale_id', $sale->id)->count(),
                'inventory_logs' => InventoryLog::query()
                    ->where('reference_uuid', $saleUuid)
                    ->where('type', 'sale')
                    ->count(),
                'stock_qty' => (float) Product::query()->findOrFail($product->id)->stock_qty,
                'loyalty_earnings' => LoyaltyTransaction::query()
                    ->where('sale_id', $sale->id)
                    ->where('type', 'earn')
                    ->count(),
                'stamps_balance' => (int) Customer::query()->findOrFail($customer->id)->stamps_balance,
            ];
        });
        $firstEffects = $readSaleEffects();
        $this->assertSame([
            'sales' => 1,
            'items' => 1,
            'payments' => 1,
            'inventory_logs' => 1,
            'stock_qty' => 19.0,
            'loyalty_earnings' => 1,
            'stamps_balance' => $firstBalance,
        ], $firstEffects);

        $this->withMobileToken($token)->postJson('/api/v1/mobile/sales/sync', ['sale' => $singleSale])
            ->assertOk()
            ->assertJsonPath('sales.0.sale.uuid', $saleUuid)
            ->assertJsonPath('sales.0.loyalty.stamps_balance', $firstBalance);
        $this->assertSame($firstEffects, $readSaleEffects());

        $validBatchSale = $makeSale('mobile-sale-two');
        $invalidBatchSale = $makeSale('mobile-sale-invalid');
        $invalidBatchSale['sale_items'][0]['product_id'] = 999999999;
        $batch = $this->withMobileToken($token)->postJson('/api/v1/mobile/sales/sync', [
            'sales' => [$validBatchSale, $invalidBatchSale],
        ])->assertStatus(207)
            ->assertJsonCount(1, 'sales')
            ->assertJsonCount(1, 'errors')
            ->assertJsonPath('sales.0.client_sale_id', 'mobile-sale-two');

        $this->assertSame('mobile-sale-invalid', $batch->json('errors.0.client_sale_id'));
        $this->assertDatabaseMissing('sales', ['order_number' => 'MOBILE-mobile-sale-invalid']);
        $validBatchSaleUuid = $batch->json('sales.0.sale.uuid');
        $batchEffects = app(TenantContext::class)->run($tenantId, function () use ($product, $validBatchSaleUuid): array {
            $sale = Sale::query()->where('uuid', $validBatchSaleUuid)->firstOrFail();

            return [
                'items' => SaleItem::query()->where('sale_id', $sale->id)->count(),
                'payments' => Payment::query()->where('sale_id', $sale->id)->count(),
                'inventory_logs' => InventoryLog::query()
                    ->where('reference_uuid', $validBatchSaleUuid)
                    ->where('type', 'sale')
                    ->count(),
                'stock_qty' => (float) Product::query()->findOrFail($product->id)->stock_qty,
            ];
        });
        $this->assertSame([
            'items' => 1,
            'payments' => 1,
            'inventory_logs' => 1,
            'stock_qty' => 18.0,
        ], $batchEffects);

        $receiptPath = '/api/v1/mobile/sales/'.$batch->json('sales.0.sale.uuid').'/receipt';
        $this->withMobileToken($token)->getJson($receiptPath)
            ->assertOk()
            ->assertJsonPath('daily_order_no', 3)
            ->assertJsonPath('sale.payments.0.method', 'cash')
            ->assertJsonPath('receipt_settings.receipt_paper_width', '58mm');
    }

    public function test_owner_can_update_workspace_settings_with_an_authorized_store_and_current_version(): void
    {
        app(TenantContext::class)->set(null);
        $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
        $store = Store::query()->where('tenant_id', $owner->tenant_id)->firstOrFail();
        $settings = app(TenantContext::class)->run((int) $owner->tenant_id, function (): StoreSetting {
            $settings = StoreSetting::query()->firstOrFail();
            $settings->forceFill(['updated_at' => now()->subMinute()])->saveQuietly();

            return $settings->fresh();
        });

        Sanctum::actingAs($owner);

        $response = $this->patchJson('/api/v1/mobile/store-settings', [
            'store_uuid' => $store->store_uuid,
            'updated_at' => $settings->updated_at?->toIso8601String(),
            'store_name' => 'Updated Cloud Store',
            'store_mode' => 'cafe',
            'store_address' => 'Updated address',
            'receipt_paper_width' => '80mm',
            'payment_config' => [
                'cash' => ['enabled' => true],
                'gcash' => ['enabled' => false],
            ],
        ])->assertOk()
            ->assertJsonPath('store_settings.store_name', 'Updated Cloud Store')
            ->assertJsonPath('store_settings.store_mode', 'cafe')
            ->assertJsonPath('store_settings.payment_config.gcash.enabled', false);

        $freshSettings = app(TenantContext::class)->run(
            (int) $owner->tenant_id,
            fn () => StoreSetting::query()->firstOrFail(),
        );
        $this->assertSame('Updated Cloud Store', $freshSettings->store_name);
        $this->assertSame('80mm', $freshSettings->receipt_paper_width);
        $this->assertNotSame($settings->updated_at?->toIso8601String(), $response->json('store_settings.updated_at'));
        $this->assertSame('cafe', Tenant::query()->findOrFail($owner->tenant_id)->store_mode);
    }

    public function test_single_workspace_setting_update_preserves_receipt_and_vat_values_in_bootstrap(): void
    {
        app(TenantContext::class)->set(null);
        $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
        $tenantId = (int) $owner->tenant_id;
        $store = Store::query()->where('tenant_id', $tenantId)->firstOrFail();
        $settings = app(TenantContext::class)->run($tenantId, function (): StoreSetting {
            $settings = StoreSetting::query()->firstOrFail();
            $settings->forceFill([
                'receipt_tin' => 'TIN-123456',
                'receipt_header_note' => 'Thank you for shopping locally',
                'vat_registered' => true,
                'vat_rate' => 10.5,
                'updated_at' => now()->subMinute(),
            ])->saveQuietly();

            return $settings->fresh();
        });
        $token = $this->mobileToken($owner->email);

        $this->withMobileToken($token)->patchJson('/api/v1/mobile/store-settings', [
            'store_uuid' => $store->store_uuid,
            'updated_at' => $settings->updated_at?->toIso8601String(),
            'allow_negative_stock' => false,
        ])->assertOk();

        $this->withMobileToken($token)->getJson(
            '/api/v1/mobile/bootstrap?store_uuid='.$store->store_uuid,
        )->assertOk()
            ->assertJsonPath('receipt_settings.receipt_tin', 'TIN-123456')
            ->assertJsonPath('receipt_settings.receipt_header_note', 'Thank you for shopping locally')
            ->assertJsonPath('store_settings.vat_registered', true)
            ->assertJsonPath('store_settings.vat_rate', '10.50')
            ->assertJsonPath('store_settings.tax_regime', 'VAT_REGISTERED');
    }

    public function test_expired_subscription_blocks_mobile_mutations_but_accepts_pending_sales_sync(): void
    {
        app(TenantContext::class)->set(null);
        $cashier = User::withoutGlobalScopes()
            ->where('email', 'premium.cashier@posdemo.test')
            ->firstOrFail();
        $tenantId = (int) $cashier->tenant_id;
        [$store, $shift, $product] = app(TenantContext::class)->run($tenantId, function () use ($cashier): array {
            $store = Store::query()->firstOrFail();
            $shift = Shift::query()
                ->where('cashier_id', $cashier->id)
                ->where('status', 'open')
                ->firstOrFail();
            $shift->update(['uuid' => (string) Str::uuid()]);

            return [$store, $shift, Product::query()->where('is_active', true)->firstOrFail()];
        });
        app(TenantContext::class)->run($tenantId, function () use ($tenantId): void {
            TenantSubscription::query()->where('tenant_id', $tenantId)
                ->update([
                    'status' => 'past_due',
                    'grace_period_ends_at' => now()->subDay(),
                ]);
        });
        $token = $this->mobileToken('premium.admin@posdemo.test');

        $settings = app(TenantContext::class)->run($tenantId, fn () => StoreSetting::query()->firstOrFail());
        $this->withMobileToken($token)->patchJson('/api/v1/mobile/store-settings', [
            'store_uuid' => $store->store_uuid,
            'updated_at' => $settings->updated_at?->toIso8601String(),
            'allow_negative_stock' => false,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('subscription');

        $amount = (float) $product->selling_price;
        $saleId = 'offline-past-due-'.Str::uuid();
        $this->withMobileToken($token)->postJson('/api/v1/mobile/sales/sync', [
            'sale' => [
                'client_sale_id' => $saleId,
                'shift_uuid' => $shift->uuid,
                'order_number' => 'OFFLINE-'.$saleId,
                'subtotal' => $amount,
                'discount_amount' => 0,
                'grand_total' => $amount,
                'sold_at' => now()->toIso8601String(),
                'offline_queued' => true,
                'sale_items' => [[
                    'uuid' => (string) Str::uuid(),
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => 1,
                    'unit_cost' => $product->cost_price,
                    'unit_price' => $amount,
                    'line_total' => $amount,
                ]],
                'payments' => [[
                    'uuid' => (string) Str::uuid(),
                    'method' => 'cash',
                    'amount' => $amount,
                    'amount_tendered' => $amount,
                    'change_amount' => 0,
                    'paid_at' => now()->toIso8601String(),
                ]],
            ],
        ])->assertOk()
            ->assertJsonPath('sales.0.client_sale_id', $saleId);
    }

    public function test_manager_can_update_only_the_allowed_pos_controls(): void
    {
        app(TenantContext::class)->set(null);
        $tenantId = (int) Tenant::query()->where('slug', 'standard-demo')->value('id');
        $store = Store::query()->where('tenant_id', $tenantId)->firstOrFail();
        $manager = app(TenantContext::class)->run($tenantId, function () use ($store, $tenantId): User {
            $user = User::create([
                'name' => 'Settings Manager',
                'email' => 'settings-manager@example.test',
                'password' => 'StrongPassword123!',
                'role' => 'manager',
                'is_active' => true,
            ]);
            $user->stores()->attach($store->id, ['tenant_id' => $tenantId]);

            return $user;
        });
        $settings = app(TenantContext::class)->run($tenantId, fn () => StoreSetting::query()->firstOrFail());

        Sanctum::actingAs($manager);

        $this->patchJson('/api/v1/mobile/store-settings', [
            'store_uuid' => $store->store_uuid,
            'updated_at' => $settings->updated_at?->toIso8601String(),
            'allow_negative_stock' => false,
            'require_pin_for_line_void' => true,
        ])->assertOk();

        $freshSettings = app(TenantContext::class)->run($tenantId, fn () => StoreSetting::query()->firstOrFail());
        $this->assertFalse($freshSettings->allow_negative_stock);
        $this->assertTrue($freshSettings->require_pin_for_line_void);
        $this->assertSame('Demo Kape & Eatery', $freshSettings->store_name);
    }

    public function test_manager_cannot_submit_owner_workspace_settings(): void
    {
        app(TenantContext::class)->set(null);
        $tenantId = (int) Tenant::query()->where('slug', 'standard-demo')->value('id');
        $store = Store::query()->where('tenant_id', $tenantId)->firstOrFail();
        $manager = app(TenantContext::class)->run($tenantId, function () use ($store, $tenantId): User {
            $user = User::create([
                'name' => 'Restricted Settings Manager',
                'email' => 'restricted-settings-manager@example.test',
                'password' => 'StrongPassword123!',
                'role' => 'manager',
                'is_active' => true,
            ]);
            $user->stores()->attach($store->id, ['tenant_id' => $tenantId]);

            return $user;
        });
        $settings = app(TenantContext::class)->run($tenantId, fn () => StoreSetting::query()->firstOrFail());

        Sanctum::actingAs($manager);

        $this->patchJson('/api/v1/mobile/store-settings', [
            'store_uuid' => $store->store_uuid,
            'updated_at' => $settings->updated_at?->toIso8601String(),
            'store_name' => 'Must Not Change',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('store_name');

        $this->assertSame('Demo Kape & Eatery', app(TenantContext::class)
            ->run($tenantId, fn () => StoreSetting::query()->firstOrFail())
            ->store_name);
    }

    public function test_staff_cannot_update_workspace_settings(): void
    {
        app(TenantContext::class)->set(null);
        $staff = User::withoutGlobalScopes()->where('email', 'standard.cashier@posdemo.test')->firstOrFail();

        Sanctum::actingAs($staff);

        $this->patchJson('/api/v1/mobile/store-settings', [])->assertForbidden();
    }

    public function test_workspace_settings_reject_an_unauthorized_store_uuid(): void
    {
        app(TenantContext::class)->set(null);
        $owner = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        $settings = app(TenantContext::class)->run(
            (int) $owner->tenant_id,
            fn () => StoreSetting::query()->firstOrFail(),
        );
        $foreignStore = Store::query()
            ->where('tenant_id', '!=', $owner->tenant_id)
            ->firstOrFail();

        Sanctum::actingAs($owner);

        $this->patchJson('/api/v1/mobile/store-settings', [
            'store_uuid' => $foreignStore->store_uuid,
            'updated_at' => $settings->updated_at?->toIso8601String(),
            'store_name' => 'Must Not Change',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('store_uuid');
    }

    public function test_workspace_settings_return_409_for_a_stale_updated_at_precondition(): void
    {
        app(TenantContext::class)->set(null);
        $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
        $store = Store::query()->where('tenant_id', $owner->tenant_id)->firstOrFail();
        $settings = app(TenantContext::class)->run((int) $owner->tenant_id, function (): StoreSetting {
            $settings = StoreSetting::query()->firstOrFail();
            $settings->forceFill(['updated_at' => now()->subMinute()])->saveQuietly();

            return $settings->fresh();
        });
        $staleUpdatedAt = $settings->updated_at?->toIso8601String();

        Sanctum::actingAs($owner);

        Carbon::setTestNow($settings->updated_at);
        try {
            $this->patchJson('/api/v1/mobile/store-settings', [
                'store_uuid' => $store->store_uuid,
                'updated_at' => $staleUpdatedAt,
                'store_name' => 'First update',
            ])->assertOk();
        } finally {
            Carbon::setTestNow();
        }

        $this->patchJson('/api/v1/mobile/store-settings', [
            'store_uuid' => $store->store_uuid,
            'updated_at' => $staleUpdatedAt,
            'store_name' => 'Stale update',
        ])->assertStatus(409)
            ->assertJsonPath('message', 'Workspace settings have changed. Refresh the settings and review the latest values before saving again.');

        $this->assertSame('First update', app(TenantContext::class)
            ->run((int) $owner->tenant_id, fn () => StoreSetting::query()->firstOrFail())
            ->store_name);
    }

    public function test_legacy_sync_pull_does_not_expose_staff_pin_hashes(): void
    {
        app(TenantContext::class)->set(null);
        $token = $this->mobileToken('standard.admin@posdemo.test');

        $this->withToken($token)->getJson('/api/sync/pull')
            ->assertOk()
            ->assertJsonMissingPath('staff.0.pin_hash');

        $mobileToken = $this->mobileToken('standard.admin@posdemo.test');
        $this->withMobileToken($mobileToken)->getJson('/api/v1/mobile/bootstrap')
            ->assertOk()
            ->assertJsonStructure(['staff' => [['offline_verifier' => ['salt', 'hash']]]]);
    }

    private function mobileToken(string $email): string
    {
        app(TenantContext::class)->set(null);

        return $this->postJson('/api/v1/mobile/auth/login', [
            'email' => $email,
            'password' => 'DemoPass123!',
            'device_name' => 'mobile-api-test',
        ])->assertOk()->json('token');
    }

    private function withMobileToken(string $token): static
    {
        Auth::forgetGuards();

        return $this->withToken($token);
    }
}
