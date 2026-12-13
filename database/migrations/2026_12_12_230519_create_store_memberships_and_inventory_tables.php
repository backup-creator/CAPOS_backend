<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_user', function (Blueprint $table) {
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['store_id', 'user_id']);
            $table->index(['tenant_id', 'user_id']);
        });

        Schema::create('store_inventories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('stock_qty', 12, 2)->default(0);
            $table->timestamps();
            $table->unique(['store_id', 'product_id']);
            $table->index(['tenant_id', 'store_id', 'product_id']);
        });

        Schema::table('inventory_logs', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->after('id')->constrained('stores')->restrictOnDelete();
        });

        DB::table('tenants')->orderBy('id')->chunkById(100, function ($tenants): void {
            foreach ($tenants as $tenant) {
                $stores = DB::table('stores')
                    ->where('tenant_id', $tenant->id)
                    ->orderBy('id')
                    ->get();

                if ($stores->isEmpty()) {
                    $storeUuid = Str::isUuid((string) $tenant->uuid)
                        ? (string) $tenant->uuid
                        : (string) Str::uuid();
                    $storeId = DB::table('stores')->insertGetId([
                        'tenant_id' => $tenant->id,
                        'store_uuid' => $storeUuid,
                        'name' => $tenant->name,
                        'tax_regime' => 'NON_VAT',
                        'vat_rate' => 12,
                        'vat_registered' => false,
                        'allow_negative_stock' => false,
                        'require_pin_for_line_void' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $stores = collect([(object) ['id' => $storeId]]);
                }

                $primaryStore = $stores->first();
                DB::table('users')
                    ->where('tenant_id', $tenant->id)
                    ->orderBy('id')
                    ->chunkById(500, function ($users) use ($tenant, $primaryStore): void {
                        $now = now();
                        $memberships = $users->map(fn (object $user): array => [
                            'tenant_id' => $tenant->id,
                            'store_id' => $primaryStore->id,
                            'user_id' => $user->id,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ])->all();

                        if ($memberships !== []) {
                            DB::table('store_user')->insertOrIgnore($memberships);
                        }
                    });

                foreach (['shifts', 'sales', 'pos_cart_void_logs', 'stock_movements'] as $tableName) {
                    if (Schema::hasTable($tableName)
                        && Schema::hasColumn($tableName, 'tenant_id')
                        && Schema::hasColumn($tableName, 'store_id')) {
                        DB::table($tableName)
                            ->where('tenant_id', $tenant->id)
                            ->whereNull('store_id')
                            ->update(['store_id' => $primaryStore->id]);
                    }
                }

                if ($primaryStore) {
                    DB::table('products')
                        ->where('tenant_id', $tenant->id)
                        ->orderBy('id')
                        ->chunkById(500, function ($products) use ($tenant, $primaryStore): void {
                            $now = now();
                            $inventories = $products->map(fn (object $product): array => [
                                'tenant_id' => $tenant->id,
                                'store_id' => $primaryStore->id,
                                'product_id' => $product->id,
                                'stock_qty' => $product->stock_qty,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ])->all();

                            if ($inventories !== []) {
                                DB::table('store_inventories')->insertOrIgnore($inventories);
                            }
                        });

                    if (Schema::hasColumn('inventory_logs', 'tenant_id')) {
                        DB::table('inventory_logs')
                            ->where('tenant_id', $tenant->id)
                            ->whereNull('store_id')
                            ->update(['store_id' => $primaryStore->id]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('store_inventories')) {
            DB::table('products')->orderBy('id')->chunkById(500, function ($products): void {
                foreach ($products as $product) {
                    $totalStock = DB::table('store_inventories')
                        ->where('product_id', $product->id)
                        ->sum('stock_qty');
                    DB::table('products')
                        ->where('id', $product->id)
                        ->update(['stock_qty' => $totalStock]);
                }
            });
        }

        Schema::table('inventory_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('store_id');
        });

        Schema::dropIfExists('store_inventories');
        Schema::dropIfExists('store_user');
    }
};
