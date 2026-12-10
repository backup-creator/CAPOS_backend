<?php

namespace App\Http\Controllers;

use App\Models\InventoryLog;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Services\EntitlementService;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(EntitlementService $entitlements): Response
    {
        $user = request()->user();
        $tenant = Tenant::query()->findOrFail($user->tenant_id);
        $settings = StoreSetting::query()->first();
        $enabledModules = $settings?->enabled_modules ?? [$settings?->store_mode ?? 'retail'];
        $plan = $entitlements->planFor($tenant);
        $todaySales = Sale::whereDate('sold_at', today())->where('status', 'completed');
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
                ->where('stock_qty', '>', 0)
                ->whereBetween('expiry_date', [today(), $cutoff])
                ->get(['id', 'name', 'batch_number', 'expiry_date', 'stock_qty'])
                ->map(fn (Product $product): array => [
                    'product_name' => $product->name,
                    'batch_number' => $product->batch_number,
                    'expiry_date' => $product->expiry_date?->toDateString(),
                    'quantity' => $product->stock_qty,
                ]);
            $batchExpiries = InventoryLog::query()
                ->with('product:id,name')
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
        $recentMovements = InventoryLog::with('product');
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
                ->when($user->role === 'tenant_user', fn ($query) => $query->where('sales.cashier_id', $user->id))
                ->groupBy('sale_items.product_name')
                ->orderByDesc('quantity_sold')
                ->limit(5)
                ->get(),
            'lowStock' => Product::where('track_inventory', true)->whereColumn('stock_qty', '<=', 'low_stock_threshold')->orderBy('stock_qty')->limit(10)->get(),
            'recentMovements' => $recentMovements->latest()->limit(5)->get(),
            'reportsLevel' => $plan->reports_level,
            'canViewProfit' => $canViewProfit,
            'enabledModules' => $enabledModules,
            'expiringSoon' => $expiringSoon,
        ]);
    }
}
