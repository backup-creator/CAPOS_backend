<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StoreSetting;
use Illuminate\Validation\ValidationException;

class SaleTaxService
{
    /**
     * @param  array<int, array{product_id: int, line_total: int|float|string}>  $items
     * @param  array<int, Product>  $products
     * @return array{
     *     taxable_sales_total: ?float,
     *     vat_amount: ?float,
     *     vat_exempt_sales_total: ?float,
     *     zero_rated_sales_total: ?float,
     *     senior_pwd_discount_amount: float,
     *     tax_categories: array<int, string|null>
     * }
     */
    public function calculate(
        array $items,
        array $products,
        float $subtotal,
        float $discountAmount,
        float $loyaltyDiscount,
        ?string $discountReason,
        ?StoreSetting $settings,
    ): array {
        $vatRegistered = (bool) ($settings?->vat_registered ?? false);
        $seniorPwd = preg_match('/senior|pwd/i', $discountReason ?? '') === 1;
        $taxCategories = [];
        $lineTotals = [];

        foreach ($items as $item) {
            $product = $products[$item['product_id']] ?? null;
            if (! $product) {
                throw ValidationException::withMessages([
                    'sale_items' => ['A sale item product could not be verified for this store.'],
                ]);
            }

            if ($vatRegistered && ! in_array($product->tax_category, ['standard', 'exempt', 'zero_rated'], true)) {
                throw ValidationException::withMessages([
                    'sale_items' => ["Assign a tax category to {$product->name} before selling it in a VAT-registered store."],
                ]);
            }

            $taxCategories[$product->id] = $product->tax_category;
            $lineTotals[] = [
                'product_id' => $product->id,
                'category' => $product->tax_category,
                'gross' => round((float) $item['line_total'], 2),
            ];
        }

        $seniorDiscount = $this->seniorPwdDiscount($lineTotals, $seniorPwd, $vatRegistered, (float) ($settings?->vat_rate ?? 12));
        $otherDiscount = round($discountAmount - $loyaltyDiscount - $seniorDiscount, 2);
        if ($otherDiscount < -0.01) {
            throw ValidationException::withMessages([
                'discount_amount' => ['The recorded Senior/PWD and loyalty discounts do not match the sale.'],
            ]);
        }
        $otherDiscount = max(0, $otherDiscount);

        if (! $vatRegistered) {
            return [
                'taxable_sales_total' => null,
                'vat_amount' => null,
                'vat_exempt_sales_total' => null,
                'zero_rated_sales_total' => null,
                'senior_pwd_discount_amount' => $seniorDiscount,
                'tax_categories' => $taxCategories,
            ];
        }

        $vatRate = (float) $settings->vat_rate;
        $seniorAdjusted = [];
        foreach ($lineTotals as $line) {
            $gross = $line['gross'];
            $seniorAdjusted[] = [
                ...$line,
                'after_senior' => $seniorPwd
                    ? $this->seniorNetAmount($gross, $line['category'], $vatRate)
                    : $gross,
            ];
        }

        $discountableTotal = array_sum(array_column($seniorAdjusted, 'after_senior'));
        $remainingDiscount = min($otherDiscount, $discountableTotal);
        $taxableSales = 0.0;
        $vatAmount = 0.0;
        $vatExemptSales = 0.0;
        $zeroRatedSales = 0.0;
        $allocatedDiscount = 0.0;

        foreach ($seniorAdjusted as $index => $line) {
            $afterSenior = $line['after_senior'];
            $lineDiscount = $index === array_key_last($seniorAdjusted)
                ? round($remainingDiscount - $allocatedDiscount, 2)
                : round($discountableTotal > 0 ? $remainingDiscount * $afterSenior / $discountableTotal : 0, 2);
            $allocatedDiscount += $lineDiscount;
            $finalAmount = max(0, round($afterSenior - $lineDiscount, 2));

            if ($seniorPwd && $line['category'] === 'standard') {
                $vatExemptSales += $finalAmount;
            } elseif ($line['category'] === 'standard') {
                $lineTaxableSales = round($finalAmount / (1 + ($vatRate / 100)), 2);
                $taxableSales += $lineTaxableSales;
                $vatAmount += $finalAmount - $lineTaxableSales;
            } elseif ($line['category'] === 'zero_rated') {
                $zeroRatedSales += $finalAmount;
            } else {
                $vatExemptSales += $finalAmount;
            }
        }

        return [
            'taxable_sales_total' => round($taxableSales, 2),
            'vat_amount' => round($vatAmount, 2),
            'vat_exempt_sales_total' => round($vatExemptSales, 2),
            'zero_rated_sales_total' => round($zeroRatedSales, 2),
            'senior_pwd_discount_amount' => $seniorDiscount,
            'tax_categories' => $taxCategories,
        ];
    }

    /**
     * @param  array<int, array{category: string|null, gross: float}>  $lineTotals
     */
    private function seniorPwdDiscount(array $lineTotals, bool $isSeniorPwd, bool $vatRegistered, float $vatRate): float
    {
        if (! $isSeniorPwd) {
            return 0;
        }

        $discount = 0.0;
        foreach ($lineTotals as $line) {
            $net = $vatRegistered && $line['category'] === 'standard'
                ? $line['gross'] / (1 + ($vatRate / 100))
                : $line['gross'];
            $discount += $line['gross'] - ($net * 0.8);
        }

        return round($discount, 2);
    }

    private function seniorNetAmount(float $gross, ?string $category, float $vatRate): float
    {
        $net = $category === 'standard'
            ? $gross / (1 + ($vatRate / 100))
            : $gross;

        return round($net * 0.8, 2);
    }
}
