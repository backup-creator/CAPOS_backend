<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PointsCustomer;
use App\Models\PointsLoyaltyTransaction;
use App\Services\StoreAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class MobilePointsLoyaltyController extends Controller
{
    public function sync(Request $request, StoreAccessService $storeAccess): JsonResponse
    {
        $data = $request->validate([
            'store_uuid' => ['required', 'uuid'],
            'transactions' => ['required', 'array', 'min:1'],
            'transactions.*.event_key' => ['required', 'string', 'max:191'],
            'transactions.*.customer_id' => ['required', 'string', 'max:191'],
            'transactions.*.customer_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'transactions.*.phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'transactions.*.sale_id' => ['sometimes', 'nullable', 'string', 'max:191'],
            'transactions.*.refund_id' => ['sometimes', 'nullable', 'string', 'max:191'],
            'transactions.*.transaction_type' => ['required', 'in:EARN,REDEEM,VOID_REVERSAL,REFUND_CLAWBACK,MANUAL_ADJUST'],
            'transactions.*.points_delta' => ['required', 'integer', 'not_in:0'],
            'transactions.*.balance_after' => ['required', 'integer'],
            'transactions.*.authorized_by_user_id' => ['sometimes', 'nullable', 'integer'],
            'transactions.*.authorized_by_role' => ['sometimes', 'nullable', 'string', 'max:40'],
            'transactions.*.reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $store = $storeAccess->storesFor($request->user())
            ->where('store_uuid', $data['store_uuid'])
            ->first();
        if (! $store) {
            abort(403, 'The store_uuid does not belong to the authenticated tenant.');
        }

        $results = [];
        foreach ($data['transactions'] as $transaction) {
            try {
                $result = DB::transaction(function () use ($store, $transaction): array {
                    $existing = PointsLoyaltyTransaction::query()
                        ->where('store_uuid', $store->store_uuid)
                        ->where('event_key', $transaction['event_key'])
                        ->first();
                    if ($existing) {
                        $identical = (int) $existing->points_delta === (int) $transaction['points_delta']
                            && (int) $existing->balance_after === (int) $transaction['balance_after']
                            && $existing->transaction_type === $transaction['transaction_type'];
                        if (! $identical) {
                            throw new ConflictHttpException('Points loyalty event replay conflicts with committed data.');
                        }

                        return ['event_key' => $existing->event_key, 'outcome' => 'ALREADY_SYNCED'];
                    }

                    $customer = PointsCustomer::query()->whereKey($transaction['customer_id'])->first();
                    if ($customer && (int) $customer->store_id !== (int) $store->id) {
                        throw ValidationException::withMessages([
                            'customer_id' => ['The customer identifier is not available for the selected store.'],
                        ]);
                    }

                    $customer ??= PointsCustomer::query()->firstOrCreate([
                        'id' => $transaction['customer_id'],
                        'store_id' => $store->id,
                        'store_uuid' => $store->store_uuid,
                    ], [
                        'name' => $transaction['customer_name'] ?? 'Mobile Member',
                        'phone' => $transaction['phone'] ?? null,
                        'points_balance' => 0,
                    ]);

                    $expectedBalance = (int) $customer->points_balance + (int) $transaction['points_delta'];
                    if ($expectedBalance !== (int) $transaction['balance_after']) {
                        throw ValidationException::withMessages([
                            'balance_after' => ['The points balance does not match the transaction delta.'],
                        ]);
                    }

                    PointsLoyaltyTransaction::create([
                        'store_id' => $store->id,
                        'store_uuid' => $store->store_uuid,
                        'event_key' => $transaction['event_key'],
                        'points_customer_id' => $customer->id,
                        'sale_id' => $transaction['sale_id'] ?? null,
                        'refund_id' => $transaction['refund_id'] ?? null,
                        'transaction_type' => $transaction['transaction_type'],
                        'points_delta' => $transaction['points_delta'],
                        'balance_after' => $transaction['balance_after'],
                        'authorized_by_user_id' => $transaction['authorized_by_user_id'] ?? null,
                        'authorized_by_role' => $transaction['authorized_by_role'] ?? null,
                        'reason' => $transaction['reason'] ?? null,
                        'created_at' => now(),
                    ]);
                    $customer->update(['points_balance' => $transaction['balance_after']]);

                    return ['event_key' => $transaction['event_key'], 'outcome' => 'ACCEPTED'];
                });
            } catch (ConflictHttpException) {
                $result = [
                    'event_key' => $transaction['event_key'],
                    'outcome' => 'CONFLICT',
                    'code' => 'CONFLICT',
                ];
            } catch (ValidationException $exception) {
                $result = [
                    'event_key' => $transaction['event_key'],
                    'outcome' => 'VALIDATION_ERROR',
                    'code' => 'VALIDATION_ERROR',
                    'details' => $exception->errors(),
                ];
            }
            $results[] = $result;
        }

        $rejected = collect($results)->whereIn('outcome', ['CONFLICT', 'VALIDATION_ERROR'])->count();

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
