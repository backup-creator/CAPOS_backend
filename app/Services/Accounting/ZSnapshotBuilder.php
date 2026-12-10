<?php

namespace App\Services\Accounting;

use App\Models\Shift;
use InvalidArgumentException;

class ZSnapshotBuilder
{
    public function build(
        Shift $shift,
        int $completedCount,
        int $completedTotalCentavos,
        int $voidedCount,
        int $voidedTotalCentavos,
        int $cashSalesCentavos,
        int $gcashSalesCentavos,
        int $mayaSalesCentavos,
        string $taxRegime,
        int $taxableCentavos,
        int $vatExemptCentavos,
        int $zeroRatedCentavos,
        int $vatCentavos,
        int $seniorPwdCentavos,
        bool $accountantReviewRequired,
        int $countedCashCentavos,
        ?int $expectedCashCentavos = null,
        int $voidCashOutCentavos = 0,
        int $refundCashOutCentavos = 0,
        int $pettyCashInCentavos = 0,
        int $pettyCashOutCentavos = 0,
    ): array {
        $opening = (int) ($shift->opening_float_cents ?? 0);
        $cashSalesIn = $cashSalesCentavos;
        $expected = $expectedCashCentavos
            ?? $opening + $cashSalesIn + $pettyCashInCentavos - cashOutAbs($pettyCashOutCentavos)
                - abs($voidCashOutCentavos) - abs($refundCashOutCentavos);

        $snapshot = [
            'shift_id' => (string) $shift->uuid,
            'opening_float_cents' => $opening,
            'completed_sales_count' => $completedCount,
            'completed_sales_total_cents' => $completedTotalCentavos,
            'voided_sales_count' => $voidedCount,
            'voided_sales_total_cents' => $voidedTotalCentavos,
            'cash_sales_cents' => $cashSalesCentavos,
            'gcash_sales_cents' => $gcashSalesCentavos,
            'maya_sales_cents' => $mayaSalesCentavos,
            'tax_regime_sales' => $taxRegime,
            'taxableSalesCentavos' => $taxableCentavos,
            'vatExemptSalesCentavos' => $vatExemptCentavos,
            'zeroRatedSalesCentavos' => $zeroRatedCentavos,
            'vatAmountCentavos' => $vatCentavos,
            'seniorPwdDiscountCentavos' => $seniorPwdCentavos,
            'accountantReviewRequired' => $accountantReviewRequired,
            'expected_cash_cents' => $expected,
            'openingFloatCentavos' => $opening,
            'cashSalesInCentavos' => $cashSalesIn,
            'voidCashOutCentavos' => $voidCashOutCentavos,
            'refundCashOutCentavos' => $refundCashOutCentavos,
            'pettyCashInCentavos' => $pettyCashInCentavos,
            'pettyCashOutCentavos' => $pettyCashOutCentavos,
            'expectedCashCentavos' => $expected,
            'counted_cash_cents' => $countedCashCentavos,
            'variance_cents' => $countedCashCentavos - $expected,
            'closed_at' => now()->toIso8601String(),
            'closed_by_user_id' => (string) (auth()->id() ?? ''),
            'closed_by_role' => auth()->user()?->role ?? 'tenant_admin',
        ];

        $this->validate($snapshot);

        return $snapshot;
    }

    public function validate(array $snapshot): void
    {
        $keys = [
            'shift_id', 'opening_float_cents', 'completed_sales_count',
            'completed_sales_total_cents', 'voided_sales_count', 'voided_sales_total_cents',
            'cash_sales_cents', 'gcash_sales_cents', 'maya_sales_cents', 'tax_regime_sales',
            'taxableSalesCentavos', 'vatExemptSalesCentavos', 'zeroRatedSalesCentavos',
            'vatAmountCentavos', 'seniorPwdDiscountCentavos', 'accountantReviewRequired',
            'expected_cash_cents', 'openingFloatCentavos', 'cashSalesInCentavos',
            'voidCashOutCentavos', 'refundCashOutCentavos', 'pettyCashInCentavos',
            'pettyCashOutCentavos', 'expectedCashCentavos', 'counted_cash_cents',
            'variance_cents', 'closed_at', 'closed_by_user_id', 'closed_by_role',
        ];
        $missing = array_values(array_diff($keys, array_keys($snapshot)));
        if ($missing !== []) {
            throw new InvalidArgumentException('Z snapshot is missing keys: '.implode(', ', $missing));
        }
        if (count($snapshot) !== 29) {
            throw new InvalidArgumentException('Z snapshot must contain exactly 29 keys.');
        }
    }
}

function cashOutAbs(int $amount): int
{
    return abs($amount);
}
