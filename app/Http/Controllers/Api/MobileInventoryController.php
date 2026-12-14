<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryLog;
use App\Models\Product;
use App\Models\StoreSetting;
use App\Services\StoreAccessService;
use App\Services\StoreInventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MobileInventoryController extends Controller
{
    public function adjust(
        Request $request,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ): JsonResponse {
        $this->authorizeStockManagement($request);
        $data = $request->validate([
            'store_uuid' => ['required', 'uuid'],
            'product_id' => ['required', 'integer'],
            'type' => ['required', Rule::in(['stock_in', 'stock_out', 'set', 'damage', 'spoilage', 'adjustment'])],
            'quantity' => ['required', 'numeric', 'min:0'],
            'direction' => ['required_if:type,adjustment', 'nullable', Rule::in(['in', 'out'])],
            'reason' => ['required', 'string', 'max:1000'],
            'batch_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'expiry_date' => ['sometimes', 'nullable', 'date'],
        ]);
        if ($data['type'] !== 'set' && (float) $data['quantity'] <= 0) {
            throw ValidationException::withMessages([
                'quantity' => ['The quantity must be greater than zero for this adjustment type.'],
            ]);
        }

        $store = $storeAccess->storesFor($request->user())
            ->where('store_uuid', $data['store_uuid'])
            ->firstOrFail();

        if (! in_array('specialty_expiry', StoreSetting::query()->first()?->enabled_modules ?? [], true)
            && (($data['batch_number'] ?? null) !== null || ($data['expiry_date'] ?? null) !== null)) {
            throw ValidationException::withMessages([
                'batch_number' => ['Batch and expiry tracking is not enabled for this workspace.'],
            ]);
        }

        $result = DB::transaction(function () use ($data, $inventory, $request, $store): array {
            $product = Product::query()->lockForUpdate()->findOrFail($data['product_id']);
            $stockBefore = $inventory->stockFor($store, (int) $product->id);
            $quantity = (float) $data['quantity'];
            $change = match ($data['type']) {
                'stock_in' => $quantity,
                'stock_out', 'damage', 'spoilage' => -$quantity,
                'set' => $quantity - $stockBefore,
                'adjustment' => ($data['direction'] ?? 'out') === 'in' ? $quantity : -$quantity,
            };

            if ($stockBefore + $change < 0) {
                throw ValidationException::withMessages([
                    'quantity' => ['The movement cannot reduce stock below zero.'],
                ]);
            }

            $stockAfter = $inventory->change($product, $store, $change);
            $log = InventoryLog::query()->create([
                'store_id' => $store->id,
                'product_id' => $product->id,
                'user_id' => $request->user()->id,
                'type' => $data['type'],
                'qty_change' => $change,
                'qty_after' => $stockAfter,
                'notes' => $data['reason'],
                'batch_number' => $data['batch_number'] ?? null,
                'expiry_date' => $data['expiry_date'] ?? null,
            ]);

            return [
                'product_id' => (int) $product->id,
                'store_uuid' => $store->store_uuid,
                'stock_qty' => $stockAfter,
                'inventory_log' => $log->only([
                    'id', 'type', 'qty_change', 'qty_after', 'notes', 'batch_number', 'expiry_date',
                ]),
            ];
        });

        return response()->json($result);
    }

    private function authorizeStockManagement(Request $request): void
    {
        abort_unless(in_array($request->user()->role, ['tenant_admin', 'manager'], true), 403);
    }
}
