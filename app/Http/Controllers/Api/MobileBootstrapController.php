<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessDay;
use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryLog;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BusinessDayReadingService;
use App\Services\EntitlementService;
use App\Services\LoyaltyService;
use App\Services\PosPinService;
use App\Services\SaaS\PlanEntitlementService;
use App\Services\StoreAccessService;
use App\Services\StoreInventoryService;
use App\Support\MobileApiPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobileBootstrapController extends Controller
{
    public function show(
        Request $request,
        EntitlementService $entitlements,
        PlanEntitlementService $plans,
        LoyaltyService $loyalty,
        PosPinService $pins,
        BusinessDayReadingService $readings,
        MobileApiPayload $payloads,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ): JsonResponse {
        $user = $request->user();
        $data = $request->validate([
            'store_uuid' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $tenant = Tenant::query()->findOrFail($user->tenant_id);
        $store = $storeAccess->resolve($user, $data['store_uuid'] ?? null);
        $stores = $payloads->authorizedStores($user, $storeAccess);
        $identity = $payloads->identity($user, $tenant, $entitlements, $plans, $storeAccess);
        $vatRegistered = (bool) ($identity['store_settings']['vat_registered'] ?? false);
        $identity['store_settings'] = [
            ...$identity['store_settings'],
            'store_uuid' => $store?->store_uuid,
            'tax_regime' => $vatRegistered ? 'VAT_REGISTERED' : 'NON_VAT',
        ];
        $availableModules = $identity['entitlements']['available_modules'];
        $hasLoyaltyEntitlement = in_array('loyalty', $availableModules, true);
        $loyaltyProgram = $hasLoyaltyEntitlement
            ? $loyalty->enabledProgramFor($tenant, $entitlements)
            : null;

        $products = Product::query()
            ->where('is_active', true)
            ->with([
                'variants' => fn ($query) => $query->where('is_active', true),
                'modifiers' => fn ($query) => $query->where('is_active', true),
            ])
            ->get([
                'id', 'category_id', 'name', 'sku', 'barcode', 'image_path', 'cost_price', 'selling_price',
                'wholesale_price', 'stock_qty', 'low_stock_threshold', 'reorder_level', 'unit_name', 'purchase_unit_name',
                'units_per_purchase', 'has_variants', 'track_inventory', 'notes', 'batch_number', 'expiry_date',
                'tax_category',
            ]);
        $products->each(fn (Product $product) => $product->setAttribute(
            'stock_qty',
            $inventory->stockFor($store, (int) $product->id),
        ));

        $activeBatchLogs = InventoryLog::query()
            ->whereIn('product_id', $products->pluck('id'))
            ->where('store_id', $store->id)
            ->where('type', 'stock_in')
            ->whereNotNull('batch_number')
            ->whereDate('expiry_date', '>=', today())
            ->orderBy('expiry_date')
            ->get(['product_id', 'batch_number', 'expiry_date', 'qty_change', 'qty_after'])
            ->groupBy('product_id');

        $currentBusinessDay = BusinessDay::query()
            ->where('store_id', $store->id)
            ->where('status', 'open')
            ->latest('opened_at')
            ->first();
        $currentShift = Shift::query()
            ->where('cashier_id', $user->id)
            ->where('store_id', $store->id)
            ->where('status', 'open')
            ->latest('opened_at')
            ->first();
        $latestZReading = $readings->latestZReading((int) $tenant->id, (int) $store->id);

        return response()->json([
            'tenant' => $identity['tenant'],
            'entitlements' => $identity['entitlements'],
            'permissions' => $identity['permissions'],
            'subscription' => $identity['subscription'],
            'store_settings' => $identity['store_settings'],
            'stores' => $stores,
            'receipt_settings' => $identity['receipt_settings'],
            'categories' => Category::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'slug', 'sort_order', 'color']),
            'products' => $products->map(function (Product $product) use ($activeBatchLogs, $tenant): array {
                $activeBatches = $activeBatchLogs->get($product->id, collect())
                    ->map(fn (InventoryLog $log): array => [
                        'batch_number' => $log->batch_number,
                        'expiry_date' => $log->expiry_date?->toDateString(),
                        'qty_change' => $log->qty_change,
                        'qty_after' => $log->qty_after,
                    ])
                    ->values();

                if ($activeBatches->isEmpty() && $product->batch_number
                    && (! $product->expiry_date || $product->expiry_date->isToday() || $product->expiry_date->isFuture())) {
                    $activeBatches->push([
                        'batch_number' => $product->batch_number,
                        'expiry_date' => $product->expiry_date?->toDateString(),
                        'qty_change' => null,
                        'qty_after' => $product->stock_qty,
                    ]);
                }

                $unit = strtolower((string) $product->unit_name);

                return [
                    ...$product->only([
                        'id', 'category_id', 'name', 'sku', 'barcode', 'image_path', 'cost_price',
                        'selling_price', 'wholesale_price', 'stock_qty', 'low_stock_threshold', 'reorder_level', 'unit_name',
                        'purchase_unit_name', 'units_per_purchase', 'has_variants', 'track_inventory',
                        'notes', 'batch_number', 'expiry_date', 'tax_category',
                    ]),
                    'allows_decimal_quantity' => $tenant->store_mode === 'weight_bulk'
                        || in_array($unit, ['kg', 'g', 'gram', 'grams', 'l', 'ml', 'liter', 'litre', 'm', 'meter', 'metre'], true),
                    'active_batches' => $activeBatches,
                    'variants' => $product->variants,
                    'modifiers' => $product->modifiers,
                ];
            })->values(),
            'staff' => User::query()
                ->where('is_active', true)
                ->where(fn ($query) => $query
                    ->where('role', 'tenant_admin')
                    ->orWhereHas('stores', fn ($storesQuery) => $storesQuery->whereKey($store->id)))
                ->orderBy('name')
                ->get(['id', 'name', 'role', 'commission_rate', 'pos_pin_hash', 'pos_pin_salt', 'pos_pin_offline_hash'])
                ->map(fn (User $staff): array => [
                    'id' => $staff->id,
                    'name' => $staff->name,
                    'role' => $staff->role,
                    'commission_rate' => $staff->commission_rate,
                    'offline_verifier' => $pins->offlineVerifier($staff),
                ])
                ->values(),
            'loyalty_program' => $loyaltyProgram?->only([
                'is_enabled', 'program_name', 'program_type', 'stamps_required', 'reward_type', 'reward_value',
                'spend_per_point', 'point_value_php', 'qualifying_category_ids',
            ]),
            'loyalty_customers' => $hasLoyaltyEntitlement
                ? Customer::query()->orderBy('name')->get([
                    'id', 'name', 'phone', 'stamps_balance', 'lifetime_stamps', 'points_balance', 'lifetime_points',
                ])
                : [],
            'business_day' => $currentBusinessDay
                ? $readings->readingPayload($currentBusinessDay, $readings->businessDayTotals($currentBusinessDay))
                : null,
            'current_shift' => $currentShift?->only([
                'uuid', 'business_day_id', 'opened_at', 'opening_cash', 'status',
            ]),
            'latest_z_reading' => $latestZReading ? array_intersect_key($latestZReading, array_flip([
                'business_date', 'z_reading_number', 'closed_at', 'cumulative_grand_total', 'net_sales',
            ])) : null,
            'synced_at' => now()->toIso8601String(),
        ]);
    }
}
