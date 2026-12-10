<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->unsignedInteger('loyalty_balance_after')->nullable();
            $table->unsignedInteger('loyalty_stamps_earned')->default(0);
            $table->unsignedInteger('loyalty_stamps_redeemed')->default(0);
            $table->unsignedInteger('loyalty_stamps_required')->nullable();
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->string('unit_name', 40)->nullable();
            $table->date('expiry_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn(['unit_name', 'expiry_date']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn([
                'loyalty_balance_after',
                'loyalty_stamps_earned',
                'loyalty_stamps_redeemed',
                'loyalty_stamps_required',
            ]);
        });
    }
};
