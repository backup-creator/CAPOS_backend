<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DrawerMovement;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Services\Accounting\Money;
use App\Services\SaleTaxService;
use App\Services\StoreAccessService;
use App\Services\StoreInventoryService;
use App\Support\MobileApiPayload;
use App\Support\PayloadSanitizer;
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
        PayloadSanitizer $sanitizer,
        Money $money,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ): JsonResponse {
        $sanitized = $sanitizer->sanitize($request->all());
        $request->replace($sanitized);

        $sales = $request->input('sales');
        if ($sales === null) {
            $singleSale = $request->input('sale');
            $sales = is_array($singleSale) ? [$singleSale] : [$request->all()];
        }

        $validated = Validator::make([
            'store_uuid' => $request->input('store_uuid'),
            'sales' => $sales,
        ], [
            'store_uuid' => ['sometimes', 'nullable', 'uuid'],
            'sales' => ['required', 'array', 'min:1'],
            'sales.*' => ['required', 'array'],
            'sales.*.client_sale_id' => ['nullable', 'string', 'max:255'],
            'sales.*.uuid' => ['nullable', 'uuid'],
            'sales.*.store_uuid' => ['sometimes', 'nullable', 'uuid'],
        ])->validate();

        $user = $request->user();
        $defaultStore = ($validated['store_uuid'] ?? null) === null
            ? null
            : $storeAccess->resolve($user, $validated['store_uuid']);
        $clientIds = [];
        $normalized = [];
        $shiftMismatchIds = [];
        $conflictIds = [];
        foreach ($sales as $index => $sale) {
            $requestedStoreUuid = $sale['store_uuid'] ?? $defaultStore?->store_uuid;
            $store = $storeAccess->resolve($user, $requestedStoreUuid);
            $shiftStoreId = isset($sale['shift_uuid'])
                ? Shift::query()
                    ->where('uuid', $sale['shift_uuid'])
                    ->where('tenant_id', $user->tenant_id)
                    ->value('store_id')
                : null;
            if (isset($sale['shift_uuid']) && $shiftStoreId !== null && (int) $shiftStoreId !== (int) $store->id) {
                $shiftMismatchIds[$index] = $requestedStoreUuid;

                continue;
            }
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
            $sale['store_id'] = $store->id;
            $sale['store_uuid'] = $store->store_uuid;
            $existing = Sale::query()->where('uuid', $uuid)->first();
            if ($existing) {
                $requestedNet = isset($sale['net_centavos'])
                    ? (int) $sale['net_centavos']
                    : $money->pesosToCentavos((string) ($sale['grand_total'] ?? 0));
                $existingNet = (int) ($existing->net_centavos
                    ?? $money->pesosToCentavos((string) $existing->grand_total));
                $requestedGross = isset($sale['gross_centavos'])
                    ? (int) $sale['gross_centavos']
                    : $money->pesosToCentavos((string) ($sale['subtotal'] ?? 0));
                $existingGross = (int) ($existing->gross_centavos
                    ?? $money->pesosToCentavos((string) $existing->subtotal));
                $requestedStatus = mb_strtolower((string) ($sale['status'] ?? 'completed'));
                $existingStatus = mb_strtolower((string) $existing->status);
                $legalVoidProgression = $existingStatus === 'completed' && $requestedStatus === 'voided';
                $canonicalStatusMatch = $existingStatus === $requestedStatus;
                $requestedItems = collect($sale['sale_items'] ?? []);
                $existingItems = $existing->items;
                $itemsMatch = $requestedItems->count() === $existingItems->count();
                foreach ($requestedItems as $payloadItem) {
                    $payloadGross = isset($payloadItem['gross_centavos'])
                        ? (int) $payloadItem['gross_centavos']
                        : $money->pesosToCentavos((string) ($payloadItem['line_total'] ?? 0));
                    $existingItem = $existingItems->first(
                        fn ($item): bool => (string) ($item->uuid ?? '') === (string) ($payloadItem['uuid'] ?? ''),
                    );
                    if (! $existingItem) {
                        $itemsMatch = false;
                        break;
                    }
                    $existingGross = (int) ($existingItem->gross_centavos
                        ?? $money->pesosToCentavos((string) $existingItem->line_total));
                    if ($existingGross !== $payloadGross) {
                        $itemsMatch = false;
                        break;
                    }
                }
                $requestedPayments = collect($sale['payments'] ?? []);
                $existingPayments = $existing->payments;
                $paymentsMatch = $requestedPayments->count() === $existingPayments->count();
                foreach ($requestedPayments as $payloadPayment) {
                    $payloadMethod = mb_strtoupper((string) ($payloadPayment['tender_method'] ?? $payloadPayment['method'] ?? ''));
                    $payloadApplied = isset($payloadPayment['applied_centavos'])
                        ? (int) $payloadPayment['applied_centavos']
                        : $money->pesosToCentavos((string) ($payloadPayment['amount'] ?? 0));
                    $existingPayment = $existingPayments->first(
                        fn ($payment): bool => (string) ($payment->uuid ?? '') === (string) ($payloadPayment['uuid'] ?? ''),
                    );
                    if (! $existingPayment) {
                        $paymentsMatch = false;
                        break;
                    }
                    $existingMethod = mb_strtoupper((string) ($existingPayment->tender_method ?? $existingPayment->method));
                    $existingApplied = (int) ($existingPayment->applied_centavos
                        ?? $money->pesosToCentavos((string) $existingPayment->amount));
                    if ($existingMethod !== $payloadMethod || $existingApplied !== $payloadApplied) {
                        $paymentsMatch = false;
                        break;
                    }
                }
                if ($existingNet !== $requestedNet
                    || $existingGross !== $requestedGross
                    || ! $itemsMatch
                    || ! $paymentsMatch
                    || (! $canonicalStatusMatch && ! $legalVoidProgression)) {
                    $conflictIds[$uuid] = $clientId ?? $uuid;

                    continue;
                }
            }
            $normalized[] = $sale;
            $clientIds[$uuid] = $clientId ?? $uuid;
        }

        if ($shiftMismatchIds !== [] && $normalized === []) {
            $results = collect($shiftMismatchIds)->map(fn (?string $storeUuid, int $index): array => [
                'client_sale_id' => $sales[$index]['client_sale_id'] ?? $sales[$index]['uuid'] ?? (string) $index,
                'outcome' => 'FORBIDDEN_STORE_MISMATCH',
                'code' => 'FORBIDDEN',
                'message' => 'The shift does not belong to the selected store.',
            ]);

            return response()->json([
                'sales' => [],
                'errors' => [],
                'synced_uuids' => [],
                'summary' => [
                    'accepted' => 0,
                    'already_synced' => 0,
                    'accepted_updated' => 0,
                    'rejected' => $results->count(),
                ],
                'results' => $results->values(),
            ], 403);
        }
        if ($conflictIds !== [] && $normalized === []) {
            $results = collect($conflictIds)->map(fn (string $clientId, string $uuid): array => [
                'client_sale_id' => $clientId,
                'outcome' => 'CONFLICT',
                'code' => 'CONFLICT',
                'message' => 'The replay conflicts with committed centavo totals or sale state.',
            ]);

            return response()->json([
                'sales' => [],
                'errors' => [],
                'synced_uuids' => [],
                'summary' => [
                    'accepted' => 0,
                    'already_synced' => 0,
                    'accepted_updated' => 0,
                    'rejected' => $results->count(),
                ],
                'results' => $results->values(),
            ], 409);
        }

        $request->merge(['sales' => $normalized]);
        $syncResult = $sync->push($request, $taxes, $inventory, $storeAccess)->getData(true);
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
            $store = Store::query()->where('tenant_id', $request->user()->tenant_id)
                ->where('id', $sale['store_id'])->firstOrFail();
            $netCentavos = isset($sale['net_centavos'])
                ? (int) $sale['net_centavos']
                : $money->pesosToCentavos((string) ($sale['grand_total'] ?? 0));
            $record->update([
                'store_id' => $store->id,
                'client_sale_id' => $clientIds[$sale['uuid']] ?? $sale['uuid'],
                'tax_regime' => $sale['tax_regime'] ?? $store->tax_regime,
                'gross_centavos' => isset($sale['gross_centavos'])
                    ? (int) $sale['gross_centavos']
                    : $money->pesosToCentavos((string) ($sale['subtotal'] ?? 0)),
                'line_discount_centavos' => (int) ($sale['line_discount_centavos'] ?? 0),
                'allocated_cart_discount_centavos' => (int) ($sale['allocated_cart_discount_centavos'] ?? 0),
                'sc_pwd_discount_centavos' => (int) ($sale['sc_pwd_discount_centavos'] ?? 0),
                'vat_exempt_centavos' => (int) ($sale['vat_exempt_centavos'] ?? 0),
                'vat_amount_centavos' => (int) ($sale['vat_amount_centavos'] ?? 0),
                'net_centavos' => $netCentavos,
                'sc_pwd_id' => $sale['sc_pwd_id'] ?? null,
                'sc_pwd_name' => $sale['sc_pwd_name'] ?? null,
                'receipt_json' => $sale,
            ]);
            foreach ($record->items as $lineIndex => $item) {
                $payloadItem = collect($sale['sale_items'] ?? [])
                    ->firstWhere('uuid', $item->uuid)
                    ?? collect($sale['sale_items'] ?? [])
                        ->get($lineIndex);
                $item->update([
                    'line_index' => (int) ($payloadItem['line_index'] ?? $lineIndex),
                    'is_open_price' => (bool) ($payloadItem['is_open_price'] ?? false),
                    'is_sc_pwd_eligible' => (bool) ($payloadItem['is_sc_pwd_eligible'] ?? false),
                    'gross_centavos' => (int) ($payloadItem['gross_centavos'] ?? $money->pesosToCentavos((string) $item->line_total)),
                    'net_centavos' => (int) ($payloadItem['net_centavos'] ?? $money->pesosToCentavos((string) $item->line_total)),
                    'unit_cost_centavos' => isset($payloadItem['unit_cost_centavos'])
                        ? (int) $payloadItem['unit_cost_centavos']
                        : (isset($item->unit_cost) && (string) $item->unit_cost !== '0.00'
                            ? $money->pesosToCentavos((string) $item->unit_cost)
                            : null),
                ]);
            }
            foreach ($record->payments as $paymentIndex => $payment) {
                $payloadPayment = collect($sale['payments'] ?? [])
                    ->firstWhere('uuid', $payment->uuid)
                    ?? collect($sale['payments'] ?? [])
                        ->get($paymentIndex);
                $method = mb_strtoupper((string) ($payloadPayment['tender_method'] ?? $payloadPayment['method'] ?? $payment->method));
                $appliedCentavos = isset($payloadPayment['applied_centavos'])
                    ? (int) $payloadPayment['applied_centavos']
                    : $money->pesosToCentavos((string) $payment->amount);
                $payment->update([
                    'tender_method' => $method,
                    'tendered_centavos' => isset($payloadPayment['tendered_centavos'])
                        ? (int) $payloadPayment['tendered_centavos']
                        : $money->pesosToCentavos((string) ($payment->amount_tendered ?? $payment->amount)),
                    'applied_centavos' => $appliedCentavos,
                    'change_centavos' => isset($payloadPayment['change_centavos'])
                        ? (int) $payloadPayment['change_centavos']
                        : $money->pesosToCentavos((string) ($payment->change_amount ?? 0)),
                ]);
                if ($method === 'CASH') {
                    $eventKey = 'sale:'.$sale['uuid'].':payment:'.$payment->uuid.':cash_in';
                    DrawerMovement::query()->firstOrCreate([
                        'store_uuid' => $store->store_uuid,
                        'event_key' => $eventKey,
                    ], [
                        'store_id' => $store->id,
                        'shift_id' => (string) ($record->shift?->uuid ?? $record->shift_id),
                        'movement_type' => 'SALE_CASH_IN',
                        'amount_centavos' => $appliedCentavos,
                        'source_type' => 'SALE',
                        'source_id' => (string) $record->uuid,
                        'authorized_by_user_id' => $request->user()->id,
                        'authorized_by_role' => $request->user()->role,
                        'reason' => 'Sale cash tender',
                        'created_at' => now(),
                    ]);
                }
            }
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
        $results = collect($receipts)->map(fn (array $receipt): array => [
            'client_sale_id' => $receipt['client_sale_id'],
            'outcome' => 'ALREADY_SYNCED',
            'server_sale_id' => $receipt['sale']['uuid'],
            'receipt' => $receipt,
        ]);
        foreach ($errors as $error) {
            $results->push([
                'client_sale_id' => $error['client_sale_id'],
                'outcome' => 'VALIDATION_ERROR',
                'code' => 'VALIDATION_ERROR',
                'message' => $error['message'],
            ]);
        }
        foreach ($shiftMismatchIds as $index => $storeUuid) {
            $results->push([
                'client_sale_id' => $sales[$index]['client_sale_id'] ?? $sales[$index]['uuid'] ?? (string) $index,
                'outcome' => 'FORBIDDEN_STORE_MISMATCH',
                'code' => 'FORBIDDEN',
                'message' => 'The shift does not belong to the selected store.',
            ]);
        }
        foreach ($conflictIds as $uuid => $clientId) {
            $results->push([
                'client_sale_id' => $clientId,
                'outcome' => 'CONFLICT',
                'code' => 'CONFLICT',
                'message' => 'The replay conflicts with committed centavo totals or sale state.',
            ]);
        }

        $accepted = collect($syncedUuids)->count();
        $rejected = $errors->count() + count($shiftMismatchIds) + count($conflictIds);
        $response = [
            'sales' => $receipts,
            'errors' => $errors,
            'synced_uuids' => $syncResult['synced_uuids']['sales'] ?? [],
            'summary' => [
                'accepted' => $accepted - count($shiftMismatchIds),
                'already_synced' => 0,
                'accepted_updated' => 0,
                'rejected' => $rejected,
            ],
            'results' => $results->values(),
        ];

        return response()->json($response, $rejected > 0 ? 207 : 200);
    }

    public function receipt(
        string $sale,
        Request $request,
        MobileApiPayload $payloads,
        StoreAccessService $storeAccess,
    ): JsonResponse {
        $record = Sale::query()
            ->where(fn ($query) => $query->whereKey($sale)->orWhere('uuid', $sale))
            ->with(['items.assignedStaff', 'payments', 'cashier', 'customer', 'voidedByUser'])
            ->firstOrFail();
        abort_unless(
            $record->store_id !== null
                && $storeAccess->storesFor($request->user())->whereKey($record->store_id)->exists(),
            404,
            'Sale not found.',
        );

        return response()->json($this->receiptPayload($record, $payloads));
    }

    private function receiptPayload(Sale $sale, MobileApiPayload $payloads): array
    {
        $tenant = Tenant::query()->findOrFail($sale->tenant_id);
        $customer = $sale->customer;
        $loyalty = $customer ? [
            'customer' => $customer->only(['id', 'name', 'phone']),
            'program_type' => $sale->loyalty_program_type ?? 'stamps',
            'stamps_balance' => $sale->loyalty_balance_after ?? $customer->stamps_balance,
            'stamps_earned' => $sale->loyalty_stamps_earned ?? 0,
            'stamps_redeemed' => $sale->loyalty_stamps_redeemed ?? 0,
            'stamps_required' => $sale->loyalty_stamps_required,
            'points_balance' => $sale->loyalty_points_balance_after ?? $customer->points_balance,
            'points_earned' => $sale->loyalty_points_earned ?? 0,
            'points_redeemed' => $sale->loyalty_points_redeemed ?? 0,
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
