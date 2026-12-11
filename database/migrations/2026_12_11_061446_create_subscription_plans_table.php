<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->unsignedBigInteger('monthly_price_centavos')->default(0);
            $table->unsignedBigInteger('annual_price_centavos')->default(0);
            $table->unsignedSmallInteger('trial_days')->default(0);
            $table->json('limits_json');
            $table->json('features_json');
            $table->string('sla_target')->nullable();
            $table->string('support_tier');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscription_plans');
    }
};
