<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Store;
use Illuminate\Support\Facades\DB;

class StoreInventoryService
{
    /**
     * @return array<int, float>
     */
    public function stockLevelsFor(Store $store): array
    {
        $productStocks = Product::query()
            ->where('tenant_id', $store->tenant_id)
            ->pluck('stock_qty', 'id');
        $storeStocks = DB::table('store_inventories')
            ->where('tenant_id', $store->tenant_id)
            ->where('store_id', $store->id)
            ->pluck('stock_qty', 'product_id');
        $assignedStocks = DB::table('store_inventories')
            ->where('tenant_id', $store->tenant_id)
            ->select('product_id')
            ->selectRaw('SUM(stock_qty) as stock_qty')
            ->groupBy('product_id')
            ->pluck('stock_qty', 'product_id');
        $primaryStoreId = Store::query()
            ->where('tenant_id', $store->tenant_id)
            ->orderBy('id')
            ->value('id');

        $stockLevels = [];
        foreach ($productStocks as $productId => $aggregateStock) {
            if ($storeStocks->has($productId)) {
                $stockLevels[(int) $productId] = (float) $storeStocks->get($productId);
            } elseif ((int) $primaryStoreId === (int) $store->id) {
                $stockLevels[(int) $productId] = (float) $aggregateStock
                    - (float) $assignedStocks->get($productId, 0);
            } else {
                $stockLevels[(int) $productId] = 0.0;
            }
        }

        return $stockLevels;
    }

    public function stockFor(Store $store, int $productId): float
    {
        $stock = DB::table('store_inventories')
            ->where('tenant_id', $store->tenant_id)
            ->where('store_id', $store->id)
            ->where('product_id', $productId)
            ->value('stock_qty');

        if ($stock !== null) {
            return (float) $stock;
        }

        $primaryStoreId = Store::query()
            ->where('tenant_id', $store->tenant_id)
            ->orderBy('id')
            ->value('id');

        if ((int) $primaryStoreId !== (int) $store->id) {
            return 0;
        }

        $aggregateStock = (float) (Product::query()
            ->where('tenant_id', $store->tenant_id)
            ->whereKey($productId)
            ->value('stock_qty') ?? 0);
        $assignedStock = (float) DB::table('store_inventories')
            ->where('tenant_id', $store->tenant_id)
            ->where('product_id', $productId)
            ->sum('stock_qty');

        return $aggregateStock - $assignedStock;
    }

    public function change(Product $product, Store $store, float $quantityChange): float
    {
        abort_unless((int) $product->tenant_id === (int) $store->tenant_id, 404);
        $initialStock = $this->stockFor($store, (int) $product->id);

        return DB::transaction(function () use ($product, $store, $quantityChange, $initialStock): float {
            DB::table('store_inventories')->insertOrIgnore([
                'tenant_id' => $store->tenant_id,
                'store_id' => $store->id,
                'product_id' => $product->id,
                'stock_qty' => $initialStock,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $inventory = DB::table('store_inventories')
                ->where('tenant_id', $store->tenant_id)
                ->where('store_id', $store->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();
            $newQuantity = (float) $inventory->stock_qty + $quantityChange;

            DB::table('store_inventories')
                ->where('id', $inventory->id)
                ->update(['stock_qty' => $newQuantity, 'updated_at' => now()]);

            $product->increment('stock_qty', $quantityChange);

            return $newQuantity;
        });
    }
}
