<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->unsignedInteger('z_reading_number')->nullable();
            $table->string('status')->default('open');
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('opened_at');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->decimal('opening_float_total', 12, 2)->default(0);
            $table->decimal('gross_sales', 12, 2)->default(0);
            $table->decimal('discounts_total', 12, 2)->default(0);
            $table->decimal('loyalty_discounts_total', 12, 2)->default(0);
            $table->decimal('net_sales', 12, 2)->default(0);
            $table->decimal('cash_total', 12, 2)->default(0);
            $table->decimal('gcash_total', 12, 2)->default(0);
            $table->decimal('maya_total', 12, 2)->default(0);
            $table->decimal('expected_cash_total', 12, 2)->default(0);
            $table->decimal('actual_cash_total', 12, 2)->default(0);
            $table->decimal('cash_variance_total', 12, 2)->default(0);
            $table->unsignedInteger('transactions_count')->default(0);
            $table->unsignedInteger('voided_count')->default(0);
            $table->string('first_receipt_no')->nullable();
            $table->string('last_receipt_no')->nullable();
            $table->decimal('cumulative_grand_total', 14, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'business_date']);
            $table->unique(['tenant_id', 'z_reading_number']);
            $table->index(['tenant_id', 'status', 'business_date']);
        });

        Schema::table('shifts', function (Blueprint $table): void {
            $table->foreignId('business_day_id')->nullable()->after('cashier_id')
                ->constrained('business_days')->nullOnDelete();
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->foreignId('business_day_id')->nullable()->after('shift_id')
                ->constrained('business_days')->nullOnDelete();
            $table->unsignedInteger('daily_order_no')->nullable()->after('order_number');
            $table->unique(['business_day_id', 'daily_order_no']);
            $table->index(['business_day_id', 'status', 'sold_at']);
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->dropUnique(['business_day_id', 'daily_order_no']);
            $table->dropIndex(['business_day_id', 'status', 'sold_at']);
            $table->dropConstrainedForeignId('business_day_id');
            $table->dropColumn('daily_order_no');
        });

        Schema::table('shifts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('business_day_id');
        });

        Schema::dropIfExists('business_days');
    }
};
