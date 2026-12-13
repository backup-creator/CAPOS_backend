<?php

namespace App\Http\Controllers;

use App\Models\InventoryLog;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Services\EntitlementService;
use App\Services\StoreAccessService;
use App\Services\StoreInventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        EntitlementService $entitlements,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ): Response {
        $user = $request->user();
        $tenant = Tenant::query()->findOrFail($user->tenant_id);
        $filters = $request->validate([
            'store_uuid' => ['nullable', 'uuid', Rule::exists('stores', 'store_uuid')->where('tenant_id', $user->tenant_id)],
        ]);
        $stores = $storeAccess->storesFor($user)->orderBy('name')->get(['store_uuid', 'name']);
        $storeUuid = $filters['store_uuid'] ?? $storeAccess->selectedStoreUuid($user);
        if ($storeUuid === null && $stores->count() > 1) {
            return Inertia::render('pos/StoreSelection', [
                'stores' => $stores,
                'destination' => '/dashboard',
                'title' => 'Select a store for the dashboard',
            ]);
        }
        $store = $storeAccess->resolve($user, $storeUuid);
        $stockLevels = $inventory->stockLevelsFor($store);
        $settings = StoreSetting::query()->where('tenant_id', $tenant->id)->first();
        $enabledModules = $settings?->enabled_modules ?? [$settings?->store_mode ?? 'retail'];
        $plan = $entitlements->planFor($tenant);
        $todaySales = Sale::whereDate('sold_at', today())
            ->where('store_id', $store->id)
            ->where('status', 'completed');
        if ($user->role === 'tenant_user') {
            $todaySales->where('cashier_id', $user->id);
        }
        $sales = (clone $todaySales)->with('payments')->get();
        $payments = $sales->flatMap->payments;
        $metrics = [
            'gross_sales' => (float) $sales->sum('grand_total'),
            'cash_sales' => (float) $payments->where('method', 'cash')->sum('amount'),
            'ewallet_sales' => (float) $payments->whereIn('method', ['gcash', 'maya', 'bank_transfer'])->sum('amount'),
            'transaction_count' => $sales->count(),
        ];
        $canViewProfit = $user->role === 'tenant_admin' && $plan->reports_level === 'full';
        if ($canViewProfit) {
            $metrics['net_profit'] = (float) $sales->sum(
                fn (Sale $sale): float => (float) $sale->grand_total - (float) $sale->total_cost,
            );
        }
        $expiringSoon = collect();
        if (in_array('specialty_expiry', $enabledModules, true)) {
            $cutoff = today()->addDays(30);
            $productExpiries = Product::query()
                ->where('tenant_id', $tenant->id)
                ->whereBetween('expiry_date', [today(), $cutoff])
                ->get(['id', 'name', 'batch_number', 'expiry_date', 'stock_qty'])
                ->map(function (Product $product) use ($stockLevels): ?array {
                    $quantity = $stockLevels[(int) $product->id] ?? 0;
                    if ($quantity <= 0) {
                        return null;
                    }

                    return [
                        'product_name' => $product->name,
                        'batch_number' => $product->batch_number,
                        'expiry_date' => $product->expiry_date?->toDateString(),
                        'quantity' => $quantity,
                    ];
                })
                ->filter();
            $batchExpiries = InventoryLog::query()
                ->with('product:id,name')
                ->where('store_id', $store->id)
                ->where('type', 'stock_in')
                ->whereNotNull('expiry_date')
                ->whereBetween('expiry_date', [today(), $cutoff])
                ->orderBy('expiry_date')
                ->limit(20)
                ->get(['id', 'product_id', 'batch_number', 'expiry_date', 'qty_change'])
                ->map(fn (InventoryLog $batch): array => [
                    'product_name' => $batch->product?->name ?? 'Archived product',
                    'batch_number' => $batch->batch_number,
                    'expiry_date' => $batch->expiry_date?->toDateString(),
                    'quantity' => $batch->qty_change,
                ]);
            $expiringSoon = $productExpiries->merge($batchExpiries)
                ->sortBy('expiry_date')
                ->take(10)
                ->values();
        }

        $activeShift = Shift::with('cashier')->where('status', 'open');
        $activeShift->where('store_id', $store->id);
        $recentMovements = InventoryLog::with('product')->where('store_id', $store->id);
        if ($user->role === 'tenant_user') {
            $activeShift->where('cashier_id', $user->id);
            $recentMovements->where('user_id', $user->id);
        }

        return Inertia::render('Dashboard', [
            'metrics' => $metrics,
            'activeShift' => $activeShift->latest('opened_at')->first(),
            'topProducts' => DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->select('sale_items.product_name', DB::raw('SUM(sale_items.quantity) as quantity_sold'), DB::raw('SUM(sale_items.line_total) as sales_total'))
                ->where('sales.status', 'completed')
                ->whereDate('sales.sold_at', today())
                ->where('sales.tenant_id', $tenant->id)
                ->where('sales.store_id', $store->id)
                ->when($user->role === 'tenant_user', fn ($query) => $query->where('sales.cashier_id', $user->id))
                ->groupBy('sale_items.product_name')
                ->orderByDesc('quantity_sold')
                ->limit(5)
                ->get(),
            'lowStock' => Product::query()
                ->where('tenant_id', $tenant->id)
                ->where('track_inventory', true)
                ->orderBy('name')
                ->get()
                ->map(function (Product $product) use ($stockLevels): Product {
                    $product->setAttribute('stock_qty', $stockLevels[(int) $product->id] ?? 0);

                    return $product;
                })
                ->filter(fn (Product $product): bool => (float) $product->stock_qty <= (float) $product->low_stock_threshold)
                ->sortBy('stock_qty')
                ->take(10)
                ->values(),
            'recentMovements' => $recentMovements->latest()->limit(5)->get(),
            'reportsLevel' => $plan->reports_level,
            'canViewProfit' => $canViewProfit,
            'enabledModules' => $enabledModules,
            'expiringSoon' => $expiringSoon,
            'stores' => $stores,
            'selectedStoreUuid' => $store->store_uuid,
        ]);
    }
}
