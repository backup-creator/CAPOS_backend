<?php

namespace App\Services\Accounting;

use InvalidArgumentException;

class RefundPolicyValidator
{
    /**
     * @param  array<string, mixed>  $line
     * @param  array<int, array<string, mixed>>  $settlements
     */
    public function validateLine(array $line, string|int $requestedQuantity, int $requestedAmountCentavos, array $settlements): void
    {
        $requestedQuantityText = (string) $requestedQuantity;
        $remainingQuantityText = (string) $line['remaining_quantity'];
        $requestedScale = $this->decimalToScaledInteger($requestedQuantityText);
        $remainingScale = $this->decimalToScaledInteger($remainingQuantityText);
        if ($requestedScale <= 0 || $requestedScale > $remainingScale) {
            throw new InvalidArgumentException('Requested refund quantity exceeds the remaining quantity.');
        }
        $remainingAmount = (int) $line['remaining_amount_centavos'];
        $totalRefund = (int) $line['total_refund_centavos'];
        $proportionalCap = intdiv(
            $remainingAmount * $requestedScale + intdiv($remainingScale, 2),
            $remainingScale,
        );
        if ($requestedAmountCentavos > $proportionalCap) {
            throw new InvalidArgumentException('Refund amount exceeds the proportional line cap.');
        }
        if ($totalRefund + $requestedAmountCentavos > $remainingAmount) {
            throw new InvalidArgumentException('Refund amount exceeds the remaining sale value.');
        }

        $settlementTotal = 0;
        foreach ($settlements as $settlement) {
            $settlementTotal += (int) $settlement['amount_centavos'];
        }
        if ($settlementTotal !== $line['total_refund_centavos']) {
            throw new InvalidArgumentException('Settlement amounts do not equal the refund total.');
        }
    }

    private function decimalToScaledInteger(string $value): int
    {
        if (! preg_match('/^\d+(?:\.\d{1,4})?$/', $value)) {
            throw new InvalidArgumentException('Invalid decimal quantity.');
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return ((int) $whole * 10000) + (int) str_pad(substr($fraction, 0, 4), 4, '0', STR_PAD_RIGHT);
    }
}
