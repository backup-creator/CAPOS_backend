<?php

namespace App\Services\Reporting;

use App\Models\DrawerMovement;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\SaleRefundItem;
use App\Models\Store;
use App\Models\Tenant;
use App\Services\StoreInventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class CloudHqReportingService
{
    public function __construct(private StoreInventoryService $inventory) {}

    public function summary(int $tenantId, ?string $storeUuid, ?string $from, ?string $to): array
    {
        $storeIds = $this->storeIds($tenantId, $storeUuid);

        $sales = Sale::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('store_id', $storeIds)
            ->when($from, fn ($query) => $query->whereDate('sold_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('sold_at', '<=', $to))
            ->get();

        $completed = $sales->where('status', 'completed');
        $voided = $sales->where('status', 'voided');
        $completedCentavos = (int) $completed->sum(
            fn (Sale $sale): int => $this->saleNetCentavos($sale),
        );
        $refundCentavos = (int) SaleRefund::query()
            ->whereIn('store_id', $storeIds)
            ->when($from, fn ($query) => $query->whereDate('created_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('created_at', '<=', $to))
            ->sum('total_refund_centavos');

        $drawers = DrawerMovement::query()
            ->whereIn('store_id', $storeIds)
            ->when($from, fn ($query) => $query->whereDate('created_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('created_at', '<=', $to))
            ->get();

        $payments = $completed->flatMap(fn (Sale $sale) => $sale->payments);
        $tenders = [
            'GCASH' => (int) $payments->where('method', 'gcash')->sum(
                fn ($payment): int => $this->paymentCentavos($payment),
            ),
            'MAYA' => (int) $payments->where('method', 'maya')->sum(
                fn ($payment): int => $this->paymentCentavos($payment),
            ),
            'bank_transfer' => (int) $payments->where('method', 'bank_transfer')->sum(
                fn ($payment): int => $this->paymentCentavos($payment),
            ),
            'LOYALTY_POINTS' => (int) $payments->where('method', 'loyalty')->sum(
                fn ($payment): int => $this->paymentCentavos($payment),
            ),
        ];

        $taxSummary = [
            'VAT_REGISTERED' => $this->taxBucket($completed, 'VAT_REGISTERED'),
            'NON_VAT' => $this->taxBucket($completed, 'NON_VAT'),
            'PERCENTAGE_TAX' => $this->taxBucket($completed, 'PERCENTAGE_TAX'),
        ];

        $drawerExpected = (int) $drawers->sum('amount_centavos');
        $analytics = $this->analytics($sales, $tenantId, $storeIds, $from, $to);

        return [
            'store_uuid' => $storeUuid,
            'completed_sales_centavos' => $completedCentavos,
            'refunds_centavos' => $refundCentavos,
            'net_sales_centavos' => $completedCentavos - $refundCentavos,
            'voided_sales_count' => $voided->count(),
            'voided_sales_total_cents' => (int) $voided->sum(
                fn (Sale $sale): int => $this->saleNetCentavos($sale),
            ),
            'physical_drawer' => [
                'expected_cash_cents' => $drawerExpected,
                'movements' => $drawers->groupBy('movement_type')
                    ->map(fn (Collection $rows): int => (int) $rows->sum('amount_centavos'))
                    ->all(),
            ],
            'non_cash_tenders' => $tenders,
            'tax_summary' => $taxSummary,
            'accountant_review_required' => $completed->contains(
                fn (Sale $sale): bool => $sale->tax_regime === 'PERCENTAGE_TAX',
            ),
            'analytics' => $analytics,
            'ginansya' => $this->ginansya($storeIds, $from, $to),
            'low_stock' => $this->lowStock($tenantId, $storeIds),
        ];
    }

    /**
     * @param  Collection<int, Tenant>  $workspaces
     * @return array<string, mixed>
     */
    public function portfolioAnalytics(Collection $workspaces, ?string $from, ?string $to): array
    {
        [$start, $end, $granularity] = $this->analyticsPeriod($from, $to);
        $tenantIds = $workspaces->modelKeys();
        $stores = DB::table('stores')
            ->whereIn('tenant_id', $tenantIds)
            ->get(['id', 'tenant_id', 'name']);
        $sales = DB::table('sales')
            ->whereIn('tenant_id', $tenantIds)
            ->whereIn('store_id', $stores->pluck('id'))
            ->whereBetween('sold_at', [$start->startOfDay(), $end->endOfDay()])
            ->get(['tenant_id', 'store_id', 'sold_at', 'status', 'net_centavos', 'grand_total']);
        $refunds = DB::table('sale_refunds')
            ->join('stores', 'stores.id', '=', 'sale_refunds.store_id')
            ->whereIn('stores.tenant_id', $tenantIds)
            ->whereBetween('sale_refunds.created_at', [$start->startOfDay(), $end->endOfDay()])
            ->get([
                'stores.tenant_id',
                'sale_refunds.created_at',
                'sale_refunds.total_refund_centavos',
            ]);

        $businesses = [];
        $trend = $this->emptyTrend($start, $end, $granularity);
        foreach ($workspaces as $workspace) {
            $businesses[$workspace->id] = [
                'tenant_id' => (int) $workspace->id,
                'name' => $workspace->name,
                'completed_sales_centavos' => 0,
                'refunds_centavos' => 0,
                'net_sales_centavos' => 0,
                'transactions' => 0,
            ];
        }

        foreach ($sales as $sale) {
            if ($sale->status !== 'completed') {
                continue;
            }

            $date = CarbonImmutable::parse($sale->sold_at);
            $bucket = $this->analyticsBucket($date, $granularity);
            $amount = $sale->net_centavos !== null
                ? (int) $sale->net_centavos
                : $this->decimalPesoToCentavos((string) $sale->grand_total);
            $tenantId = (int) $sale->tenant_id;
            if (! isset($businesses[$tenantId])) {
                continue;
            }

            $businesses[$tenantId]['completed_sales_centavos'] += $amount;
            $businesses[$tenantId]['net_sales_centavos'] += $amount;
            $businesses[$tenantId]['transactions']++;
            $trend[$bucket]['net_sales_centavos'] += $amount;
            $trend[$bucket]['transactions']++;
        }

        foreach ($refunds as $refund) {
            $tenantId = (int) $refund->tenant_id;
            if (! isset($businesses[$tenantId])) {
                continue;
            }

            $amount = (int) $refund->total_refund_centavos;
            $businesses[$tenantId]['refunds_centavos'] += $amount;
            $businesses[$tenantId]['net_sales_centavos'] -= $amount;
            $bucket = $this->analyticsBucket(
                CarbonImmutable::parse($refund->created_at),
                $granularity,
            );
            $trend[$bucket]['net_sales_centavos'] -= $amount;
        }

        return [
            'granularity' => $granularity,
            'trend' => array_values($trend),
            'businesses' => array_values($businesses),
        ];
    }

    /**
     * @param  Collection<int, Sale>  $sales
     * @param  list<int>  $storeIds
     * @return array<string, mixed>
     */
    private function analytics(
        Collection $sales,
        int $tenantId,
        array $storeIds,
        ?string $from,
        ?string $to,
    ): array {
        [$start, $end, $granularity] = $this->analyticsPeriod($from, $to);
        $trend = $this->emptyTrend($start, $end, $granularity);
        $stores = DB::table('stores')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $storeIds)
            ->orderBy('name')
            ->get(['id', 'store_uuid', 'name']);
        $storeStats = [];
        foreach ($stores as $store) {
            $storeStats[$store->id] = [
                'store_uuid' => $store->store_uuid,
                'store_name' => $store->name,
                'net_sales_centavos' => 0,
                'transactions' => 0,
            ];
        }

        foreach ($sales as $sale) {
            if ($sale->status !== 'completed'
                || $sale->sold_at->toDateString() < $start->toDateString()
                || $sale->sold_at->toDateString() > $end->toDateString()) {
                continue;
            }

            $amount = $this->saleNetCentavos($sale);
            $bucket = $this->analyticsBucket(
                CarbonImmutable::parse($sale->sold_at),
                $granularity,
            );
            $trend[$bucket]['net_sales_centavos'] += $amount;
            $trend[$bucket]['transactions']++;
            if (isset($storeStats[$sale->store_id])) {
                $storeStats[$sale->store_id]['net_sales_centavos'] += $amount;
                $storeStats[$sale->store_id]['transactions']++;
            }
        }

        $refunds = DB::table('sale_refunds')
            ->whereIn('store_id', $storeIds)
            ->whereBetween('created_at', [$start->startOfDay(), $end->endOfDay()])
            ->get(['store_id', 'created_at', 'total_refund_centavos']);
        foreach ($refunds as $refund) {
            $amount = (int) $refund->total_refund_centavos;
            $bucket = $this->analyticsBucket(
                CarbonImmutable::parse($refund->created_at),
                $granularity,
            );
            $trend[$bucket]['net_sales_centavos'] -= $amount;
            if (isset($storeStats[$refund->store_id])) {
                $storeStats[$refund->store_id]['net_sales_centavos'] -= $amount;
            }
        }

        return [
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'granularity' => $granularity,
            'trend' => array_values($trend),
            'stores' => array_values($storeStats),
        ];
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable, string}
     */
    private function analyticsPeriod(?string $from, ?string $to): array
    {
        $end = $to !== null
            ? CarbonImmutable::parse($to)->startOfDay()
            : CarbonImmutable::today();
        $start = $from !== null
            ? CarbonImmutable::parse($from)->startOfDay()
            : $end->subDays(29);
        if ($start->greaterThan($end)) {
            $end = $start;
        }

        $days = $start->diffInDays($end) + 1;
        $granularity = $days <= 90 ? 'day' : ($days <= 730 ? 'week' : 'month');

        return [$start, $end, $granularity];
    }

    /**
     * @return array<string, array{date: string, net_sales_centavos: int, transactions: int}>
     */
    private function emptyTrend(
        CarbonImmutable $start,
        CarbonImmutable $end,
        string $granularity,
    ): array {
        $cursor = match ($granularity) {
            'week' => $start->startOfWeek(),
            'month' => $start->startOfMonth(),
            default => $start,
        };
        $trend = [];
        while ($cursor->lessThanOrEqualTo($end)) {
            $date = $cursor->toDateString();
            $trend[$date] = [
                'date' => $date,
                'net_sales_centavos' => 0,
                'transactions' => 0,
            ];
            $cursor = match ($granularity) {
                'week' => $cursor->addWeek(),
                'month' => $cursor->addMonth(),
                default => $cursor->addDay(),
            };
        }

        return $trend;
    }

    private function analyticsBucket(CarbonImmutable $date, string $granularity): string
    {
        return match ($granularity) {
            'week' => $date->startOfWeek()->toDateString(),
            'month' => $date->startOfMonth()->toDateString(),
            default => $date->toDateString(),
        };
    }

    public function ginansya(array $storeIds, ?string $from, ?string $to): array
    {
        $lines = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->whereIn('sales.store_id', $storeIds)
            ->where('sales.status', 'completed')
            ->when($from, fn ($query) => $query->whereDate('sales.sold_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('sales.sold_at', '<=', $to))
            ->get([
                'sale_items.id',
                'sale_items.uuid',
                'sale_items.quantity',
                'sale_items.net_centavos',
                'sale_items.unit_cost_centavos',
            ]);

        $trackedRevenue = 0;
        $trackedCogs = 0;
        $uncostedRevenue = 0;
        $uncostedCount = 0;

        foreach ($lines as $line) {
            $refunded = (int) SaleRefundItem::query()
                ->where('sale_item_id', (string) ($line->uuid ?: $line->id))
                ->sum('refund_amount_centavos');
            $refundedQuantity = (float) SaleRefundItem::query()
                ->where('sale_item_id', (string) ($line->uuid ?: $line->id))
                ->sum('quantity');
            $netRevenue = max(0, (int) ($line->net_centavos ?? 0) - $refunded);

            if ($line->unit_cost_centavos === null) {
                $uncostedRevenue += $netRevenue;
                $uncostedCount++;

                continue;
            }

            $remainingQuantity = max(0, (float) $line->quantity - $refundedQuantity);
            $trackedRevenue += $netRevenue;
            $trackedCogs += (int) round($remainingQuantity * (int) $line->unit_cost_centavos);
        }

        return [
            'tracked_net_revenue_centavos' => $trackedRevenue,
            'tracked_cogs_centavos' => $trackedCogs,
            'estimated_profit_centavos' => $trackedRevenue - $trackedCogs,
            'uncosted_revenue_centavos' => $uncostedRevenue,
            'uncosted_line_count' => $uncostedCount,
        ];
    }

    public function lowStock(int $tenantId, array $storeIds): array
    {
        $products = Product::query()
            ->where('tenant_id', $tenantId)
            ->where('track_inventory', true)
            ->whereNotNull('reorder_level')
            ->get(['id', 'name', 'sku', 'reorder_level']);

        return Store::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $storeIds)
            ->orderBy('name')
            ->get(['id', 'tenant_id', 'store_uuid', 'name'])
            ->flatMap(function (Store $store) use ($products): Collection {
                $stockLevels = $this->inventory->stockLevelsFor($store);

                return $products
                    ->filter(fn (Product $product): bool => ($stockLevels[$product->id] ?? 0)
                        <= (float) $product->reorder_level)
                    ->map(fn (Product $product): array => [
                        'id' => $product->id,
                        'name' => $product->name,
                        'sku' => $product->sku,
                        'stock_qty' => $stockLevels[$product->id] ?? 0,
                        'reorder_level' => $product->reorder_level,
                        'store_uuid' => $store->store_uuid,
                        'store_name' => $store->name,
                    ]);
            })
            ->values()
            ->all();
    }

    private function storeIds(int $tenantId, ?string $storeUuid): array
    {
        $query = Store::query()->where('tenant_id', $tenantId);
        if ($storeUuid !== null) {
            $query->where('store_uuid', $storeUuid);
        }
        $stores = $query->pluck('id');
        if ($stores->isEmpty()) {
            throw new NotFoundHttpException('Store not found.');
        }

        return $stores->all();
    }

    private function saleNetCentavos(Sale $sale): int
    {
        if ($sale->net_centavos !== null) {
            return (int) $sale->net_centavos;
        }

        return $this->decimalPesoToCentavos((string) $sale->grand_total);
    }

    private function paymentCentavos($payment): int
    {
        if ($payment->applied_centavos !== null) {
            return (int) $payment->applied_centavos;
        }

        return $this->decimalPesoToCentavos((string) $payment->amount);
    }

    private function taxBucket(Collection $sales, string $regime): array
    {
        $rows = $sales->where('tax_regime', $regime);

        return [
            'taxable_sales_centavos' => (int) $rows->sum(
                fn (Sale $sale): int => $this->decimalPesoToCentavos((string) ($sale->taxable_sales_total ?? 0)),
            ),
            'vat_exempt_sales_centavos' => (int) $rows->sum(
                fn (Sale $sale): int => $this->decimalPesoToCentavos((string) ($sale->vat_exempt_sales_total ?? 0)),
            ),
            'zero_rated_sales_centavos' => (int) $rows->sum(
                fn (Sale $sale): int => $this->decimalPesoToCentavos((string) ($sale->zero_rated_sales_total ?? 0)),
            ),
            'vat_amount_centavos' => (int) $rows->sum(
                fn (Sale $sale): int => $this->decimalPesoToCentavos((string) ($sale->vat_amount ?? 0)),
            ),
            'senior_pwd_discount_centavos' => (int) $rows->sum(
                fn (Sale $sale): int => $this->decimalPesoToCentavos((string) ($sale->senior_pwd_discount_amount ?? 0)),
            ),
        ];
    }

    private function decimalPesoToCentavos(string $amount): int
    {
        $negative = str_starts_with($amount, '-');
        $unsigned = ltrim($amount, '-');
        [$pesos, $centavos] = array_pad(explode('.', $unsigned, 2), 2, '0');
        $centavos = str_pad(substr($centavos, 0, 2), 2, '0');
        $result = ((int) $pesos * 100) + (int) $centavos;

        return $negative ? -$result : $result;
    }
}
