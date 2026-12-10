<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Services\SaleTaxService;
use App\Support\MobileApiPayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MobileSalesController extends Controller
{
    public function sync(
        Request $request,
        SyncController $sync,
        MobileApiPayload $payloads,
        SaleTaxService $taxes,
    ): JsonResponse {
        $sales = $request->input('sales');
        if ($sales === null) {
            $singleSale = $request->input('sale');
            $sales = is_array($singleSale) ? [$singleSale] : [$request->all()];
        }

        $validated = Validator::make(['sales' => $sales], [
            'sales' => ['required', 'array', 'min:1'],
            'sales.*' => ['required', 'array'],
            'sales.*.client_sale_id' => ['nullable', 'string', 'max:255'],
            'sales.*.uuid' => ['nullable', 'uuid'],
        ])->validate();

        $user = $request->user();
        $clientIds = [];
        $normalized = [];
        foreach ($sales as $index => $sale) {
            $clientId = $validated['sales'][$index]['client_sale_id'] ?? null;
            $uuid = $clientId !== null
                ? $this->clientSaleUuid((int) $user->tenant_id, $clientId)
                : ($validated['sales'][$index]['uuid'] ?? null);

            if (! $uuid || ! Str::isUuid($uuid)) {
                throw ValidationException::withMessages([
                    "sales.{$index}.client_sale_id" => ['Provide a client_sale_id or UUID to identify this offline sale.'],
                ]);
            }

            $sale['uuid'] = $uuid;
            unset($sale['client_sale_id']);
            $normalized[] = $sale;
            $clientIds[$uuid] = $clientId ?? $uuid;
        }

        $request->merge(['sales' => $normalized]);
        $syncResult = $sync->push($request, $taxes)->getData(true);
        $syncedUuids = $syncResult['synced_uuids']['sales'] ?? [];
        $receipts = [];

        foreach ($normalized as $sale) {
            if (! in_array($sale['uuid'], $syncedUuids, true)) {
                continue;
            }

            $record = Sale::query()
                ->where('uuid', $sale['uuid'])
                ->with(['items.assignedStaff', 'payments', 'cashier', 'customer', 'voidedByUser'])
                ->firstOrFail();
            $receipts[] = [
                'client_sale_id' => $clientIds[$sale['uuid']],
                ...$this->receiptPayload($record, $payloads),
            ];
        }

        $errors = collect($syncResult['errors']['sales'] ?? [])
            ->map(fn (array $error): array => [
                'client_sale_id' => $clientIds[$error['uuid']] ?? $error['uuid'],
                'message' => $error['message'],
            ])
            ->values();

        return response()->json([
            'sales' => $receipts,
            'errors' => $errors,
            'synced_uuids' => $syncResult['synced_uuids']['sales'] ?? [],
        ]);
    }

    public function receipt(string $sale, Request $request, MobileApiPayload $payloads): JsonResponse
    {
        $record = Sale::query()
            ->where(fn ($query) => $query->whereKey($sale)->orWhere('uuid', $sale))
            ->with(['items.assignedStaff', 'payments', 'cashier', 'customer', 'voidedByUser'])
            ->firstOrFail();

        return response()->json($this->receiptPayload($record, $payloads));
    }

    private function receiptPayload(Sale $sale, MobileApiPayload $payloads): array
    {
        $tenant = Tenant::query()->findOrFail($sale->tenant_id);
        $customer = $sale->customer;
        $loyalty = $customer ? [
            'customer' => $customer->only(['id', 'name', 'phone']),
            'stamps_balance' => $sale->loyalty_balance_after ?? $customer->stamps_balance,
            'stamps_earned' => $sale->loyalty_stamps_earned ?? 0,
            'stamps_redeemed' => $sale->loyalty_stamps_redeemed ?? 0,
            'stamps_required' => $sale->loyalty_stamps_required,
        ] : null;

        return [
            'receipt_no' => $sale->order_number,
            'daily_order_no' => $sale->daily_order_no,
            'sale' => [
                ...$sale->only([
                    'uuid', 'order_number', 'daily_order_no', 'order_type', 'table_label', 'sold_at',
                    'subtotal', 'discount_amount', 'discount_reason', 'loyalty_discount_php',
                    'grand_total', 'status', 'offline_queued', 'taxable_sales_total', 'vat_amount',
                    'vat_exempt_sales_total', 'zero_rated_sales_total', 'senior_pwd_discount_amount',
                    'voided_at', 'void_reason', 'voided_by_user_id', 'inventory_restored',
                ]),
                'cashier' => $sale->cashier?->only(['id', 'name']),
                'voided_by_user' => $sale->voidedByUser?->only(['id', 'name']),
                'sale_items' => $sale->items->map(fn ($item): array => [
                    ...$item->only([
                        'uuid', 'product_id', 'product_name', 'variant_name', 'modifiers_json', 'quantity',
                        'unit_name', 'unit_price', 'line_total', 'item_note', 'batch_number', 'expiry_date',
                        'service_status',
                        'tax_category_snapshot',
                    ]),
                    'assigned_staff' => $item->assignedStaff?->only(['id', 'name']),
                ])->values(),
                'payments' => $sale->payments->map(fn ($payment): array => $payment->only([
                    'method', 'amount', 'amount_tendered', 'change_amount', 'reference_number', 'paid_at',
                ]))->values(),
                'receipt_loyalty' => $loyalty,
            ],
            'loyalty' => $loyalty,
            'payment_breakdown' => $sale->payments->groupBy('method')
                ->map(fn ($payments, string $method): array => [
                    'method' => $method,
                    'amount' => round((float) $payments->sum('amount'), 2),
                    'count' => $payments->count(),
                ])->values(),
            'receipt_settings' => $payloads->receiptSettings(StoreSetting::query()->first(), $tenant),
        ];
    }

    private function clientSaleUuid(int $tenantId, string $clientSaleId): string
    {
        $hex = substr(hash('sha256', $tenantId.':'.$clientSaleId), 0, 32);
        $hex[12] = '5';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}
