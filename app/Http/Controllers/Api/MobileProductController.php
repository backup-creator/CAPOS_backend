<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryLog;
use App\Models\Product;
use App\Models\Store;
use App\Models\Tenant;
use App\Services\SaaS\PlanEntitlementService;
use App\Services\StoreAccessService;
use App\Services\StoreInventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MobileProductController extends Controller
{
    public function store(
        Request $request,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
        PlanEntitlementService $entitlements,
    ): JsonResponse {
        $this->authorizeCatalogManagement($request);
        $data = $request->validate($this->rules($request, creating: true));
        $store = $this->authorizedStore($storeAccess, $request, $data['store_uuid'] ?? null);
        $startingStock = (float) ($data['stock_qty'] ?? 0);

        if ($startingStock > 0 && $store === null) {
            throw ValidationException::withMessages([
                'store_uuid' => ['Select an authorized store when entering initial stock.'],
            ]);
        }

        $attributes = $this->productAttributes($data, creating: true);
        if ($attributes['is_active']) {
            $this->assertActiveSkuCapacity($request, $entitlements);
        }

        $product = DB::transaction(function () use ($attributes, $inventory, $request, $startingStock, $store): Product {
            $product = Product::query()->create([...$attributes, 'stock_qty' => 0]);

            if ($store !== null) {
                $storeStock = $inventory->change($product, $store, $startingStock);
                if ($startingStock > 0) {
                    InventoryLog::query()->create([
                        'store_id' => $store->id,
                        'product_id' => $product->id,
                        'user_id' => $request->user()->id,
                        'type' => 'adjustment',
                        'qty_change' => $startingStock,
                        'qty_after' => $storeStock,
                        'notes' => 'Initial stock entered when product was created.',
                    ]);
                }
            }

            return $product;
        });

        return response()->json([
            'product' => $this->productPayload($product->refresh(), $store, $inventory),
        ], 201);
    }

    public function update(
        Request $request,
        int $product,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
        PlanEntitlementService $entitlements,
    ): JsonResponse {
        $this->authorizeCatalogManagement($request);
        $product = Product::query()->findOrFail($product);
        $data = $request->validate($this->rules($request, creating: false));
        $store = $this->authorizedStore($storeAccess, $request, $data['store_uuid'] ?? null);
        $attributes = $this->productAttributes($data, creating: false);
        if (! $product->is_active && ($attributes['is_active'] ?? false)) {
            $this->assertActiveSkuCapacity($request, $entitlements);
        }
        $product->update($attributes);

        return response()->json([
            'product' => $this->productPayload($product->refresh(), $store, $inventory),
        ]);
    }

    public function destroy(Request $request, int $product): JsonResponse
    {
        $this->authorizeCatalogManagement($request);
        $product = Product::query()->findOrFail($product);
        $product->delete();

        return response()->json(['message' => 'Product archived.']);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(Request $request, bool $creating): array
    {
        return [
            'store_uuid' => ['sometimes', 'nullable', 'uuid'],
            'category_id' => [
                'sometimes',
                'nullable',
                Rule::exists('categories', 'id')->where('tenant_id', $request->user()->tenant_id),
            ],
            'name' => $creating
                ? ['required', 'string', 'max:255']
                : ['sometimes', 'required', 'string', 'max:255'],
            'sku' => ['sometimes', 'nullable', 'string', 'max:255'],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:255'],
            'cost_price' => ['sometimes', 'numeric', 'min:0'],
            'selling_price' => [$creating ? 'required' : 'sometimes', 'numeric', 'min:0'],
            'stock_qty' => [$creating ? 'sometimes' : 'prohibited', 'numeric', 'min:0'],
            'low_stock_threshold' => ['sometimes', 'numeric', 'min:0'],
            'reorder_level' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'unit_name' => ['sometimes', 'string', 'max:40'],
            'purchase_unit_name' => ['sometimes', 'nullable', 'string', 'max:40'],
            'units_per_purchase' => ['sometimes', 'numeric', 'gt:0'],
            'has_variants' => ['sometimes', 'boolean'],
            'track_inventory' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'batch_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'expiry_date' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'tax_category' => ['sometimes', 'nullable', Rule::in(['standard', 'exempt', 'zero_rated'])],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function productAttributes(array $data, bool $creating): array
    {
        unset($data['store_uuid'], $data['stock_qty']);
        $attributes = $data;

        if (array_key_exists('reorder_level', $attributes) && $attributes['reorder_level'] !== null) {
            $attributes['low_stock_threshold'] = $attributes['reorder_level'];
        } elseif (array_key_exists('low_stock_threshold', $attributes)) {
            $attributes['reorder_level'] = $attributes['low_stock_threshold'];
        } elseif ($creating) {
            $attributes['low_stock_threshold'] = 5;
            $attributes['reorder_level'] = 5;
        }

        if ($creating) {
            $attributes += [
                'cost_price' => 0,
                'unit_name' => 'pcs',
                'units_per_purchase' => 1,
                'has_variants' => false,
                'track_inventory' => true,
                'is_active' => true,
            ];
        }

        return $attributes;
    }

    private function authorizedStore(
        StoreAccessService $storeAccess,
        Request $request,
        ?string $storeUuid,
    ): ?Store {
        if ($storeUuid === null) {
            return null;
        }

        return $storeAccess->storesFor($request->user())
            ->where('store_uuid', $storeUuid)
            ->firstOrFail();
    }

    private function authorizeCatalogManagement(Request $request): void
    {
        abort_unless(in_array($request->user()->role, ['tenant_admin', 'manager'], true), 403);
    }

    private function assertActiveSkuCapacity(
        Request $request,
        PlanEntitlementService $entitlements,
    ): void {
        $tenant = Tenant::query()->findOrFail((int) $request->user()->tenant_id);
        $violation = $entitlements->limitViolation($tenant, 'max_skus');

        if ($violation === null) {
            return;
        }

        $limit = $violation['error']['limit_value'];
        $planName = $entitlements->plan($tenant)['name'];
        throw ValidationException::withMessages([
            'sku_limit' => [
                "{$planName} allows up to {$limit} active SKUs. Upgrade the workspace plan to create or activate more products.",
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function productPayload(
        Product $product,
        ?Store $store,
        StoreInventoryService $inventory,
    ): array {
        return [
            ...$product->only([
                'id', 'category_id', 'name', 'sku', 'barcode', 'cost_price', 'selling_price',
                'track_inventory', 'low_stock_threshold', 'reorder_level', 'is_active',
            ]),
            'stock_qty' => $store
                ? $inventory->stockFor($store, (int) $product->id)
                : (float) $product->stock_qty,
            'store_uuid' => $store?->store_uuid,
        ];
    }
}
