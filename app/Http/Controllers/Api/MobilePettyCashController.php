<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DrawerMovement;
use App\Models\Shift;
use App\Services\StoreAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MobilePettyCashController extends Controller
{
    public function sync(Request $request, StoreAccessService $storeAccess): JsonResponse
    {
        $data = $request->validate([
            'movements' => ['required', 'array', 'min:1'],
            'movements.*.id' => ['required', 'string', 'max:191'],
            'movements.*.store_uuid' => ['required', 'uuid'],
            'movements.*.shift_id' => ['required', 'string', 'max:191'],
            'movements.*.movement_type' => ['required', 'in:PETTY_CASH_IN,PETTY_CASH_OUT'],
            'movements.*.amount_centavos' => ['required', 'integer', 'not_in:0'],
            'movements.*.authorized_by_user_id' => ['required', 'integer'],
            'movements.*.authorized_by_role' => ['required', 'string', 'max:40'],
            'movements.*.reason' => ['required', 'string', 'max:1000'],
        ]);

        $results = [];
        foreach ($data['movements'] as $payload) {
            try {
                $result = DB::transaction(function () use ($request, $payload, $storeAccess): array {
                    $store = $storeAccess->storesFor($request->user())
                        ->where('store_uuid', $payload['store_uuid'])
                        ->first();
                    if (! $store) {
                        throw new \DomainException('FORBIDDEN_STORE_MISMATCH');
                    }
                    $shift = Shift::query()
                        ->where('uuid', $payload['shift_id'])
                        ->where('store_id', $store->id)
                        ->first();
                    if (! $shift || mb_strtolower($shift->status) !== 'open') {
                        throw ValidationException::withMessages([
                            'shift_id' => ['Petty cash requires an open shift.'],
                        ]);
                    }

                    $direction = $payload['movement_type'] === 'PETTY_CASH_IN' ? 'in' : 'out';
                    $eventKey = 'petty_cash:'.$payload['id'].':'.$direction;
                    $existing = DrawerMovement::query()
                        ->where('store_uuid', $store->store_uuid)
                        ->where('event_key', $eventKey)
                        ->first();
                    if ($existing) {
                        return ['id' => $payload['id'], 'outcome' => 'ALREADY_SYNCED'];
                    }

                    $amount = (int) $payload['amount_centavos'];
                    if ($payload['movement_type'] === 'PETTY_CASH_OUT') {
                        $amount = -abs($amount);
                    } else {
                        $amount = abs($amount);
                    }

                    DrawerMovement::create([
                        'store_id' => $store->id,
                        'store_uuid' => $store->store_uuid,
                        'shift_id' => $shift->uuid,
                        'event_key' => $eventKey,
                        'movement_type' => $payload['movement_type'],
                        'amount_centavos' => $amount,
                        'source_type' => 'PETTY_CASH',
                        'source_id' => $payload['id'],
                        'authorized_by_user_id' => $payload['authorized_by_user_id'],
                        'authorized_by_role' => $payload['authorized_by_role'],
                        'reason' => $payload['reason'],
                        'created_at' => now(),
                    ]);

                    return ['id' => $payload['id'], 'outcome' => 'ACCEPTED'];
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
