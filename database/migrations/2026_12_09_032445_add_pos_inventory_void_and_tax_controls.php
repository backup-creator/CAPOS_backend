<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_settings', function (Blueprint $table): void {
            $table->boolean('allow_negative_stock')->default(false);
            $table->boolean('require_pin_for_line_void')->default(false);
            $table->boolean('vat_registered')->default(false);
            $table->decimal('vat_rate', 5, 2)->default(12);
        });

        DB::table('store_settings')
            ->whereIn('store_mode', ['retail', 'cafe', 'restaurant', 'service'])
            ->update(['allow_negative_stock' => true]);

        Schema::table('products', function (Blueprint $table): void {
            $table->string('tax_category', 20)->nullable()->after('selling_price');
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->foreignId('voided_by_user_id')->nullable()->after('voided_by')
                ->constrained('users')->nullOnDelete();
            $table->boolean('inventory_restored')->nullable()->after('voided_by_user_id');
            $table->boolean('voided_on_prior_shift')->default(false)->after('inventory_restored');
            $table->decimal('taxable_sales_total', 12, 2)->nullable();
            $table->decimal('vat_amount', 12, 2)->nullable();
            $table->decimal('vat_exempt_sales_total', 12, 2)->nullable();
            $table->decimal('zero_rated_sales_total', 12, 2)->nullable();
            $table->decimal('senior_pwd_discount_amount', 12, 2)->nullable();
        });

        DB::table('sales')
            ->where('status', 'voided')
            ->update(['voided_by_user_id' => DB::raw('voided_by'), 'inventory_restored' => true]);

        Schema::table('sale_items', function (Blueprint $table): void {
            $table->string('tax_category_snapshot', 20)->nullable()->after('line_total');
        });

        Schema::table('business_days', function (Blueprint $table): void {
            $table->decimal('voided_sales_total', 12, 2)->default(0);
            $table->unsignedInteger('cart_void_count')->default(0);
            $table->decimal('cart_void_total', 12, 2)->default(0);
            $table->decimal('taxable_sales_total', 12, 2)->default(0);
            $table->decimal('vat_amount_total', 12, 2)->default(0);
            $table->decimal('vat_exempt_sales_total', 12, 2)->default(0);
            $table->decimal('zero_rated_sales_total', 12, 2)->default(0);
            $table->decimal('senior_pwd_discount_total', 12, 2)->default(0);
        });

        Schema::create('pos_cart_void_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->uuid('uuid');
            $table->foreignId('business_day_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('cashier_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('authorized_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product_name');
            $table->decimal('qty_removed', 12, 2);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('amount_voided', 12, 2);
            $table->text('reason')->nullable();
            $table->string('action_type', 30);
            $table->timestamp('occurred_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'uuid']);
            $table->index(['tenant_id', 'business_day_id']);
            $table->index(['tenant_id', 'shift_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_cart_void_logs');

        Schema::table('business_days', function (Blueprint $table): void {
            $table->dropColumn([
                'voided_sales_total', 'cart_void_count', 'cart_void_total', 'taxable_sales_total',
                'vat_amount_total', 'vat_exempt_sales_total', 'zero_rated_sales_total', 'senior_pwd_discount_total',
            ]);
        });

        Schema::table('sale_items', function (Blueprint $table): void {
            $table->dropColumn('tax_category_snapshot');
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->dropForeign(['voided_by_user_id']);
            $table->dropColumn([
                'voided_by_user_id', 'inventory_restored', 'voided_on_prior_shift', 'taxable_sales_total',
                'vat_amount', 'vat_exempt_sales_total', 'zero_rated_sales_total', 'senior_pwd_discount_amount',
            ]);
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('tax_category');
        });

        Schema::table('store_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'allow_negative_stock', 'require_pin_for_line_void', 'vat_registered', 'vat_rate',
            ]);
        });
    }
};
