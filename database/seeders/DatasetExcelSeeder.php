<?php

namespace Database\Seeders;

use App\Models\BusinessDay;
use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryLog;
use App\Models\LoyaltyProgram;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shift;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BusinessDayReadingService;
use App\Services\PosPinService;
use App\Support\StoreArchetypes;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

class DatasetExcelSeeder extends Seeder
{
    private const MAIN_NAMESPACE = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const RELATIONSHIP_NAMESPACE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const PACKAGE_NAMESPACE = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const ADMIN_EMAILS = [
        'retail' => 'admin.retail@capos.test',
        'cafe' => 'admin.cafe@capos.test',
        'restaurant' => 'admin.eatery@capos.test',
        'specialty_expiry' => 'admin.botika@capos.test',
        'service' => 'admin.salon@capos.test',
        'weight_bulk' => 'admin.fresh@capos.test',
    ];

    public function run(): void
    {
        if (app()->environment('testing')) {
            $this->command?->info('Dataset Excel import skipped during automated tests.');

            return;
        }

        if (app()->environment('production')) {
            $this->command?->warn('Dataset Excel import skipped in production.');

            return;
        }

        $path = database_path('seeders/data/CA-POS_Multi_Industry_MSME_Dataset.xlsx');
        if (! is_file($path)) {
            $this->command?->warn("Dataset Excel import skipped: workbook not found at {$path}.");

            return;
        }

        if (! class_exists(ZipArchive::class) || ! function_exists('simplexml_load_string')) {
            throw new RuntimeException('Dataset import requires the PHP ZipArchive and SimpleXML extensions.');
        }

        $sheets = $this->readWorkbook($path);
        $tenants = $this->tableRows($sheets, 'Overview & Summary', 'Tenant Code');
        $products = $this->tableRows($sheets, 'Products_Catalog', 'tenant_code');
        $receipts = $this->tableRows($sheets, 'Historical_Sales_Receipts', 'receipt_no');
        $items = $this->tableRows($sheets, 'Sale_Line_Items', 'receipt_no');

        $this->validateDataset($tenants, $products, $receipts, $items);

        $plans = Plan::query()->whereIn('slug', ['free', 'standard', 'premium'])->get()->keyBy('slug');
        if ($plans->count() !== 3) {
            throw new RuntimeException('Seed the Free, Standard, and Premium plans before importing the dataset.');
        }

        $stats = DB::transaction(function () use ($tenants, $products, $receipts, $items, $plans): array {
            $tenantByCode = [];
            $productByTenantAndSku = [];
            $adminEmails = [];
            $pinAccounts = [];
            $offlineQueued = 0;

            foreach ($tenants as $tenantRow) {
                $code = $this->requiredString($tenantRow, 'Tenant Code');
                $archetype = $this->requiredString($tenantRow, 'Archetype Key');
                $storeName = $this->requiredString($tenantRow, 'Sample Tenant Store Name');
                $requestedPlan = Str::slug($this->requiredString($tenantRow, 'SaaS Plan Tier'));
                $planSlug = match (true) {
                    $archetype === 'service' && $requestedPlan === 'standard' => 'premium',
                    $code === 'TEN-02' && $archetype === 'cafe' && $requestedPlan === 'free' => 'standard',
                    default => $requestedPlan,
                };
                $plan = $plans->get($planSlug);

                if (! $plan) {
                    throw new RuntimeException("Dataset tenant {$code} refers to unknown plan '{$requestedPlan}'.");
                }

                $requiredModules = StoreArchetypes::modulesForPreset($archetype);
                $unavailableModules = array_diff($requiredModules, StoreArchetypes::availableModulesForPlan($plan));
                if ($unavailableModules !== []) {
                    throw new RuntimeException(
                        "Plan '{$plan->slug}' does not allow the '{$archetype}' archetype for tenant {$code}."
                    );
                }

                if ($planSlug !== $requestedPlan) {
                    $this->command?->warn(
                        $code === 'TEN-02' && $archetype === 'cafe'
                            ? 'Tenant TEN-02 is Standard in CA-POS so its seeded Cafe Loyalty program is plan-eligible.'
                            : "Tenant {$code} is Premium in CA-POS because the workbook's Standard plan does not include service."
                    );
                }

                $tenant = Tenant::updateOrCreate(
                    ['slug' => 'dataset-'.Str::slug($code)],
                    [
                        'uuid' => $this->deterministicUuid("tenant:{$code}"),
                        'name' => $storeName,
                        'status' => 'active',
                        'store_mode' => $archetype,
                        'storage_used_bytes' => 0,
                    ],
                );
                $adminEmail = self::ADMIN_EMAILS[$archetype] ?? null;
                if (! $adminEmail) {
                    throw new RuntimeException("No demo admin email is configured for archetype '{$archetype}'.");
                }

                $tenantByCode[$code] = [
                    'tenant' => $tenant,
                    'archetype' => $archetype,
                    'store_name' => $storeName,
                    'plan' => $plan,
                    'admin_email' => $adminEmail,
                ];
                $adminEmails[$storeName] = ['email' => $adminEmail, 'plan' => $plan->name];
                $pinAccounts[] = [
                    'name' => $storeName.' Admin',
                    'email' => $adminEmail,
                    'password' => 'password',
                    'pin' => '123456',
                    'manager_pin' => '246824',
                    'plan' => $plan->name,
                ];
            }

            foreach ($products as $row) {
                $tenantCode = $this->requiredString($row, 'tenant_code');
                $tenant = $tenantByCode[$tenantCode] ?? null;
                if (! $tenant) {
                    throw new RuntimeException("Product references unknown tenant code '{$tenantCode}'.");
                }

                app(TenantContext::class)->run((int) $tenant['tenant']->id, function () use (
                    $row,
                    $tenantCode,
                    &$productByTenantAndSku
                ): void {
                    $categoryName = $this->requiredString($row, 'category');
                    $categorySlug = Str::slug($categoryName);
                    $category = Category::withTrashed()->updateOrCreate(
                        ['slug' => $categorySlug],
                        [
                            'name' => $categoryName,
                            'sort_order' => Category::withTrashed()->where('slug', $categorySlug)->value('sort_order') ?? 0,
                            'is_active' => true,
                        ],
                    );
                    if ($category->trashed()) {
                        $category->restore();
                    }

                    $sku = $this->requiredString($row, 'sku');
                    $batchNumber = $this->nullableString($this->value($row, 'batch_number'));
                    $expiryDate = $this->excelDate($this->value($row, 'expiry_date'));
                    $product = Product::updateOrCreate(
                        ['sku' => $sku],
                        [
                            'category_id' => $category->id,
                            'name' => $this->requiredString($row, 'product_name'),
                            'barcode' => $this->nullableString($this->value($row, 'barcode')),
                            'cost_price' => $this->requiredNumber($row, 'cost_price_php'),
                            'selling_price' => $this->requiredNumber($row, 'selling_price_php'),
                            'wholesale_price' => $this->nullableNumber($this->value($row, 'wholesale_price_php')),
                            'stock_qty' => $this->requiredNumber($row, 'stock_qty'),
                            'low_stock_threshold' => $this->requiredNumber($row, 'reorder_level'),
                            'unit_name' => $this->requiredString($row, 'unit'),
                            'units_per_purchase' => $this->requiredNumber($row, 'conversion_factor'),
                            'has_variants' => false,
                            'track_inventory' => $this->booleanValue($this->value($row, 'track_inventory')),
                            'is_active' => true,
                            'batch_number' => $batchNumber,
                            'expiry_date' => $expiryDate?->toDateString(),
                            'notes' => $this->nullableString($this->value($row, 'modifiers_or_notes')),
                        ],
                    );
                    $productByTenantAndSku[$tenantCode][$sku] = $product;

                    if ($batchNumber || $expiryDate) {
                        $batchUuid = $this->deterministicUuid("batch:{$tenantCode}:{$sku}:".($batchNumber ?? 'no-number'));
                        InventoryLog::firstOrCreate(
                            [
                                'product_id' => $product->id,
                                'reference_uuid' => $batchUuid,
                                'type' => 'stock_in',
                            ],
                            [
                                'user_id' => null,
                                'qty_change' => $product->stock_qty,
                                'qty_after' => $product->stock_qty,
                                'batch_number' => $batchNumber,
                                'expiry_date' => $expiryDate?->toDateString(),
                                'notes' => 'Opening stock imported from the synthetic dataset.',
                            ],
                        );
                    }
                });
            }

            foreach ($tenantByCode as $code => $tenantData) {
                $tenant = $tenantData['tenant'];
                $tenantReceipts = array_values(array_filter(
                    $receipts,
                    fn (array $row): bool => $this->requiredString($row, 'tenant_code') === $code,
                ));
                $tenantItems = array_values(array_filter(
                    $items,
                    fn (array $row): bool => $this->requiredString($row, 'tenant_code') === $code,
                ));

                app(TenantContext::class)->run((int) $tenant->id, function () use (
                    $tenant,
                    $tenantData,
                    $code,
                    $tenantReceipts,
                    $tenantItems,
                    $productByTenantAndSku,
                    &$offlineQueued,
                    &$pinAccounts
                ): void {
                    $admin = User::updateOrCreate(
                        ['email' => $tenantData['admin_email']],
                        [
                            'name' => $tenantData['store_name'].' Admin',
                            'password' => Hash::make('password'),
                            'role' => 'tenant_admin',
                            'pin_hash' => Hash::make('246824'),
                            ...$this->posPinAttributes('123456'),
                            'is_active' => true,
                        ],
                    );
                    $admin->markEmailAsVerified();

                    StoreSetting::updateOrCreate(['tenant_id' => $tenant->id], [
                        'store_name' => $tenantData['store_name'],
                        'store_mode' => $tenantData['archetype'],
                        'enabled_modules' => $this->enabledModulesForTenant($tenantData, $code),
                        'receipt_footer' => 'SYNTHETIC DEMO DATA — NOT AN OFFICIAL RECEIPT OR SALES INVOICE',
                        'payment_config' => [
                            'cash' => ['enabled' => true],
                            'gcash' => ['enabled' => true],
                            'maya' => ['enabled' => true],
                            'bank_transfer' => ['enabled' => true],
                        ],
                    ]);
                    $store = Store::firstOrCreate(
                        ['tenant_id' => $tenant->id, 'store_uuid' => $tenant->uuid],
                        [
                            'name' => $tenantData['store_name'],
                            'tax_regime' => 'NON_VAT',
                            'vat_rate' => 12,
                            'vat_registered' => false,
                        ],
                    );

                    $receiptDates = array_values(array_unique(array_map(
                        fn (array $receipt): string => $this->excelDate($this->value($receipt, 'sold_at'))
                            ?->toDateString() ?? throw new RuntimeException('A receipt has no valid business date.'),
                        $tenantReceipts,
                    )));
                    sort($receiptDates);
                    $businessDaysByDate = [];
                    $today = now(config('app.timezone'))->toDateString();
                    foreach ($receiptDates as $date) {
                        $isToday = $date === $today;
                        $zReadingNumber = $isToday
                            ? null
                            : (int) BusinessDay::query()->whereNotNull('z_reading_number')->max('z_reading_number') + 1;
                        $businessDaysByDate[$date] = $this->businessDayForDate($store, $date, [
                            'store_id' => $store->id,
                            'z_reading_number' => $zReadingNumber,
                            'status' => $isToday ? 'open' : 'closed',
                            'opened_by' => $admin->id,
                            'opened_at' => Carbon::parse($date, config('app.timezone'))->startOfDay(),
                            'closed_by' => $isToday ? null : $admin->id,
                            'closed_at' => $isToday ? null : Carbon::parse($date, config('app.timezone'))->endOfDay(),
                        ]);
                    }
                    $businessDaysByDate[$today] ??= $this->businessDayForDate($store, $today, [
                        'store_id' => $store->id,
                        'status' => 'open',
                        'opened_by' => $admin->id,
                        'opened_at' => now(),
                    ]);

                    if ($code === 'TEN-02' && $tenantData['archetype'] === 'cafe') {
                        LoyaltyProgram::updateOrCreate(
                            ['tenant_id' => $tenant->id],
                            [
                                'is_enabled' => true,
                                'program_name' => 'Kape Iloilo Rewards',
                                'stamps_required' => 10,
                                'reward_type' => 'fixed_discount',
                                'reward_value' => 120,
                                'qualifying_category_ids' => null,
                            ],
                        );
                        foreach ([
                            ['Ana Dela Cruz', 2],
                            ['Miguel Santos', 5],
                            ['Liza Reyes', 9],
                            ['Rafael Garcia', 10],
                            ['Mia Flores', 4],
                            ['Carlo Mendoza', 6],
                            ['Bea Navarro', 1],
                            ['Nico Ramos', 7],
                            ['Ella Torres', 3],
                            ['Joaquin Cruz', 8],
                        ] as $index => [$name, $stamps]) {
                            Customer::updateOrCreate(
                                ['phone' => sprintf('091800000%02d', $index + 1)],
                                [
                                    'name' => $name,
                                    'stamps_balance' => $stamps,
                                    'lifetime_stamps' => $stamps + 12,
                                    'total_visits' => $stamps + 4,
                                    'privacy_consent_at' => now()->subDays($index + 1),
                                ],
                            );
                        }
                    }

                    Subscription::updateOrCreate(
                        ['tenant_id' => $tenant->id],
                        [
                            'plan_id' => $tenantData['plan']->id,
                            'billing_cycle' => 'monthly',
                            'status' => 'active',
                            'current_period_start' => now()->startOfMonth(),
                            'current_period_end' => now()->startOfMonth()->addMonth(),
                            'trial_ends_at' => null,
                            'grace_ends_at' => null,
                            'cancel_at_period_end' => false,
                        ],
                    );

                    $staffUsers = [];
                    $staffPinAccounts = [];
                    $cashierReceiptCounts = [];
                    foreach ($tenantReceipts as $receipt) {
                        $cashierName = $this->requiredString($receipt, 'cashier_name');
                        $cashierReceiptCounts[$cashierName] = ($cashierReceiptCounts[$cashierName] ?? 0) + 1;
                    }

                    $cashierNames = array_keys($cashierReceiptCounts);
                    usort($cashierNames, fn (string $first, string $second): int => ($cashierReceiptCounts[$second] <=> $cashierReceiptCounts[$first])
                            ?: strcmp(strtolower($first), strtolower($second))
                    );

                    $userSlots = $tenantData['plan']->max_users === null
                        ? PHP_INT_MAX
                        : max(0, $tenantData['plan']->max_users - 1);
                    $selectedCashierNames = array_slice($cashierNames, 0, $userSlots);
                    $representativeCashierName = $selectedCashierNames[0] ?? null;
                    if ($cashierNames !== [] && $representativeCashierName === null) {
                        throw new RuntimeException("Plan '{$tenantData['plan']->slug}' has no user slot for a cashier in {$code}.");
                    }

                    $assignedStaffNames = [];
                    foreach ($tenantItems as $item) {
                        $assignedStaff = $this->nullableString($this->value($item, 'assigned_staff'));
                        if ($assignedStaff) {
                            $assignedStaffNames[] = $assignedStaff;
                        }
                    }

                    $selectedNames = $selectedCashierNames;
                    $selectedNameKeys = array_fill_keys(
                        array_map(fn (string $name): string => Str::lower($name), $selectedNames),
                        true,
                    );
                    foreach (array_unique($assignedStaffNames) as $staffName) {
                        $staffKey = Str::lower($staffName);
                        if (isset($selectedNameKeys[$staffKey])) {
                            continue;
                        }
                        if (count($selectedNames) >= $userSlots) {
                            throw new RuntimeException(
                                "Plan '{$tenantData['plan']->slug}' has insufficient user capacity for assigned staff in {$code}."
                            );
                        }
                        $selectedNames[] = $staffName;
                        $selectedNameKeys[$staffKey] = true;
                    }

                    foreach (array_unique($selectedNames) as $staffName) {
                        $email = 'staff.'.Str::slug($tenant->slug).'.'.Str::slug($staffName).'@capos.test';
                        $staffPin = in_array($staffName, $selectedCashierNames, true) ? '111111' : '222222';
                        $staffUser = User::updateOrCreate(
                            ['email' => $email],
                            [
                                'name' => $staffName,
                                'password' => Hash::make('password'),
                                'role' => 'tenant_user',
                                'pin_hash' => null,
                                ...$this->posPinAttributes($staffPin),
                                'is_active' => true,
                                'commission_rate' => $this->defaultCommissionRate($code, $staffName),
                            ],
                        );
                        $staffUser->markEmailAsVerified();
                        $staffUser->stores()->syncWithoutDetaching([
                            $store->id => ['tenant_id' => $tenant->id],
                        ]);
                        $staffUsers[Str::lower($staffName)] = $staffUser;
                        $staffPinAccounts[] = [
                            'name' => $staffName,
                            'email' => $email,
                            'password' => 'password',
                            'pin' => $staffPin,
                            'manager_pin' => '—',
                            'plan' => $tenantData['plan']->name,
                        ];
                    }
                    array_push($pinAccounts, ...$staffPinAccounts);

                    foreach ($cashierNames as $cashierName) {
                        $key = Str::lower($cashierName);
                        if (! isset($staffUsers[$key])) {
                            $staffUsers[$key] = $staffUsers[Str::lower($representativeCashierName)];
                        }
                    }

                    if (count($cashierNames) > count($selectedCashierNames)) {
                        $this->command?->warn(
                            "Tenant {$code} exceeds its cashier-account slots; historical cashier sales are attributed to {$representativeCashierName}."
                        );
                    }

                    $retainedUserIds = collect($staffUsers)->pluck('id')->unique()->all();
                    $managedEmailPrefix = 'staff.'.Str::slug($tenant->slug).'.';
                    $obsoleteUsers = User::query()
                        ->where('email', 'like', $managedEmailPrefix.'%@capos.test')
                        ->whereNotIn('id', $retainedUserIds)
                        ->get();
                    foreach ($obsoleteUsers as $obsoleteUser) {
                        $representative = $representativeCashierName
                            ? $staffUsers[Str::lower($representativeCashierName)]
                            : null;
                        if ($representative) {
                            Sale::query()->where('cashier_id', $obsoleteUser->id)
                                ->update(['cashier_id' => $representative->id]);
                            Shift::query()->where('cashier_id', $obsoleteUser->id)
                                ->update(['cashier_id' => $representative->id]);
                        }
                        $obsoleteUser->delete();
                    }

                    $receiptByKey = [];
                    $linesByReceipt = [];
                    foreach ($tenantItems as $line) {
                        $receiptNo = $this->requiredString($line, 'receipt_no');
                        $linesByReceipt[$receiptNo][] = $line;
                    }

                    $shiftGroups = [];
                    foreach ($tenantReceipts as $receipt) {
                        $receiptNo = $this->requiredString($receipt, 'receipt_no');
                        $soldAt = $this->excelDate($this->value($receipt, 'sold_at'));
                        if (! $soldAt) {
                            throw new RuntimeException("Receipt {$receiptNo} has no valid sold_at timestamp.");
                        }
                        $cashierName = $this->requiredString($receipt, 'cashier_name');
                        $cashier = $staffUsers[Str::lower($cashierName)] ?? null;
                        if (! $cashier) {
                            throw new RuntimeException("No cashier account was created for '{$cashierName}'.");
                        }

                        $businessDate = $soldAt->toDateString();
                        $businessDaysByDate[$businessDate] ??= $this->businessDayForDate($store, $businessDate, [
                            'store_id' => $store->id,
                            'z_reading_number' => (int) BusinessDay::query()->whereNotNull('z_reading_number')->max('z_reading_number') + 1,
                            'status' => 'closed',
                            'opened_by' => $admin->id,
                            'opened_at' => $soldAt->copy()->startOfDay(),
                            'closed_by' => $admin->id,
                            'closed_at' => $soldAt->copy()->endOfDay(),
                        ]);
                        $shiftKey = $businessDate.'|'.Str::lower($cashierName);
                        $method = $this->paymentMethod($this->requiredString($receipt, 'payment_method'));
                        $grandTotal = round(
                            $this->requiredNumber($receipt, 'subtotal_php')
                                - $this->requiredNumber($receipt, 'discount_php'),
                            2,
                        );
                        if ($grandTotal < 0) {
                            throw new RuntimeException("Receipt {$receiptNo} has a negative total after discount.");
                        }

                        $shiftGroups[$shiftKey] ??= [
                            'cashier' => $cashier,
                            'opened_at' => $soldAt->copy()->startOfDay(),
                            'closed_at' => $soldAt,
                            'cash_sales' => 0.0,
                            'non_cash_sales' => 0.0,
                        ];
                        if ($soldAt->greaterThan($shiftGroups[$shiftKey]['closed_at'])) {
                            $shiftGroups[$shiftKey]['closed_at'] = $soldAt;
                        }
                        if ($method === 'cash') {
                            $shiftGroups[$shiftKey]['cash_sales'] += $grandTotal;
                        } else {
                            $shiftGroups[$shiftKey]['non_cash_sales'] += $grandTotal;
                        }
                        $receiptByKey[$receiptNo] = [
                            'row' => $receipt,
                            'sold_at' => $soldAt,
                            'cashier' => $cashier,
                            'method' => $method,
                            'grand_total' => $grandTotal,
                            'shift_key' => $shiftKey,
                        ];
                        if (strcasecmp((string) $this->value($receipt, 'sync_status'), 'Offline-Queued') === 0) {
                            $offlineQueued++;
                        }
                    }

                    $shiftByKey = [];
                    foreach ($shiftGroups as $shiftKey => $group) {
                        $uuid = $this->deterministicUuid("shift:{$code}:{$shiftKey}");
                        $expectedCash = round($group['cash_sales'], 2);
                        $shift = Shift::firstOrCreate(
                            ['uuid' => $uuid],
                            [
                                'device_name' => 'Imported historical dataset',
                                'store_id' => $store->id,
                                'cashier_id' => $group['cashier']->id,
                                'business_day_id' => $businessDaysByDate[explode('|', $shiftKey, 2)[0]]->id,
                                'opened_at' => $group['opened_at'],
                                'closed_at' => $group['closed_at'],
                                'opening_cash' => 0,
                                'total_cash_sales' => $expectedCash,
                                'total_ewallet_sales' => round($group['non_cash_sales'], 2),
                                'total_cash_in' => 0,
                                'total_cash_out' => 0,
                                'expected_cash' => $expectedCash,
                                'actual_cash' => $expectedCash,
                                'short_over' => 0,
                                'status' => 'closed',
                                'notes' => 'Imported historical receipts; non-cash totals include card payments.',
                            ],
                        );
                        if ($shift->store_id === null) {
                            $shift->update(['store_id' => $store->id]);
                        }
                        $shiftByKey[$shiftKey] = $shift;
                    }

                    $tenantProductMap = $productByTenantAndSku[$code] ?? [];
                    $lineSequence = [];
                    $dailyOrderSequences = [];
                    foreach ($receiptByKey as $receiptNo => $receiptData) {
                        $receipt = $receiptData['row'];
                        $receiptLines = $linesByReceipt[$receiptNo] ?? [];
                        if ($receiptLines === []) {
                            throw new RuntimeException("Receipt {$receiptNo} has no sale-line records.");
                        }

                        $saleUuid = $this->deterministicUuid("sale:{$code}:{$receiptNo}");
                        $businessDay = $businessDaysByDate[$receiptData['sold_at']->toDateString()];
                        $dailyOrderSequences[$businessDay->id] = ($dailyOrderSequences[$businessDay->id] ?? 0) + 1;
                        $totalCost = 0.0;
                        foreach ($receiptLines as $line) {
                            $totalCost += $this->requiredNumber($line, 'qty')
                                * $this->requiredNumber($line, 'unit_cost_php');
                        }
                        $sale = Sale::firstOrCreate(
                            ['uuid' => $saleUuid],
                            [
                                'shift_id' => $shiftByKey[$receiptData['shift_key']]->id,
                                'store_id' => $store->id,
                                'business_day_id' => $businessDay->id,
                                'cashier_id' => $receiptData['cashier']->id,
                                'order_number' => $receiptNo,
                                'daily_order_no' => $dailyOrderSequences[$businessDay->id],
                                'subtotal' => $this->requiredNumber($receipt, 'subtotal_php'),
                                'discount_amount' => $this->requiredNumber($receipt, 'discount_php'),
                                'grand_total' => $receiptData['grand_total'],
                                'total_cost' => round($totalCost, 2),
                                'status' => 'completed',
                                'sold_at' => $receiptData['sold_at'],
                                'order_type' => $this->nullableString($this->value($receipt, 'order_type')),
                                'table_label' => $this->nullableString($this->value($receipt, 'table_or_tab')),
                            ],
                        );
                        if ($sale->store_id === null) {
                            $sale->update(['store_id' => $store->id]);
                        }

                        foreach ($receiptLines as $line) {
                            $sku = $this->requiredString($line, 'sku');
                            $product = $tenantProductMap[$sku] ?? null;
                            if (! $product) {
                                throw new RuntimeException("Sale line for receipt {$receiptNo} references unknown SKU '{$sku}'.");
                            }
                            $quantity = $this->requiredNumber($line, 'qty');
                            $unitCost = $this->requiredNumber($line, 'unit_cost_php');
                            $unitPrice = $this->requiredNumber($line, 'unit_price_php');
                            $lineTotal = $this->nullableNumber($this->value($line, 'line_total_php'))
                                ?? round($quantity * $unitPrice, 2);
                            $sequence = ($lineSequence[$receiptNo] ?? 0) + 1;
                            $lineSequence[$receiptNo] = $sequence;
                            $assignedStaffName = $this->nullableString($this->value($line, 'assigned_staff'));
                            $assignedStaff = $assignedStaffName
                                ? ($staffUsers[Str::lower($assignedStaffName)] ?? null)
                                : null;

                            $commissionAmount = $assignedStaff
                                ? round($lineTotal * (float) $assignedStaff->commission_rate / 100, 2)
                                : 0;

                            SaleItem::updateOrCreate(
                                ['uuid' => $this->deterministicUuid("sale-item:{$saleUuid}:{$sequence}")],
                                [
                                    'sale_id' => $sale->id,
                                    'product_id' => $product->id,
                                    'product_name' => $this->requiredString($line, 'product_name'),
                                    'quantity' => $quantity,
                                    'unit_cost' => $unitCost,
                                    'unit_price' => $unitPrice,
                                    'line_total' => $lineTotal,
                                    'assigned_staff_id' => $assignedStaff?->id,
                                    'service_status' => $this->nullableString($this->value($receipt, 'service_status')),
                                    'item_note' => $this->nullableString($this->value($line, 'item_note')),
                                    'batch_number' => $this->nullableString($this->value($line, 'batch_number')),
                                    'commission_amount' => $commissionAmount,
                                ],
                            );
                        }

                        Payment::firstOrCreate(
                            ['uuid' => $this->deterministicUuid("payment:{$saleUuid}")],
                            [
                                'sale_id' => $sale->id,
                                'method' => $receiptData['method'],
                                'amount' => $receiptData['grand_total'],
                                'amount_tendered' => $receiptData['method'] === 'cash' ? $receiptData['grand_total'] : null,
                                'change_amount' => 0,
                                'paid_at' => $receiptData['sold_at'],
                            ],
                        );
                    }

                    $cumulativeGrandTotal = 0.0;
                    $closedBusinessDays = collect($businessDaysByDate)->filter(
                        fn (BusinessDay $day): bool => $day->status === 'closed' && $day->z_reading_number !== null,
                    )->sortBy('z_reading_number');
                    foreach ($closedBusinessDays as $businessDay) {
                        $totals = app(BusinessDayReadingService::class)->businessDayTotals($businessDay);
                        $cumulativeGrandTotal += $totals['net_sales'];
                        $businessDay->forceFill([
                            ...collect($totals)->except(['open_shifts_count', 'daily_order_count'])->all(),
                            'cumulative_grand_total' => round($cumulativeGrandTotal, 2),
                        ])->save();
                    }

                    $this->command?->line(
                        "Imported {$tenantData['store_name']} ({$tenantData['plan']->name}); admin: {$tenantData['admin_email']}."
                    );
                });
            }

            return [
                'tenants' => count($tenantByCode),
                'products' => count($products),
                'receipts' => count($receipts),
                'items' => count($items),
                'offline_queued' => $offlineQueued,
                'admins' => $adminEmails,
                'pin_accounts' => $pinAccounts,
            ];
        });

        $this->command?->info(sprintf(
            'Dataset import complete: %d tenants, %d products, %d receipts, %d sale lines. %d Offline-Queued source receipt(s) were imported as historical sales, not sync jobs.',
            $stats['tenants'],
            $stats['products'],
            $stats['receipts'],
            $stats['items'],
            $stats['offline_queued'],
        ));
        $this->command?->table(
            ['Name', 'Email', 'Password', 'POS PIN', 'Manager PIN', 'Plan'],
            $stats['pin_accounts'],
        );
    }

