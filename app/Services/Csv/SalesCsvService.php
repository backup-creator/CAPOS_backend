<?php

namespace App\Services\Csv;

use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\Store;

class SalesCsvService
{
    public const HEADER = [
        'sale_id', 'shift_id', 'created_at', 'status', 'tax_regime',
        'gross_amount', 'sc_pwd_discount', 'promo_discount', 'vat_exempt_sales',
        'vat_amount', 'net_amount', 'cash_applied', 'ewallet_amount',
        'refunded_amount', 'sc_pwd_id',
    ];

    public function export(int $tenantId, ?string $storeUuid, ?string $from, ?string $to): string
    {
        $rows = [self::HEADER];
        $storeId = null;
        if ($storeUuid !== null) {
            $storeId = Store::query()->where('tenant_id', $tenantId)->where('store_uuid', $storeUuid)->value('id');
        }
        $sales = Sale::query()
            ->with(['payments', 'shift'])
            ->where('tenant_id', $tenantId)
            ->when($storeId !== null, fn ($query) => $query->where('store_id', $storeId))
            ->when($from, fn ($query) => $query->whereDate('sold_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('sold_at', '<=', $to))
            ->orderBy('sold_at')
            ->get();

        foreach ($sales as $sale) {
            $cashApplied = $sale->payments
                ->where('method', 'cash')
                ->sum(fn ($payment): int => (int) ($payment->applied_centavos
                    ?? $this->pesoToCentavos((string) $payment->amount)));
            $ewalletAmount = $sale->payments
                ->whereIn('method', ['gcash', 'maya', 'bank_transfer'])
                ->sum(fn ($payment): int => (int) ($payment->applied_centavos
                    ?? $this->pesoToCentavos((string) $payment->amount)));
            $refundedAmount = (int) SaleRefund::query()
                ->where('original_sale_id', (string) $sale->uuid)
                ->sum('total_refund_centavos');

            $rows[] = [
                $sale->uuid,
                $sale->shift?->uuid,
                $sale->sold_at?->toIso8601String(),
                mb_strtoupper((string) $sale->status),
                $sale->tax_regime,
                $this->centavosToPeso((int) ($sale->gross_centavos ?? $this->pesoToCentavos((string) $sale->subtotal))),
                $this->centavosToPeso((int) ($sale->sc_pwd_discount_centavos ?? 0)),
                $this->centavosToPeso((int) ($sale->line_discount_centavos ?? $this->pesoToCentavos((string) $sale->discount_amount))),
                $this->centavosToPeso((int) ($sale->vat_exempt_centavos ?? $this->pesoToCentavos((string) ($sale->vat_exempt_sales_total ?? 0)))),
                $this->centavosToPeso((int) ($sale->vat_amount_centavos ?? $this->pesoToCentavos((string) ($sale->vat_amount ?? 0)))),
                $this->centavosToPeso((int) ($sale->net_centavos ?? $this->pesoToCentavos((string) $sale->grand_total))),
                $this->centavosToPeso((int) $cashApplied),
                $this->centavosToPeso((int) $ewalletAmount),
                $this->centavosToPeso($refundedAmount),
                $sale->sc_pwd_id,
            ];
        }

        $stream = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '\\');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        $csv = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $csv));

        return "\xEF\xBB\xBF".$csv;
    }

    private function pesoToCentavos(string $amount): int
    {
        $negative = str_starts_with($amount, '-');
        $unsigned = ltrim($amount, '-');
        [$pesos, $centavos] = array_pad(explode('.', $unsigned, 2), 2, '0');
        $centavos = str_pad(substr($centavos, 0, 2), 2, '0');
        $result = ((int) $pesos * 100) + (int) $centavos;

        return $negative ? -$result : $result;
    }

    private function centavosToPeso(int $centavos): string
    {
        $negative = $centavos < 0;
        $unsigned = abs($centavos);

        return ($negative ? '-' : '').intdiv($unsigned, 100).'.'.str_pad((string) ($unsigned % 100), 2, '0', STR_PAD_LEFT);
    }
}
