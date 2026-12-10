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
        $now = now();
        $tables = [
            'users',
            'store_settings',
            'categories',
            'products',
            'product_variants',
            'modifiers',
            'shifts',
            'cash_movements',
            'sales',
            'sale_items',
            'payments',
            'inventory_logs',
            'product_modifier',
        ];
        $hasLegacyData = collect($tables)->contains(fn (string $tableName): bool => DB::table($tableName)->exists());
        $tenantId = $hasLegacyData ? DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Imported POS Workspace',
            'slug' => 'imported-pos-'.Str::lower(Str::random(8)),
            'status' => 'active',
            'store_mode' => 'retail',
            'storage_used_bytes' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]) : null;

        foreach (['store_settings', 'product_modifier'] as $tableName) {
            if (! Schema::hasColumn($tableName, 'created_at')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->timestamp('created_at')->nullable();
                });
            }
        }
        if (! Schema::hasColumn('product_modifier', 'updated_at')) {
            Schema::table('product_modifier', function (Blueprint $table) {
                $table->timestamp('updated_at')->nullable();
            });
        }

        foreach ($tables as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->foreignId('tenant_id')->nullable()->constrained('tenants')->restrictOnDelete();
                $table->index(['tenant_id', 'created_at']);
            });

            if ($tenantId !== null) {
                DB::table($tableName)->whereNull('tenant_id')->update([
                    'tenant_id' => $tenantId,
                    ...($tableName === 'product_modifier' ? ['created_at' => $now, 'updated_at' => $now] : []),
                ]);
            }
        }

        if (Schema::hasIndex('categories', 'categories_slug_unique')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->dropUnique('categories_slug_unique');
            });
        }

        Schema::table('categories', function (Blueprint $table) {
            $table->unique(['tenant_id', 'slug']);
        });

        DB::table('users')->where('role', 'owner')->update(['role' => 'tenant_admin']);
        DB::table('users')->whereIn('role', ['manager', 'cashier'])->update(['role' => 'tenant_user']);
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'slug']);
        });

        foreach ([
            'product_modifier',
            'inventory_logs',
            'payments',
            'sale_items',
            'sales',
            'cash_movements',
            'shifts',
            'modifiers',
            'product_variants',
            'products',
            'categories',
            'store_settings',
            'users',
        ] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->dropIndex([$tableName === 'product_modifier' ? 'tenant_id' : 'tenant_id', 'created_at']);
                $table->dropConstrainedForeignId('tenant_id');
            });
        }

        Schema::table('store_settings', function (Blueprint $table) {
            $table->dropColumn('created_at');
        });
        Schema::table('product_modifier', function (Blueprint $table) {
            $table->dropColumn(['created_at', 'updated_at']);
        });
    }
};