    private function posPinAttributes(string $pin): array
    {
        return app(PosPinService::class)->pinAttributesFor($pin);
    }

    private function businessDayForDate(Store $store, string $date, array $attributes): BusinessDay
    {
        return BusinessDay::query()
            ->where('store_id', $store->id)
            ->whereDate('business_date', $date)
            ->first()
            ?? BusinessDay::create(['business_date' => $date, ...$attributes]);
    }

    /**
     * @param  array{archetype: string, plan: Plan}  $tenantData
     * @return list<string>
     */
    private function enabledModulesForTenant(array $tenantData, string $tenantCode): array
    {
        $modules = StoreArchetypes::modulesForPreset($tenantData['archetype']);
        if ($tenantCode === 'TEN-02' && $tenantData['archetype'] === 'cafe') {
            if (! in_array('loyalty', StoreArchetypes::availableModulesForPlan($tenantData['plan']), true)) {
                throw new RuntimeException('TEN-02 requires a Standard or Premium plan to seed Cafe Loyalty.');
            }
            $modules[] = 'loyalty';
        }

        return $modules;
    }

    private function readWorkbook(string $path): array
    {
        $archive = new ZipArchive;
        if ($archive->open($path) !== true) {
            throw new RuntimeException("Unable to open dataset workbook: {$path}");
        }

        try {
            $sharedStrings = [];
            if ($archive->locateName('xl/sharedStrings.xml') !== false) {
                $stringsXml = $this->readXml($archive, 'xl/sharedStrings.xml');
                $stringsXml->registerXPathNamespace('x', self::MAIN_NAMESPACE);
                foreach ($stringsXml->xpath('//x:si') ?: [] as $stringItem) {
                    $stringItem->registerXPathNamespace('x', self::MAIN_NAMESPACE);
                    $parts = [];
                    foreach ($stringItem->xpath('.//x:t') ?: [] as $text) {
                        $parts[] = (string) $text;
                    }
                    $sharedStrings[] = implode('', $parts);
                }
            }

            $workbook = $this->readXml($archive, 'xl/workbook.xml');
            $workbook->registerXPathNamespace('x', self::MAIN_NAMESPACE);
            $workbook->registerXPathNamespace('r', self::RELATIONSHIP_NAMESPACE);
            $relationships = $this->readXml($archive, 'xl/_rels/workbook.xml.rels');
            $relationships->registerXPathNamespace('p', self::PACKAGE_NAMESPACE);
            $targets = [];
            foreach ($relationships->xpath('//p:Relationship') ?: [] as $relationship) {
                $targets[(string) $relationship['Id']] = (string) $relationship['Target'];
            }

            $sheets = [];
            foreach ($workbook->xpath('//x:sheets/x:sheet') ?: [] as $sheet) {
                $relationshipId = (string) $sheet->attributes(self::RELATIONSHIP_NAMESPACE)['id'];
                $target = $targets[$relationshipId] ?? null;
                if (! $target) {
                    throw new RuntimeException("Workbook sheet '{$sheet['name']}' has no worksheet relationship.");
                }

                $entry = ltrim($target, '/');
                if (! str_starts_with($entry, 'xl/')) {
                    $entry = 'xl/'.$entry;
                }
                $worksheet = $this->readXml($archive, $entry);
                $worksheet->registerXPathNamespace('x', self::MAIN_NAMESPACE);
                $rows = [];
                foreach ($worksheet->xpath('//x:sheetData/x:row') ?: [] as $row) {
                    $row->registerXPathNamespace('x', self::MAIN_NAMESPACE);
                    $cells = [];
                    foreach ($row->xpath('./x:c') ?: [] as $cell) {
                        $cell->registerXPathNamespace('x', self::MAIN_NAMESPACE);
                        preg_match('/^([A-Z]+)/', (string) $cell['r'], $match);
                        if (! isset($match[1])) {
                            throw new RuntimeException("Invalid cell reference in worksheet '{$sheet['name']}'.");
                        }
                        $column = $this->columnIndex($match[1]);
                        $type = (string) $cell['t'];
                        $valueNodes = $cell->xpath('./x:v');
                        $value = isset($valueNodes[0]) ? (string) $valueNodes[0] : null;

                        if ($type === 's' && $value !== null) {
                            $value = $sharedStrings[(int) $value] ?? null;
                        } elseif ($type === 'inlineStr') {
                            $parts = [];
                            foreach ($cell->xpath('.//x:t') ?: [] as $text) {
                                $parts[] = (string) $text;
                            }
                            $value = implode('', $parts);
                        }

                        $cells[$column] = $value === '' ? null : $value;
                    }
                    $rows[] = $cells;
                }

                $sheets[(string) $sheet['name']] = $rows;
            }

            return $sheets;
        } finally {
            $archive->close();
        }
    }

