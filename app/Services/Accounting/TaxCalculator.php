<?php

namespace App\Services\Accounting;

use InvalidArgumentException;

class TaxCalculator
{
    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    public function calculate(string $taxRegime, float $vatRate, array $lines): array
    {
        if (! in_array($taxRegime, ['VAT_REGISTERED', 'NON_VAT', 'PERCENTAGE_TAX'], true)) {
            throw new InvalidArgumentException('Unsupported tax regime.');
        }
        if ($vatRate < 0 || $vatRate > 100) {
            throw new InvalidArgumentException('VAT rate must be between 0 and 100.');
        }

        $basisPoints = (int) round($vatRate * 100);
        $totals = [
            'taxable_sales_centavos' => 0,
            'vat_exempt_sales_centavos' => 0,
            'zero_rated_sales_centavos' => 0,
            'vat_amount_centavos' => 0,
            'sc_pwd_discount_centavos' => 0,
            'net_centavos' => 0,
            'accountant_review_required' => $taxRegime === 'PERCENTAGE_TAX',
        ];
        $calculatedLines = [];

        foreach ($lines as $line) {
            $gross = (int) $line['gross_centavos'];
            $manualDiscount = (int) ($line['line_discount_centavos'] ?? 0);
            $amount = max(0, $gross - $manualDiscount);
            $taxCategory = (string) ($line['tax_category'] ?? 'standard');
            $scPwdEligible = (bool) ($line['is_sc_pwd_eligible'] ?? false);
            $scPwdDiscount = 0;
            $vat = 0;
            $taxable = 0;
            $vatExempt = 0;
            $zeroRated = 0;

            if ($taxRegime === 'VAT_REGISTERED' && $taxCategory === 'standard') {
                $base = intdiv(
                    $amount * 10000 + intdiv(10000 + $basisPoints, 2),
                    10000 + $basisPoints,
                );
                $vat = $amount - $base;
                if ($scPwdEligible) {
                    $scPwdDiscount = intdiv($base * 20 + 50, 100);
                    $vatExempt = $base - $scPwdDiscount;
                    $vat = 0;
                } else {
                    $taxable = $base;
                }
            } elseif ($taxRegime === 'VAT_REGISTERED'
                && in_array($taxCategory, ['exempt', 'zero_rated'], true)) {
                if ($scPwdEligible) {
                    $scPwdDiscount = intdiv($amount * 20 + 50, 100);
                }
                if ($taxCategory === 'exempt') {
                    $vatExempt = $amount - $scPwdDiscount;
                } else {
                    $zeroRated = $amount - $scPwdDiscount;
                }
            } elseif ($scPwdEligible) {
                $scPwdDiscount = intdiv($amount * 20 + 50, 100);
            }

            $lineNet = $taxCategory === 'standard' && $taxRegime === 'VAT_REGISTERED' && $scPwdEligible
                ? $vatExempt
                : max(0, $amount - $scPwdDiscount);
            $calculatedLines[] = [
                'gross_centavos' => $gross,
                'line_discount_centavos' => $manualDiscount,
                'sc_pwd_discount_centavos' => $scPwdDiscount,
                'taxable_sales_centavos' => $taxable,
                'vat_exempt_centavos' => $vatExempt,
                'zero_rated_centavos' => $zeroRated,
                'vat_amount_centavos' => $vat,
                'net_centavos' => $lineNet,
            ];
            $totals['sc_pwd_discount_centavos'] += $scPwdDiscount;
            $totals['taxable_sales_centavos'] += $taxable;
            $totals['vat_exempt_sales_centavos'] += $vatExempt;
            $totals['zero_rated_sales_centavos'] += $zeroRated;
            $totals['vat_amount_centavos'] += $vat;
            $totals['net_centavos'] += $lineNet;
        }

        return [
            ...$totals,
            'lines' => $calculatedLines,
        ];
    }
}
