<?php

namespace Database\Seeders;

use App\Models\BusinessDay;
use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryLog;
use App\Models\Invoice;
use App\Models\LoyaltyProgram;
use App\Models\Modifier;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shift;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\PosPinService;
use App\Services\StoreInventoryService;
use App\Services\TenantAuditLogger;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('capos_plans', []) as $code => $definition) {
            SubscriptionPlan::updateOrCreate(
                ['code' => $code],
                [
                    'name' => $definition['name'],
                    'monthly_price_centavos' => $definition['monthly_price_centavos'],
                    'annual_price_centavos' => $definition['annual_price_centavos'],
                    'trial_days' => $definition['trial_days'],
                    'limits_json' => $definition['limits'],
                    'features_json' => $definition['features'],
                    'sla_target' => $definition['sla_target'],
                    'support_tier' => $definition['support_tier'],
                    'is_active' => true,
                ],
            );
        }
        $plans = $this->seedPlans();
        $this->seedPlatformAdmin();
        $this->ensureLegacyWorkspaceHasPlan($plans['free']);
        if (app()->environment('production')) {
            return;
        }

        $demoAccounts = [];
        foreach ([
            [
                'slug' => 'free-demo', 'name' => 'Demo Tyangge', 'mode' => 'retail', 'plan' => 'free',
                'modules' => ['retail'],
                'admin_email' => 'free.admin@posdemo.test', 'cashier_email' => 'free.cashier@posdemo.test',
            ],
            [
                'slug' => 'standard-demo', 'name' => 'Demo Kape & Eatery', 'mode' => 'restaurant', 'plan' => 'standard',
                'modules' => ['cafe', 'restaurant', 'loyalty'],
                'admin_email' => 'standard.admin@posdemo.test', 'cashier_email' => 'standard.cashier@posdemo.test',
            ],
            [
                'slug' => 'premium-demo', 'name' => 'Demo Pharmacy & Mini-Mart', 'mode' => 'specialty_expiry', 'plan' => 'premium',
                'modules' => ['retail', 'specialty_expiry'],
                'admin_email' => 'premium.admin@posdemo.test', 'cashier_email' => 'premium.cashier@posdemo.test',
            ],
        ] as $demo) {
            $demoAccounts[] = [
                'workspace' => $demo['name'],
                'role' => 'Tenant Admin',
                'email' => $demo['admin_email'],
                'password' => 'DemoPass123!',
                'pos_pin' => '123456',
                'manager_pin' => '246824',
            ];
            $demoAccounts[] = [
                'workspace' => $demo['name'],
                'role' => 'Cashier',
                'email' => $demo['cashier_email'],
                'password' => 'DemoPass123!',
                'pos_pin' => '111111',
                'manager_pin' => '—',
            ];
            $tenant = Tenant::firstOrNew(['slug' => $demo['slug']]);
            $tenant->uuid ??= (string) Str::uuid();
            $tenant->fill([
                'name' => $demo['name'],
                'status' => 'active',
                'store_mode' => $demo['mode'],
            ])->save();

            app(TenantContext::class)->run((int) $tenant->id, function () use ($tenant, $demo, $plans): void {
                $admin = User::updateOrCreate(
                    ['email' => $demo['admin_email']],
                    [
                        'tenant_id' => $tenant->id,
                        'name' => $demo['name'].' Owner',
                        'password' => Hash::make('DemoPass123!'),
                        'role' => 'tenant_admin',
                        'pin_hash' => Hash::make('246824'),
                        ...app(PosPinService::class)->pinAttributesFor('123456'),
                        'is_active' => true,
                    ],
                );
                $admin->markEmailAsVerified();
                $cashier = User::updateOrCreate(
                    ['email' => $demo['cashier_email']],
                    [
                        'tenant_id' => $tenant->id,
                        'name' => 'Demo Cashier',
                        'password' => Hash::make('DemoPass123!'),
                        'role' => 'tenant_user',
                        'pin_hash' => Hash::make('135713'),
                        ...app(PosPinService::class)->pinAttributesFor('111111'),
                        'is_active' => true,
                    ],
                );
                $cashier->markEmailAsVerified();

                StoreSetting::updateOrCreate(['tenant_id' => $tenant->id], [
                    'store_name' => $tenant->name,
                    'store_address' => null,
                    'contact_number' => null,
                    'store_mode' => $demo['mode'],
                    'enabled_modules' => $demo['modules'],
                    'receipt_footer' => 'DEMO DATA — NOT AN OFFICIAL RECEIPT OR SALES INVOICE',
                    'payment_config' => [
                        'cash' => ['enabled' => true],
                        'gcash' => ['enabled' => true],
                        'maya' => ['enabled' => $demo['mode'] === 'cafe'],
                        'bank_transfer' => ['enabled' => false],
                    ],
                ]);
                $store = Store::firstOrCreate(
                    ['tenant_id' => $tenant->id, 'store_uuid' => $tenant->uuid],
                    [
                        'name' => $tenant->name,
                        'tax_regime' => 'NON_VAT',
                        'vat_rate' => 12,
                        'vat_registered' => false,
                        'allow_negative_stock' => false,
                        'require_pin_for_line_void' => true,
                    ],
                );
                $cashier->stores()->syncWithoutDetaching([
                    $store->id => ['tenant_id' => $tenant->id],
                ]);

                if (in_array('loyalty', $demo['modules'], true)) {
                    LoyaltyProgram::updateOrCreate(
                        ['tenant_id' => $tenant->id],
                        [
                            'is_enabled' => true,
                            'program_name' => 'Kape Rewards',
                            'stamps_required' => 10,
                            'reward_type' => 'fixed_discount',
                            'reward_value' => 120,
                            'qualifying_category_ids' => null,
                        ],
                    );

                    foreach ([
                        ['Mika Santos', 3],
                        ['Paolo Reyes', 5],
                        ['Aira Cruz', 9],
                        ['Noel Garcia', 10],
                        ['Lia Mendoza', 1],
                        ['Carlo Flores', 6],
                        ['Bea Ramos', 4],
                        ['Jules Navarro', 7],
                    ] as $index => [$name, $stamps]) {
                        Customer::updateOrCreate(
                            ['phone' => sprintf('091700000%02d', $index + 1)],
                            [
                                'name' => $name,
                                'stamps_balance' => $stamps,
                                'lifetime_stamps' => $stamps + 10,
                                'total_visits' => $stamps + 3,
                                'privacy_consent_at' => now()->subDays($index + 1),
                            ],
                        );
                    }
                }

                $subscription = Subscription::updateOrCreate(
                    ['tenant_id' => $tenant->id],
                    [
                        'plan_id' => $plans[$demo['plan']]->id,
                        'billing_cycle' => 'monthly',
                        'status' => $demo['plan'] === 'free' ? 'active' : 'trialing',
                        'current_period_start' => now(),
                        'current_period_end' => now()->addMonth(),
                        'trial_ends_at' => $demo['plan'] === 'free' ? null : now()->addDays(14),
                        'grace_ends_at' => null,
                        'cancel_at_period_end' => false,
                    ],
                );
                $saasPlanCode = match ($demo['plan']) {
                    'premium' => 'cloud_premium',
                    'standard' => 'cloud_standard',
                    default => 'starter_free',
                };
                TenantSubscription::updateOrCreate(
                    ['tenant_id' => $tenant->id],
                    [
                        'plan_code' => $saasPlanCode,
                        'billing_cycle' => 'monthly',
                        'status' => $saasPlanCode === 'starter_free' ? 'active' : 'trialing',
                        'trial_ends_at' => $saasPlanCode === 'starter_free' ? null : now()->addDays(14),
                        'current_period_start' => now(),
                        'current_period_end' => now()->addMonth(),
                    ],
                );

                Invoice::updateOrCreate(
                    ['tenant_id' => $tenant->id, 'description' => 'Seeded '.$plans[$demo['plan']]->name.' plan — sandbox only'],
                    [
                        'uuid' => $tenant->uuid,
                        'tenant_id' => $tenant->id,
                        'subscription_id' => $subscription->id,
                        'plan_id' => $plans[$demo['plan']]->id,
                        'amount' => $demo['plan'] === 'free' ? 0 : $plans[$demo['plan']]->monthly_price,
                        'billing_cycle' => 'monthly',
                        'status' => 'simulated',
                        'description' => 'Seeded '.$plans[$demo['plan']]->name.' plan — sandbox only',
                        'period_start' => now(),
                        'period_end' => now()->addMonth(),
                    ],
                );

                $products = $this->seedCatalog($demo['mode']);
                foreach ($products as $product) {
                    DB::table('store_inventories')->insertOrIgnore([
                        'tenant_id' => $tenant->id,
                        'store_id' => $store->id,
                        'product_id' => $product->id,
                        'stock_qty' => $product->stock_qty,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                $this->seedSampleShiftAndSale($tenant, $cashier, $products[0], $store);
            });
        }

        $this->call(DatasetExcelSeeder::class);
        $this->command?->table(
            ['Workspace', 'Role', 'Email', 'Password', 'POS PIN', 'Manager PIN'],
            $demoAccounts,
        );

        app(TenantAuditLogger::class)->record('seed.demo_workspaces_ready', null, null, ['workspaces' => 3]);
    }

    private function ensureLegacyWorkspaceHasPlan(Plan $freePlan): void
    {
        $legacyTenant = Tenant::query()->where('name', 'Imported POS Workspace')->first();
        if ($legacyTenant && ! $legacyTenant->subscriptions()->exists()) {
            $legacyTenant->subscriptions()->create([
                'plan_id' => $freePlan->id,
                'billing_cycle' => 'monthly',
                'status' => 'active',
                'current_period_start' => now(),
                'current_period_end' => now()->addMonth(),
            ]);
        }
        if ($legacyTenant) {
            TenantSubscription::updateOrCreate(
                ['tenant_id' => $legacyTenant->id],
                [
                    'plan_code' => 'starter_free',
                    'billing_cycle' => 'monthly',
                    'status' => 'active',
                    'current_period_start' => now(),
                    'current_period_end' => now()->addMonth(),
                ],
            );
        }
    }

    private function seedPlatformAdmin(): void
    {
        $isProduction = app()->environment('production');
        $email = $isProduction ? config('app.platform_admin_email') : 'platform.admin@posdemo.test';
        $password = $isProduction ? config('app.platform_admin_password') : 'DemoPass123!';

        if ($isProduction && (! $email || ! $password)) {
            throw new \RuntimeException('Set PLATFORM_ADMIN_EMAIL and PLATFORM_ADMIN_PASSWORD before seeding production.');
        }

        $admin = User::withoutGlobalScopes()->updateOrCreate(
            ['email' => $email],
            [
                'tenant_id' => null,
                'name' => 'Platform Demo Admin',
                'password' => Hash::make($password),
                'role' => 'platform_admin',
                'pin_hash' => null,
                'is_active' => true,
            ],
        );
        $admin->markEmailAsVerified();
    }

    private function seedPlans(): array
    {
        $legacySlugs = [
            'starter_free' => 'free',
            'cloud_standard' => 'standard',
            'cloud_premium' => 'premium',
        ];
        $plans = [];
        foreach (config('capos_plans', []) as $code => $definition) {
            $slug = $legacySlugs[$code] ?? $code;
            $limits = $definition['limits'];
            $features = $definition['features'];

            $plan = Plan::updateOrCreate(['slug' => $slug], [
                'name' => $definition['name'],
                'monthly_price' => $definition['monthly_price_centavos'] / 100,
                'annual_price' => $definition['annual_price_centavos'] / 100,
                'max_users' => $limits['max_users'],
                'max_records_per_month' => $limits['max_records_per_month'],
                'max_storage_mb' => $limits['storage_mb'],
                'max_api_calls_per_day' => $limits['api_calls_per_day'],
                'reports_level' => $features['cloud_hq_reports'] ? 'full' : 'basic',
                'support_tier' => $definition['support_tier'],
                'uptime_sla' => $definition['sla_target'] ?? 'None',
                'trial_days' => $definition['trial_days'],
                'limits_json' => $limits,
                'is_active' => true,
            ]);
            $plans[$slug] = $plan;
        }

        return $plans;
    }

    private function seedCatalog(string $mode): array
    {
        if ($mode === 'specialty_expiry') {
            $categories = [];
            foreach (['Pharmacy', 'Personal Care', 'Mini-Mart'] as $index => $name) {
                $categories[$name] = Category::updateOrCreate(
                    ['slug' => Str::slug($name)],
                    ['name' => $name, 'sort_order' => $index + 1, 'is_active' => true],
                );
            }

            $medicine = $this->seedProduct('PH-001', 80, [
                'category_id' => $categories['Pharmacy']->id,
                'name' => 'Paracetamol 500mg',
                'barcode' => '480900000101',
                'cost_price' => 1.5,
                'selling_price' => 3,
                'low_stock_threshold' => 10,
                'unit_name' => 'tablet',
                'units_per_purchase' => 1,
                'track_inventory' => true,
                'batch_number' => 'DEMO-PH-001',
                'expiry_date' => today()->addDays(18)->toDateString(),
                'is_active' => true,
            ]);
            $vitamins = $this->seedProduct('PH-002', 35, [
                'category_id' => $categories['Pharmacy']->id,
                'name' => 'Vitamin C 500mg',
                'barcode' => '480900000102',
                'cost_price' => 2,
                'selling_price' => 5,
                'low_stock_threshold' => 5,
                'unit_name' => 'tablet',
                'units_per_purchase' => 1,
                'track_inventory' => true,
                'is_active' => true,
            ]);
            $water = $this->seedProduct('PH-003', 48, [
                'category_id' => $categories['Mini-Mart']->id,
                'name' => 'Bottled Water 500ml',
                'barcode' => '480900000103',
                'cost_price' => 12,
                'selling_price' => 20,
                'low_stock_threshold' => 5,
                'unit_name' => 'bottle',
                'units_per_purchase' => 1,
                'track_inventory' => true,
                'is_active' => true,
            ]);

            return [$medicine, $vitamins, $water];
        }

        $categoryNames = in_array($mode, ['cafe', 'restaurant'], true)
            ? ['Coffee', 'Milk Tea', 'Pastries']
            : ['Beverages', 'Snacks', 'Pantry'];
        $categories = [];

        foreach ($categoryNames as $index => $name) {
            $slug = Str::slug($name);
            $categories[$name] = Category::updateOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'sort_order' => $index + 1, 'is_active' => true],
            );
        }

        if (in_array($mode, ['cafe', 'restaurant'], true)) {
            $retailCategories = [];
            foreach (['Beverages', 'Snacks', 'Pantry'] as $index => $name) {
                $retailCategories[$name] = Category::updateOrCreate(
                    ['slug' => Str::slug($name)],
                    ['name' => $name, 'sort_order' => $index + 10, 'is_active' => true],
                );
            }
            $water = $this->seedProduct('RET-001', 48, [
                'category_id' => $retailCategories['Beverages']->id,
                'name' => 'Bottled Water 500ml',
                'barcode' => '480900000001',
                'cost_price' => 12,
                'selling_price' => 20,
                'low_stock_threshold' => 5,
                'unit_name' => 'bottle',
                'units_per_purchase' => 1,
                'track_inventory' => true,
                'is_active' => true,
            ]);
            $first = $this->seedProduct('CAFE-001', 0, [
                'category_id' => $categories['Milk Tea']->id,
                'name' => 'Brown Sugar Milk Tea',
                'barcode' => null,
                'cost_price' => 42,
                'selling_price' => 89,
                'low_stock_threshold' => 5,
                'unit_name' => 'cup',
                'units_per_purchase' => 1,
                'has_variants' => true,
                'track_inventory' => false,
                'is_active' => true,
            ]);
            $first->variants()->updateOrCreate(['name' => 'Regular'], ['cost_price' => 42, 'selling_price' => 89, 'is_active' => true]);
            $first->variants()->updateOrCreate(['name' => 'Large'], ['cost_price' => 55, 'selling_price' => 119, 'is_active' => true]);
            $modifier = Modifier::updateOrCreate(['name' => 'Extra Pearl'], ['additional_price' => 15, 'is_active' => true]);
            $first->modifiers()->syncWithoutDetaching([$modifier->id => ['tenant_id' => app(TenantContext::class)->id()]]);
            $second = $this->seedProduct('CAFE-002', 0, [
                'category_id' => $categories['Coffee']->id,
                'name' => 'Iced Americano',
                'barcode' => null,
                'cost_price' => 26,
                'selling_price' => 65,
                'low_stock_threshold' => 5,
                'unit_name' => 'cup',
                'units_per_purchase' => 1,
                'track_inventory' => false,
                'is_active' => true,
            ]);
            $third = $this->seedProduct('CAFE-003', 34, [
                'category_id' => $categories['Pastries']->id,
                'name' => 'Cheese Roll',
                'barcode' => '480900000003',
                'cost_price' => 18,
                'selling_price' => 35,
                'low_stock_threshold' => 5,
                'unit_name' => 'piece',
                'purchase_unit_name' => 'box',
                'units_per_purchase' => 12,
                'track_inventory' => true,
                'is_active' => true,
            ]);

            return [$water, $second, $first, $third];
        }

        $first = $this->seedProduct('RET-001', 48, [
            'category_id' => $categories['Beverages']->id,
            'name' => 'Bottled Water 500ml',
            'barcode' => '480900000001',
            'cost_price' => 12,
            'selling_price' => 20,
            'low_stock_threshold' => 5,
            'unit_name' => 'bottle',
            'units_per_purchase' => 1,
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $second = $this->seedProduct('RET-002', 120, [
            'category_id' => $categories['Pantry']->id,
            'name' => 'Instant Noodles',
            'barcode' => '480900000002',
            'cost_price' => 10,
            'selling_price' => 15,
            'low_stock_threshold' => 5,
            'unit_name' => 'piece',
            'purchase_unit_name' => 'case',
            'units_per_purchase' => 40,
            'track_inventory' => true,
            'is_active' => true,
        ]);
        $third = $this->seedProduct('RET-003', 36, [
            'category_id' => $categories['Snacks']->id,
            'name' => 'Chocolate Biscuit',
            'barcode' => null,
            'cost_price' => 8,
            'selling_price' => 12,
            'low_stock_threshold' => 5,
            'unit_name' => 'pack',
            'units_per_purchase' => 1,
            'track_inventory' => true,
            'is_active' => true,
        ]);

        return [$first, $second, $third];
    }

    private function seedProduct(string $sku, float $initialStock, array $attributes): Product
    {
        $product = Product::firstOrNew(['sku' => $sku]);
        $product->fill($attributes);
        if (! $product->exists) {
            $product->stock_qty = $initialStock;
        }
        $product->save();

        return $product;
    }

    private function seedSampleShiftAndSale(Tenant $tenant, User $cashier, Product $product, Store $store): void
    {
        $admin = User::query()->where('role', 'tenant_admin')->firstOrFail();
        $businessDate = now(config('app.timezone'))->toDateString();
        $businessDay = BusinessDay::query()
            ->where('store_id', $store->id)
            ->whereDate('business_date', $businessDate)
            ->first();
        if (! $businessDay) {
            $businessDay = BusinessDay::create([
                'store_id' => $store->id,
                'business_date' => $businessDate,
                'status' => 'open',
                'opened_by' => $admin->id,
                'opened_at' => now(),
            ]);
        }
        $shiftUuid = $tenant->slug.'-sample-shift';
        $paymentMethod = in_array($tenant->store_mode, ['cafe', 'restaurant'], true) ? 'gcash' : 'cash';
        $cashSaleTotal = $paymentMethod === 'cash' ? (float) $product->selling_price : 0;
        $ewalletSaleTotal = $paymentMethod === 'cash' ? 0 : (float) $product->selling_price;
        $shift = Shift::firstOrCreate(
            ['uuid' => $shiftUuid],
            [
                'device_name' => 'Demo Tablet',
                'store_id' => $store->id,
                'cashier_id' => $cashier->id,
                'business_day_id' => $businessDay->id,
                'opened_at' => now()->startOfDay(),
                'opening_cash' => 1000,
                'total_cash_sales' => $cashSaleTotal,
                'total_ewallet_sales' => $ewalletSaleTotal,
                'expected_cash' => 1000 + $cashSaleTotal,
                'status' => 'open',
            ],
        );
        if ($shift->business_day_id !== $businessDay->id) {
            $shift->update(['business_day_id' => $businessDay->id]);
        }
        if ($shift->store_id === null) {
            $shift->update(['store_id' => $store->id]);
        }
        $businessDay->update([
            'opening_float_total' => Shift::query()->where('business_day_id', $businessDay->id)->sum('opening_cash'),
        ]);

        $saleUuid = $tenant->slug.'-sample-sale';
        $sale = Sale::firstOrCreate(
            ['uuid' => $saleUuid],
            [
                'shift_id' => $shift->id,
                'store_id' => $store->id,
                'business_day_id' => $businessDay->id,
                'cashier_id' => $cashier->id,
                'order_number' => strtoupper(substr($tenant->slug, 0, 5)).'-0001',
                'daily_order_no' => 1,
                'subtotal' => $product->selling_price,
                'discount_amount' => 0,
                'grand_total' => $product->selling_price,
                'total_cost' => $product->cost_price,
                'status' => 'completed',
                'sold_at' => now(),
            ],
        );
        if ($sale->business_day_id !== $businessDay->id || $sale->daily_order_no === null) {
            $sale->update([
                'business_day_id' => $businessDay->id,
                'daily_order_no' => 1,
            ]);
        }
        if ($sale->store_id === null) {
            $sale->update(['store_id' => $store->id]);
        }

        if ($sale->wasRecentlyCreated) {
            SaleItem::create([
                'uuid' => (string) Str::uuid(),
                'sale_id' => $sale->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => 1,
                'unit_cost' => $product->cost_price,
                'unit_price' => $product->selling_price,
                'line_total' => $product->selling_price,
            ]);
            $sale->payments()->create([
                'uuid' => (string) Str::uuid(),
                'method' => $paymentMethod,
                'amount' => $product->selling_price,
                'amount_tendered' => $paymentMethod === 'cash' ? $product->selling_price : null,
                'change_amount' => 0,
                'reference_number' => $paymentMethod === 'gcash' ? 'DEMO-GCASH-001' : null,
                'paid_at' => now(),
            ]);
        }

        if ($product->track_inventory
            && ! InventoryLog::where('reference_uuid', $sale->uuid)->where('type', 'sale')->exists()) {
            $quantityAfter = app(StoreInventoryService::class)->change($product, $store, -1);
            InventoryLog::create([
                'store_id' => $store->id,
                'product_id' => $product->id,
                'user_id' => $cashier->id,
                'reference_uuid' => $sale->uuid,
                'type' => 'sale',
                'qty_change' => -1,
                'qty_after' => $quantityAfter,
                'notes' => 'Seeded demo sale.',
            ]);
        }
    }
}