    private function readXml(ZipArchive $archive, string $entry): SimpleXMLElement
    {
        $contents = $archive->getFromName($entry);
        if ($contents === false) {
            throw new RuntimeException("Dataset workbook is missing '{$entry}'.");
        }

        $previousErrorMode = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($contents);
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrorMode);
        if (! $xml) {
            throw new RuntimeException("Unable to parse '{$entry}' in the dataset workbook.");
        }

        return $xml;
    }

    private function tableRows(array $sheets, string $sheetName, string $keyHeader): array
    {
        if (! isset($sheets[$sheetName])) {
            throw new RuntimeException("Dataset workbook is missing the '{$sheetName}' sheet.");
        }

        $headerIndex = null;
        $keyColumn = null;
        foreach ($sheets[$sheetName] as $index => $row) {
            foreach ($row as $column => $value) {
                if (strcasecmp(trim((string) $value), $keyHeader) === 0) {
                    $headerIndex = $index;
                    $keyColumn = $column;
                    break 2;
                }
            }
        }
        if ($headerIndex === null || $keyColumn === null) {
            throw new RuntimeException("The '{$sheetName}' sheet has no '{$keyHeader}' table header.");
        }

        $headers = [];
        foreach ($sheets[$sheetName][$headerIndex] as $column => $value) {
            $header = trim((string) $value);
            if ($header !== '') {
                $headers[$column] = $header;
            }
        }

        $records = [];
        for ($index = $headerIndex + 1; $index < count($sheets[$sheetName]); $index++) {
            $row = $sheets[$sheetName][$index];
            $key = trim((string) ($row[$keyColumn] ?? ''));
            if ($key === '' || strcasecmp($key, 'TOTAL') === 0) {
                break;
            }

            $record = [];
            foreach ($headers as $column => $header) {
                $record[$header] = $row[$column] ?? null;
            }
            $records[] = $record;
        }

        return $records;
    }

    private function validateDataset(array $tenants, array $products, array $receipts, array $items): void
    {
        foreach ([
            'tenants' => [$tenants, 6],
            'products' => [$products, 103],
            'receipts' => [$receipts, 600],
            'sale lines' => [$items, 1489],
        ] as $label => [$rows, $expected]) {
            if (count($rows) !== $expected) {
                throw new RuntimeException("Expected {$expected} dataset {$label}; found ".count($rows).'.');
            }
        }

        $tenantCodes = array_map(fn (array $row): string => $this->requiredString($row, 'Tenant Code'), $tenants);
        if (count(array_unique($tenantCodes)) !== 6) {
            throw new RuntimeException('Dataset tenant codes must be unique.');
        }
    }

    private function columnIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }

        return $index - 1;
    }

    private function value(array $row, string $key): mixed
    {
        foreach ($row as $header => $value) {
            if (strcasecmp(trim((string) $header), $key) === 0) {
                return $value;
            }
        }

        return null;
    }

    private function requiredString(array $row, string $key): string
    {
        $value = $this->nullableString($this->value($row, $key));
        if ($value === null) {
            throw new RuntimeException("A required '{$key}' value is blank in the dataset.");
        }

        return $value;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function requiredNumber(array $row, string $key): float
    {
        $number = $this->nullableNumber($this->value($row, $key));
        if ($number === null) {
            throw new RuntimeException("A required numeric '{$key}' value is blank or invalid in the dataset.");
        }

        return $number;
    }

    private function nullableNumber(mixed $value): ?float
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        if (! is_numeric($value)) {
            throw new RuntimeException("Dataset value '{$value}' is not numeric.");
        }

        return (float) $value;
    }

    private function booleanValue(mixed $value): bool
    {
        return match (strtolower(trim((string) $value))) {
            '1', 'true', 'yes' => true,
            '0', 'false', 'no' => false,
            default => throw new RuntimeException("Dataset boolean value '{$value}' is invalid."),
        };
    }

    private function excelDate(mixed $value): ?Carbon
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        if (is_numeric($value)) {
            return Carbon::parse('1899-12-30 00:00:00', config('app.timezone'))
                ->addSeconds((int) round((float) $value * 86400));
        }

        return Carbon::parse((string) $value, config('app.timezone'));
    }

    private function paymentMethod(string $method): string
    {
        return match (strtolower(trim($method))) {
            'cash' => 'cash',
            'gcash' => 'gcash',
            'maya' => 'maya',
            'bank transfer', 'bank_transfer' => 'bank_transfer',
            'card' => 'card',
            default => throw new RuntimeException("Unsupported dataset payment method '{$method}'."),
        };
    }

    private function defaultCommissionRate(string $tenantCode, string $staffName): float
    {
        if ($tenantCode !== 'TEN-05') {
            return 0;
        }

        return Str::contains(Str::lower($staffName), ['stylist', 'tech', 'barber']) ? 15 : 10;
    }

    private function deterministicUuid(string $name): string
    {
        $namespace = hex2bin('6ba7b8119dad11d180b400c04fd430c8');
        $hash = sha1($namespace.$name);
        $uuid = substr($hash, 0, 32);
        $uuid[12] = '5';
        $uuid[16] = dechex((hexdec($uuid[16]) & 0x3) | 0x8);

        return substr($uuid, 0, 8).'-'
            .substr($uuid, 8, 4).'-'
            .substr($uuid, 12, 4).'-'
            .substr($uuid, 16, 4).'-'
            .substr($uuid, 20, 12);
    }
}
