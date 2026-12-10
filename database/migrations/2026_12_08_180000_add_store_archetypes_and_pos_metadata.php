<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_settings', function (Blueprint $table) {
            $table->json('enabled_modules')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->decimal('commission_rate', 5, 2)->default(0);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('batch_number')->nullable();
            $table->date('expiry_date')->nullable();
            $table->index(['tenant_id', 'expiry_date']);
        });

        Schema::table('inventory_logs', function (Blueprint $table) {
            $table->string('batch_number')->nullable();
            $table->date('expiry_date')->nullable();
            $table->index(['tenant_id', 'expiry_date']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->string('order_type')->nullable();
            $table->string('table_label', 100)->nullable();
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('assigned_staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('service_status')->nullable();
            $table->text('item_note')->nullable();
            $table->decimal('commission_amount', 12, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_staff_id');
            $table->dropColumn(['service_status', 'item_note', 'commission_amount']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn(['order_type', 'table_label']);
        });

        Schema::table('inventory_logs', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'expiry_date']);
            $table->dropColumn(['batch_number', 'expiry_date']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'expiry_date']);
            $table->dropColumn(['batch_number', 'expiry_date']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('commission_rate');
        });

        Schema::table('store_settings', function (Blueprint $table) {
            $table->dropColumn('enabled_modules');
        });
    }
};
