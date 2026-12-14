<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_programs', function (Blueprint $table): void {
            $table->string('program_type')->default('stamps');
            $table->decimal('spend_per_point', 10, 2)->default(100);
            $table->decimal('point_value_php', 10, 2)->default(1);
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->unsignedInteger('points_balance')->default(0);
            $table->unsignedInteger('lifetime_points')->default(0);
        });

        Schema::table('loyalty_transactions', function (Blueprint $table): void {
            $table->integer('points_delta')->default(0);
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->string('loyalty_program_type')->nullable();
            $table->unsignedInteger('loyalty_points_earned')->default(0);
            $table->unsignedInteger('loyalty_points_redeemed')->default(0);
            $table->unsignedInteger('loyalty_points_balance_after')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->dropColumn([
                'loyalty_program_type',
                'loyalty_points_earned',
                'loyalty_points_redeemed',
                'loyalty_points_balance_after',
            ]);
        });

        Schema::table('loyalty_transactions', function (Blueprint $table): void {
            $table->dropColumn('points_delta');
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn(['points_balance', 'lifetime_points']);
        });

        Schema::table('loyalty_programs', function (Blueprint $table): void {
            $table->dropColumn(['program_type', 'spend_per_point', 'point_value_php']);
        });
    }
};
