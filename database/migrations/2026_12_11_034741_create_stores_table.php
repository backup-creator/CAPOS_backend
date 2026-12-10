<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stores')) {
            Schema::create('stores', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->char('store_uuid', 36)->unique();
                $table->string('name');
                $table->string('tax_regime', 20)->default('NON_VAT');
                $table->decimal('vat_rate', 5, 2)->default(12);
                $table->boolean('vat_registered')->default(false);
                $table->boolean('allow_negative_stock')->default(false);
                $table->boolean('require_pin_for_line_void')->default(true);
                $table->timestamps();
            });
        }

        foreach (['shifts', 'sales', 'pos_cart_void_logs'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'store_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->foreignId('store_id')->nullable()->after('id')->constrained('stores')->restrictOnDelete();
                });
            }
        }

        if (Schema::hasTable('stock_movements') && ! Schema::hasColumn('stock_movements', 'store_id')) {
            Schema::table('stock_movements', function (Blueprint $table) {
                $table->foreignId('store_id')->nullable()->constrained('stores')->restrictOnDelete();
            });
        }

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("
                ALTER TABLE stores
                ADD CONSTRAINT stores_tax_regime_check
                CHECK (tax_regime IN ('VAT_REGISTERED','NON_VAT','PERCENTAGE_TAX'))
            ");
        }
    }

    public function down(): void
    {
        foreach (['stock_movements', 'pos_cart_void_logs', 'sales', 'shifts'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'store_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropConstrainedForeignId('store_id');
                });
            }
        }
        Schema::dropIfExists('stores');
    }
};
