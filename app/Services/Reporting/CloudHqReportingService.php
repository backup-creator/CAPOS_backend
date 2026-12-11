<?php

namespace App\Services\Reporting;

use App\Models\DrawerMovement;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\SaleRefundItem;
use App\Models\Store;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class CloudHqReportingService
{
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
            'ginansya' => $this->ginansya($storeIds, $from, $to),
            'low_stock' => $this->lowStock($tenantId, $storeIds),
        ];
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
        return Product::query()
            ->where('tenant_id', $tenantId)
            ->where('track_inventory', true)
            ->whereNotNull('reorder_level')
            ->whereColumn('stock_qty', '<=', 'reorder_level')
            ->orderBy('stock_qty')
            ->get(['id', 'name', 'sku', 'stock_qty', 'reorder_level'])
            ->toArray();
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
