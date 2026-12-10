<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('phone');
            $table->unsignedInteger('stamps_balance')->default(0);
            $table->unsignedInteger('lifetime_stamps')->default(0);
            $table->unsignedInteger('total_visits')->default(0);
            $table->timestamp('privacy_consent_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'phone']);
            $table->index(['tenant_id', 'name']);
        });

        Schema::create('loyalty_programs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->restrictOnDelete();
            $table->boolean('is_enabled')->default(false);
            $table->string('program_name')->default('Cafe Stamp Card');
            $table->unsignedInteger('stamps_required')->default(10);
            $table->string('reward_type')->default('fixed_discount');
            $table->decimal('reward_value', 10, 2)->default(120);
            $table->json('qualifying_category_ids')->nullable();
            $table->timestamps();
        });

        Schema::create('loyalty_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type');
            $table->integer('stamps_delta');
            $table->string('notes')->nullable();
            $table->timestamps();
            $table->unique(['sale_id', 'type']);
            $table->index(['tenant_id', 'customer_id', 'created_at']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->after('cashier_id')->constrained()->nullOnDelete();
            $table->decimal('loyalty_discount_php', 10, 2)->default(0)->after('discount_amount');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('customer_id');
            $table->dropColumn('loyalty_discount_php');
        });

        Schema::dropIfExists('loyalty_transactions');
        Schema::dropIfExists('loyalty_programs');
        Schema::dropIfExists('customers');
    }
};
