<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DrawerMovement;
use App\Models\RefundSettlement;
use App\Models\SaleRefund;
use App\Models\SaleRefundItem;
use App\Services\StoreAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MobileRefundController extends Controller
{
    public function sync(Request $request, StoreAccessService $storeAccess): JsonResponse
    {
        $data = $request->validate([
            'refunds' => ['required', 'array', 'min:1'],
            'refunds.*.id' => ['required', 'string', 'max:191'],
            'refunds.*.store_uuid' => ['required', 'uuid'],
            'refunds.*.original_sale_id' => ['required', 'string'],
            'refunds.*.refund_shift_id' => ['required', 'uuid'],
            'refunds.*.total_refund_centavos' => ['required', 'integer', 'min:1'],
            'refunds.*.reason' => ['required', 'string', 'max:1000'],
            'refunds.*.authorized_by_user_id' => ['required', 'integer'],
            'refunds.*.authorized_by_role' => ['required', 'string', 'max:40'],
            'refunds.*.refund_items' => ['required', 'array', 'min:1'],
            'refunds.*.refund_items.*' => ['required', 'array'],
            'refunds.*.refund_items.*.sale_item_id' => ['required', 'string', 'max:191'],
            'refunds.*.refund_items.*.product_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'refunds.*.refund_items.*.variant_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'refunds.*.refund_items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'refunds.*.refund_items.*.refund_amount_centavos' => ['required', 'integer', 'min:1'],
            'refunds.*.refund_items.*.stock_disposition' => ['required', 'in:RESTOCK,DAMAGED'],
            'refunds.*.refund_items.*.is_open_price' => ['sometimes', 'boolean'],
            'refunds.*.settlements' => ['required', 'array', 'min:1'],
            'refunds.*.settlements.*' => ['required', 'array'],
            'refunds.*.settlements.*.id' => ['required', 'string', 'max:191'],
            'refunds.*.settlements.*.refund_method' => ['required', 'string', 'max:30'],
            'refunds.*.settlements.*.amount_centavos' => ['required', 'integer', 'min:1'],
            'refunds.*.settlements.*.settlement_state' => ['sometimes', 'in:PENDING,CONFIRMED'],
        ]);

        $results = [];
        foreach ($data['refunds'] as $payload) {
            try {
                $result = DB::transaction(function () use ($request, $payload, $storeAccess): array {
                    $store = $storeAccess->storesFor($request->user())
                        ->where('store_uuid', $payload['store_uuid'])
                        ->first();
                    if (! $store) {
                        throw new \DomainException('FORBIDDEN_STORE_MISMATCH');
                    }

                    $existing = SaleRefund::query()->whereKey($payload['id'])->first();
                    if ($existing) {
                        return [
                            'id' => $existing->id,
                            'outcome' => 'ALREADY_SYNCED',
                        ];
                    }

                    $settlementTotal = collect($payload['settlements'])->sum('amount_centavos');
                    if ($settlementTotal !== (int) $payload['total_refund_centavos']) {
                        throw ValidationException::withMessages([
                            'settlements' => ['Settlement amounts must equal the refund total.'],
                        ]);
                    }

                    $refund = SaleRefund::create([
                        'id' => $payload['id'],
                        'store_id' => $store->id,
                        'store_uuid' => $store->store_uuid,
                        'original_sale_id' => $payload['original_sale_id'],
                        'refund_shift_id' => $payload['refund_shift_id'],
                        'total_refund_centavos' => $payload['total_refund_centavos'],
                        'reason' => $payload['reason'],
                        'authorized_by_user_id' => $payload['authorized_by_user_id'],
                        'authorized_by_role' => $payload['authorized_by_role'],
                        'created_at' => now(),
                    ]);

                    foreach ($payload['refund_items'] as $item) {
                        SaleRefundItem::create([
                            'refund_id' => $refund->id,
                            'sale_item_id' => $item['sale_item_id'],
                            'product_id' => $item['product_id'] ?? null,
                            'variant_id' => $item['variant_id'] ?? null,
                            'quantity' => $item['quantity'],
                            'refund_amount_centavos' => $item['refund_amount_centavos'],
                            'stock_disposition' => $item['stock_disposition'],
                            'is_open_price' => (bool) ($item['is_open_price'] ?? false),
                        ]);
                    }

                    foreach ($payload['settlements'] as $settlement) {
                        $record = RefundSettlement::create([
                            'id' => $settlement['id'],
                            'refund_id' => $refund->id,
                            'refund_method' => mb_strtoupper($settlement['refund_method']),
                            'amount_centavos' => $settlement['amount_centavos'],
                            'settlement_state' => $settlement['settlement_state'] ?? 'PENDING',
                            'confirmed_at' => ($settlement['settlement_state'] ?? 'PENDING') === 'CONFIRMED'
                                ? now()
                                : null,
                            'created_at' => now(),
                        ]);
                        if ($record->refund_method === 'CASH'
                            && $record->settlement_state === 'CONFIRMED') {
                            DrawerMovement::query()->firstOrCreate(
                                [
                                    'store_uuid' => $store->store_uuid,
                                    'event_key' => 'refund:'.$refund->id.':settlement:'.$record->id.':cash_out',
                                ],
                                [
                                    'store_id' => $store->id,
                                    'shift_id' => $refund->refund_shift_id,
                                    'movement_type' => 'REFUND_CASH_OUT',
                                    'amount_centavos' => -((int) $record->amount_centavos),
                                    'source_type' => 'REFUND',
                                    'source_id' => $refund->id,
                                    'authorized_by_user_id' => $refund->authorized_by_user_id,
                                    'authorized_by_role' => $refund->authorized_by_role,
                                    'reason' => $refund->reason,
                                    'created_at' => now(),
                                ],
                            );
                        }
                    }

                    return [
                        'id' => $refund->id,
                        'outcome' => 'ACCEPTED',
                    ];
                });
            } catch (\DomainException) {
                $result = [
                    'id' => $payload['id'],
                    'outcome' => 'FORBIDDEN_STORE_MISMATCH',
                    'code' => 'FORBIDDEN',
                ];
            } catch (ValidationException $exception) {
                $result = [
                    'id' => $payload['id'],
                    'outcome' => 'VALIDATION_ERROR',
                    'code' => 'VALIDATION_ERROR',
                    'details' => $exception->errors(),
                ];
            }
            $results[] = $result;
        }

        $rejected = collect($results)->whereIn('outcome', ['VALIDATION_ERROR', 'FORBIDDEN_STORE_MISMATCH'])->count();

        return response()->json([
            'data' => [
                'summary' => [
                    'accepted' => collect($results)->whereIn('outcome', ['ACCEPTED', 'ALREADY_SYNCED'])->count(),
                    'rejected' => $rejected,
                ],
                'results' => $results,
            ],
        ], $rejected > 0 ? 207 : 200);
    }
}
