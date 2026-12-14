<?php

namespace Database\Seeders;

use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\BusinessDay;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\Store;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

class Mcs534DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (Artisan::call('capos:sync-plans') !== 0) {
            throw new RuntimeException('Unable to synchronize CA-POS plans before seeding demo data.');
        }

        $isProduction = app()->environment('production');
        $demoPassword = config('app.demo_seed_password');
        if ($isProduction && (! is_string($demoPassword) || mb_strlen(trim($demoPassword)) < 16)) {
            throw new RuntimeException('Set DEMO_SEED_PASSWORD to a unique password of at least 16 characters before seeding production demo tenants.');
        }

        $password = Hash::make($demoPassword ?: 'CaposDemo!2026');

        if (! $isProduction) {
            $platformAdmin = User::withoutGlobalScopes()->updateOrCreate(
                ['email' => 'platform.admin@capos.example.test'],
                [
                    'tenant_id' => null,
                    'name' => 'CA-POS Synthetic Platform Admin',
                    'password' => $password,
                    'role' => 'platform_admin',
                    'is_active' => true,
                ],
            );
            $platformAdmin->markEmailAsVerified();
        }

        foreach ($this->tenants() as $definition) {
            DB::transaction(function () use ($definition, $password): void {
                $tenant = Tenant::withTrashed()->firstOrNew(['slug' => $definition['slug']]);
                if ($tenant->exists && $tenant->trashed()) {
                    $tenant->restore();
                }

                $tenant->fill([
                    'uuid' => $tenant->uuid ?: (string) Str::uuid(),
                    'name' => $definition['name'],
                    'status' => 'active',
                    'store_mode' => 'retail',
                ])->save();

                app(TenantContext::class)->run((int) $tenant->id, function () use ($definition, $password, $tenant): void {
                    $admin = User::updateOrCreate(
                        ['email' => $definition['admin_email']],
                        [
                            'tenant_id' => $tenant->id,
                            'name' => $definition['admin_name'],
                            'password' => $password,
                            'role' => 'tenant_admin',
                            'is_active' => true,
                        ],
                    );
                    $admin->markEmailAsVerified();
                    $staff = User::updateOrCreate(
                        ['email' => $definition['staff_email']],
                        [
                            'tenant_id' => $tenant->id,
                            'name' => $definition['staff_name'],
                            'password' => $password,
                            'role' => 'tenant_user',
                            'is_active' => true,
                        ],
                    );
                    $staff->markEmailAsVerified();

                    $stores = [];
                    foreach ($definition['stores'] as $index => $storeName) {
                        $storeUuid = (string) Str::uuid();
                        $store = Store::firstOrNew([
                            'tenant_id' => $tenant->id,
                            'name' => $storeName,
                        ]);
                        $store->fill([
                            'tenant_id' => $tenant->id,
                            'store_uuid' => $store->store_uuid ?: $storeUuid,
                            'name' => $storeName,
                        ])->save();
                        $stores[] = $store;
                    }
                    foreach ($stores as $store) {
                        $staff->stores()->syncWithoutDetaching([
                            $store->id => ['tenant_id' => $tenant->id],
                        ]);
                    }

                    $subscription = TenantSubscription::updateOrCreate(
                        ['tenant_id' => $tenant->id],
                        [
                            'plan_code' => $definition['plan_code'],
                            'billing_cycle' => 'monthly',
                            'status' => 'active',
                            'trial_ends_at' => null,
                            'current_period_start' => now(),
                            'current_period_end' => now()->addMonth(),
                            'grace_period_ends_at' => null,
                            'cancel_at_period_end' => false,
                            'cancelled_at' => null,
                        ],
                    );

                    $category = Category::updateOrCreate(
                        ['slug' => $definition['slug'].'-demo-items'],
                        [
                            'name' => $definition['name'].' Demo Items',
                            'sort_order' => 1,
                            'is_active' => true,
                        ],
                    );

                    $products = [];
                    foreach ($definition['product_count'] ? range(1, $definition['product_count']) : [] as $index) {
                        $sku = strtoupper($definition['slug']).'-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT);
                        $products[] = Product::updateOrCreate(
                            ['sku' => $sku],
                            [
                                'category_id' => $category->id,
                                'name' => $definition['product_prefix'].' '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                                'cost_price' => 20 + $index,
                                'selling_price' => 35 + $index,
                                'stock_qty' => 50,
                                'low_stock_threshold' => 5,
                                'unit_name' => 'piece',
                                'track_inventory' => true,
                                'is_active' => true,
                            ],
                        );
                    }

                    if ($definition['plan_code'] !== 'starter_free') {
                        $this->seedInvoice($tenant, $subscription);
                    }

                    $businessDate = today()->toDateString();
                    foreach ($stores as $index => $store) {
                        $businessDay = BusinessDay::query()
                            ->where('store_id', $store->id)
                            ->whereDate('business_date', $businessDate)
                            ->first();
                        if ($businessDay === null) {
                            $businessDay = BusinessDay::create([
                                'store_id' => $store->id,
                                'business_date' => $businessDate,
                                'status' => 'open',
                                'opened_by' => $admin->id,
                                'opened_at' => now(),
                            ]);
                        }

                        $product = $products[$index % count($products)];
                        $this->seedSale($tenant, $admin, $store, $businessDay, $product, $index + 1);
                    }
                });
            });
        }
    }

    /**
     * @return list<array{
     *     slug: string,
     *     name: string,
     *     plan_code: string,
     *     admin_email: string,
     *     admin_name: string,
     *     staff_email: string,
     *     staff_name: string,
     *     stores: list<string>,
     *     product_count: int,
     *     product_prefix: string
     * }>
     */
    private function tenants(): array
    {
        return [
            [
                'slug' => 'mcs534-kape-iloilo-starter',
                'name' => 'Kape Iloilo Starter',
                'plan_code' => 'starter_free',
                'admin_email' => 'starter.admin@capos.example.test',
                'admin_name' => 'Synthetic Starter Admin',
                'staff_email' => 'starter.staff@capos.example.test',
                'staff_name' => 'Synthetic Starter Staff',
                'stores' => ['Kape Iloilo Main Store'],
                'product_count' => 14,
                'product_prefix' => 'Synthetic Starter Product',
            ],
            [
                'slug' => 'mcs534-batchoy-house-standard',
                'name' => 'Batchoy House Standard',
                'plan_code' => 'cloud_standard',
                'admin_email' => 'standard.admin@capos.example.test',
                'admin_name' => 'Synthetic Standard Admin',
                'staff_email' => 'standard.staff@capos.example.test',
                'staff_name' => 'Synthetic Standard Staff',
                'stores' => ['Batchoy House Main Store'],
                'product_count' => 3,
                'product_prefix' => 'Synthetic Standard Product',
            ],
            [
                'slug' => 'mcs534-western-visayas-mart-premium',
                'name' => 'Western Visayas Mart Premium',
                'plan_code' => 'cloud_premium',
                'admin_email' => 'premium.admin@capos.example.test',
                'admin_name' => 'Synthetic Premium Admin',
                'staff_email' => 'premium.staff@capos.example.test',
                'staff_name' => 'Synthetic Premium Staff',
                'stores' => ['Western Visayas Mart North Branch', 'Western Visayas Mart South Branch'],
                'product_count' => 4,
                'product_prefix' => 'Synthetic Premium Product',
            ],
        ];
    }

    private function seedInvoice(Tenant $tenant, TenantSubscription $subscription): void
    {
        $plan = SubscriptionPlan::query()->where('code', $subscription->plan_code)->firstOrFail();
        $invoiceNumber = 'DEMO-'.strtoupper(str_replace('-', '', $tenant->slug)).'-001';
        $paidAt = now()->subDay();
        $invoice = BillingInvoice::updateOrCreate(
            ['invoice_number' => $invoiceNumber],
            [
                'tenant_id' => $tenant->id,
                'subscription_id' => $subscription->id,
                'plan_code' => $subscription->plan_code,
                'billing_cycle' => 'monthly',
                'amount_centavos' => $plan->monthly_price_centavos,
                'currency' => 'PHP',
                'status' => 'paid',
                'issued_at' => $paidAt,
                'paid_at' => $paidAt,
                'metadata_json' => ['mode' => 'sandbox_simulated', 'synthetic' => true],
            ],
        );

        BillingPayment::updateOrCreate(
            ['provider_reference' => 'demo-'.$tenant->slug.'-payment-001'],
            [
                'invoice_id' => $invoice->id,
                'tenant_id' => $tenant->id,
                'provider' => 'simulated_sandbox',
                'amount_centavos' => $invoice->amount_centavos,
                'status' => 'succeeded',
                'paid_at' => $paidAt,
                'payload_json' => ['event' => 'payment.succeeded', 'synthetic' => true],
            ],
        );
    }

    private function seedSale(
        Tenant $tenant,
        User $cashier,
        Store $store,
        BusinessDay $businessDay,
        Product $product,
        int $dailyOrderNo,
    ): void {
        $shift = Shift::firstOrCreate(
            [
                'tenant_id' => $tenant->id,
                'store_id' => $store->id,
                'device_name' => 'Synthetic Demo Terminal',
            ],
            [
                'uuid' => (string) Str::uuid(),
                'cashier_id' => $cashier->id,
                'business_day_id' => $businessDay->id,
                'store_id' => $store->id,
                'opened_at' => now()->subHours(2),
                'opening_cash' => 5000,
                'status' => 'open',
            ],
        );
        $sale = Sale::firstOrCreate(
            [
                'store_id' => $store->id,
                'order_number' => 'MCS534-'.$tenant->id.'-'.$dailyOrderNo,
            ],
            [
                'uuid' => (string) Str::uuid(),
                'shift_id' => $shift->id,
                'business_day_id' => $businessDay->id,
                'cashier_id' => $cashier->id,
                'store_id' => $store->id,
                'daily_order_no' => $dailyOrderNo,
                'subtotal' => $product->selling_price,
                'grand_total' => $product->selling_price,
                'total_cost' => $product->cost_price,
                'status' => 'completed',
                'sold_at' => now()->subHour(),
            ],
        );

        if (! $sale->items()->exists()) {
            $sale->items()->create([
                'uuid' => (string) Str::uuid(),
                'product_id' => $product->id,
                'product_name' => $product->name,
                'quantity' => 1,
                'unit_cost' => $product->cost_price,
                'unit_price' => $product->selling_price,
                'line_total' => $product->selling_price,
            ]);
        }

        if (! $sale->payments()->exists()) {
            $sale->payments()->create([
                'uuid' => (string) Str::uuid(),
                'method' => 'cash',
                'amount' => $product->selling_price,
                'amount_tendered' => $product->selling_price,
                'change_amount' => 0,
                'paid_at' => now()->subHour(),
            ]);
        }
    }
}
