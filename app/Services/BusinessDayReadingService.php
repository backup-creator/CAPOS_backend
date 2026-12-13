<?php

namespace App\Services;

use App\Models\BusinessDay;
use App\Models\PosCartVoidLog;
use App\Models\Sale;
use App\Models\Shift;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class BusinessDayReadingService
{
    public function businessDayTotals(BusinessDay $businessDay): array
    {
        $sales = $businessDay->sales()->with('payments')->get();
        $completed = $sales->where('status', 'completed');
        $payments = $completed->flatMap->payments;
        $shifts = $businessDay->shifts;
        $cashIn = (float) DB::table('cash_movements')
            ->whereIn('shift_id', $shifts->pluck('id'))
            ->where('type', 'in')
            ->sum('amount');
        $cashOut = (float) DB::table('cash_movements')
            ->whereIn('shift_id', $shifts->pluck('id'))
            ->where('type', 'out')
            ->sum('amount');
        $cashTotal = (float) $payments->where('method', 'cash')->sum('amount');
        $openingFloat = (float) $shifts->sum('opening_cash');
        $expectedCash = $openingFloat + $cashTotal + $cashIn - $cashOut;
        $actualCash = (float) $shifts->where('status', 'closed')->sum('actual_cash');
        $sortedReceipts = $completed->sortBy(fn (Sale $sale): array => [
            $sale->daily_order_no ?? PHP_INT_MAX,
            $sale->sold_at?->getTimestamp() ?? 0,
            $sale->id,
        ]);
        $manualDiscounts = $completed->sum(
            fn (Sale $sale): float => max(0, (float) $sale->discount_amount - (float) $sale->loyalty_discount_php),
        );
        $cartVoids = PosCartVoidLog::query()->where('business_day_id', $businessDay->id);

        return [
            'opening_float_total' => round($openingFloat, 2),
            'gross_sales' => round((float) $sales->sum('subtotal'), 2),
            'discounts_total' => round((float) $manualDiscounts, 2),
            'loyalty_discounts_total' => round((float) $completed->sum('loyalty_discount_php'), 2),
            'net_sales' => round((float) $completed->sum('grand_total'), 2),
            'voided_sales_total' => round((float) $sales->where('status', 'voided')->sum('grand_total'), 2),
            'cash_total' => round($cashTotal, 2),
            'gcash_total' => round((float) $payments->where('method', 'gcash')->sum('amount'), 2),
            'maya_total' => round((float) $payments->where('method', 'maya')->sum('amount'), 2),
            'expected_cash_total' => round($expectedCash, 2),
            'actual_cash_total' => round($actualCash, 2),
            'cash_variance_total' => round($actualCash - $expectedCash, 2),
            'transactions_count' => $completed->count(),
            'voided_count' => $sales->where('status', 'voided')->count(),
            'cart_void_count' => (clone $cartVoids)->count(),
            'cart_void_total' => round((float) (clone $cartVoids)->sum('amount_voided'), 2),
            'taxable_sales_total' => round((float) $completed->sum('taxable_sales_total'), 2),
            'vat_amount_total' => round((float) $completed->sum('vat_amount'), 2),
            'vat_exempt_sales_total' => round((float) $completed->sum('vat_exempt_sales_total'), 2),
            'zero_rated_sales_total' => round((float) $completed->sum('zero_rated_sales_total'), 2),
            'senior_pwd_discount_total' => round((float) $completed->sum('senior_pwd_discount_amount'), 2),
            'first_receipt_no' => $sortedReceipts->first()?->order_number,
            'last_receipt_no' => $sortedReceipts->last()?->order_number,
            'open_shifts_count' => $shifts->where('status', 'open')->count(),
            'daily_order_count' => $sales->whereNotNull('daily_order_no')->count(),
        ];
    }

    public function shiftTotals(Shift $shift): array
    {
        $sales = $shift->sales()->with('payments')->get();
        $completed = $sales->where('status', 'completed');
        $payments = $completed->flatMap->payments;
        $cash = (float) $payments->where('method', 'cash')->sum('amount');
        $cashIn = (float) $shift->cashMovements()->where('type', 'in')->sum('amount');
        $cashOut = (float) $shift->cashMovements()->where('type', 'out')->sum('amount');
        $expected = (float) $shift->opening_cash + $cash + $cashIn - $cashOut;
        $cartVoids = PosCartVoidLog::query()->where('shift_id', $shift->id);

        return [
            'opening_float' => (float) $shift->opening_cash,
            'gross_sales' => round((float) $sales->sum('subtotal'), 2),
            'cash_sales' => round($cash, 2),
            'gcash_sales' => round((float) $payments->where('method', 'gcash')->sum('amount'), 2),
            'maya_sales' => round((float) $payments->where('method', 'maya')->sum('amount'), 2),
            'other_digital_sales' => round((float) $payments->whereIn('method', ['bank_transfer'])->sum('amount'), 2),
            'discounts' => round((float) $completed->sum(
                fn (Sale $sale): float => max(0, (float) $sale->discount_amount - (float) $sale->loyalty_discount_php),
            ), 2),
            'loyalty_discounts' => round((float) $completed->sum('loyalty_discount_php'), 2),
            'net_sales' => round((float) $completed->sum('grand_total'), 2),
            'transactions_count' => $completed->count(),
            'voided_count' => $sales->where('status', 'voided')->count(),
            'voided_sales_total' => round((float) $sales->where('status', 'voided')->sum('grand_total'), 2),
            'cart_void_count' => (clone $cartVoids)->count(),
            'cart_void_total' => round((float) (clone $cartVoids)->sum('amount_voided'), 2),
            'taxable_sales_total' => round((float) $completed->sum('taxable_sales_total'), 2),
            'vat_amount_total' => round((float) $completed->sum('vat_amount'), 2),
            'vat_exempt_sales_total' => round((float) $completed->sum('vat_exempt_sales_total'), 2),
            'zero_rated_sales_total' => round((float) $completed->sum('zero_rated_sales_total'), 2),
            'senior_pwd_discount_total' => round((float) $completed->sum('senior_pwd_discount_amount'), 2),
            'expected_cash' => round($expected, 2),
            'actual_cash' => $shift->actual_cash === null ? null : (float) $shift->actual_cash,
            'variance' => $shift->actual_cash === null ? null : round((float) $shift->actual_cash - $expected, 2),
        ];
    }

    public function snapshot(BusinessDay $businessDay): array
    {
        $businessDay->load('shifts');
        $totals = $this->businessDayTotals($businessDay);
        $tenantId = (int) $businessDay->tenant_id;
        $storeId = (int) $businessDay->store_id;
        $businessDate = $businessDay->business_date->toDateString();
        $previousBusinessDay = BusinessDay::query()
            ->where('tenant_id', $tenantId)
            ->where('store_id', $storeId)
            ->where('status', 'closed')
            ->whereNotNull('z_reading_number')
            ->whereDate('business_date', '<', $businessDate)
            ->orderByDesc('z_reading_number')
            ->first(['z_reading_number', 'cumulative_grand_total']);
        $previousArchivedReading = $this->archivedZReadings($tenantId, $storeId)
            ->first(fn (array $reading): bool => substr((string) $reading['business_date'], 0, 10) < $businessDate);
        $previousCumulative = (float) ($previousArchivedReading
            && (! $previousBusinessDay
                || (int) $previousArchivedReading['z_reading_number'] > (int) $previousBusinessDay->z_reading_number)
            ? $previousArchivedReading['cumulative_grand_total']
            : ($previousBusinessDay?->cumulative_grand_total ?? 0));
        $latestArchivedZReading = $this->archivedZReadings($tenantId, $storeId, 1)->first();
        $highestZReading = max(
            (int) BusinessDay::query()
                ->where('tenant_id', $tenantId)
                ->where('store_id', $storeId)
                ->max('z_reading_number'),
            (int) ($latestArchivedZReading['z_reading_number'] ?? 0),
        );
        $nextZReading = $highestZReading + 1;
        $snapshotTotals = array_intersect_key($totals, array_flip([
            'opening_float_total', 'gross_sales', 'discounts_total', 'loyalty_discounts_total', 'net_sales',
            'cash_total', 'gcash_total', 'maya_total', 'expected_cash_total', 'actual_cash_total',
            'cash_variance_total', 'transactions_count', 'voided_count', 'voided_sales_total', 'cart_void_count',
            'cart_void_total', 'taxable_sales_total', 'vat_amount_total', 'vat_exempt_sales_total',
            'zero_rated_sales_total', 'senior_pwd_discount_total', 'first_receipt_no', 'last_receipt_no',
        ]));

        return [
            ...$snapshotTotals,
            'z_reading_number' => $nextZReading,
            'cumulative_grand_total' => round($previousCumulative + $totals['net_sales'], 2),
        ];
    }

    public function latestZReading(int $tenantId, int $storeId): ?array
    {
        $latestClosedReading = BusinessDay::query()
            ->where('tenant_id', $tenantId)
            ->where('store_id', $storeId)
            ->where('status', 'closed')
            ->whereNotNull('z_reading_number')
            ->orderByDesc('z_reading_number')
            ->first();
        $latestArchivedReading = $this->archivedZReadings($tenantId, $storeId, 1)->first();

        if ($latestArchivedReading
            && (! $latestClosedReading
                || (int) $latestArchivedReading['z_reading_number'] > (int) $latestClosedReading->z_reading_number)) {
            $latestArchivedReading['business_date'] = substr((string) $latestArchivedReading['business_date'], 0, 10);

            return $latestArchivedReading;
        }

        if (! $latestClosedReading) {
            return null;
        }

        return [
            ...$latestClosedReading->toArray(),
            'business_date' => $latestClosedReading->business_date->toDateString(),
        ];
    }

    public function archivedZReadings(int $tenantId, int $storeId, ?int $limit = null): Collection
    {
        $businessDayIds = BusinessDay::query()
            ->where('tenant_id', $tenantId)
            ->where('store_id', $storeId)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id);

        return DB::table('tenant_audit_logs')
            ->where('tenant_id', $tenantId)
            ->where('action', 'business_day.reopened')
            ->orderByDesc('id')
            ->get(['metadata'])
            ->map(function (object $entry): array {
                $metadata = json_decode((string) $entry->metadata, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($metadata)) {
                    throw new UnexpectedValueException('A business-day reopen audit entry has invalid metadata.');
                }

                return $metadata;
            })
            ->filter(fn (array $metadata): bool => $businessDayIds->contains((int) ($metadata['business_day_id'] ?? 0)))
            ->map(function (array $metadata): array {
                if (! is_array($metadata['reading_snapshot'] ?? null)) {
                    throw new UnexpectedValueException('A business-day reopen audit entry is missing its reading snapshot.');
                }

                return [
                    ...$metadata['reading_snapshot'],
                    'business_day_id' => $metadata['business_day_id'],
                    'reopen_reason' => $metadata['reason'],
                    'reopened_by' => $metadata['reopened_by'],
                    'reopened_at' => $metadata['reopened_at'],
                ];
            })
            ->when($limit !== null, fn (Collection $readings): Collection => $readings->take($limit))
            ->values();
    }

    public function readingPayload(BusinessDay $businessDay, array $totals): array
    {
        $businessDay->loadMissing('store:id,store_uuid');

        return [
            ...$businessDay->only([
                'id', 'store_id', 'business_date', 'z_reading_number', 'status', 'opened_at', 'closed_at',
                'opening_float_total', 'gross_sales', 'discounts_total', 'loyalty_discounts_total',
                'net_sales', 'cash_total', 'gcash_total', 'maya_total', 'expected_cash_total',
                'actual_cash_total', 'cash_variance_total', 'transactions_count', 'voided_count',
                'voided_sales_total', 'cart_void_count', 'cart_void_total', 'taxable_sales_total',
                'vat_amount_total', 'vat_exempt_sales_total', 'zero_rated_sales_total', 'senior_pwd_discount_total',
                'first_receipt_no', 'last_receipt_no', 'cumulative_grand_total', 'notes',
            ]),
            'store_uuid' => $businessDay->store?->store_uuid,
            'live_totals' => $totals,
        ];
    }
}
