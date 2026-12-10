<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('drawer_movements')) {
            Schema::create('drawer_movements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                $table->char('store_uuid', 36);
                $table->string('shift_id', 191);
                $table->string('event_key', 191);
                $table->string('movement_type', 30);
                $table->bigInteger('amount_centavos');
                $table->string('source_type', 30);
                $table->string('source_id', 191);
                $table->unsignedBigInteger('authorized_by_user_id')->nullable();
                $table->string('authorized_by_role', 40)->nullable();
                $table->text('reason')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['store_uuid', 'event_key'], 'drawer_store_event_unique');
                $table->index(['store_id', 'shift_id']);
            });
        }

        if (! Schema::hasTable('sale_refunds')) {
            Schema::create('sale_refunds', function (Blueprint $table) {
                $table->string('id', 191)->primary();
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                $table->char('store_uuid', 36);
                $table->string('original_sale_id', 191);
                $table->string('refund_shift_id', 191);
                $table->unsignedBigInteger('total_refund_centavos');
                $table->text('reason');
                $table->unsignedBigInteger('authorized_by_user_id');
                $table->string('authorized_by_role', 40);
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['store_uuid', 'id'], 'refund_store_id_unique');
                $table->index(['store_id', 'original_sale_id']);
            });
        }

        if (! Schema::hasTable('sale_refund_items')) {
            Schema::create('sale_refund_items', function (Blueprint $table) {
                $table->id();
                $table->string('refund_id', 191);
                $table->foreign('refund_id')->references('id')->on('sale_refunds')->restrictOnDelete();
                $table->string('sale_item_id', 191);
                $table->unsignedBigInteger('product_id')->nullable();
                $table->unsignedBigInteger('variant_id')->nullable();
                $table->decimal('quantity', 12, 4);
                $table->unsignedBigInteger('refund_amount_centavos');
                $table->string('stock_disposition', 20);
                $table->boolean('is_open_price')->default(false);
                $table->index(['refund_id', 'sale_item_id']);
            });
        }

        if (! Schema::hasTable('refund_settlements')) {
            Schema::create('refund_settlements', function (Blueprint $table) {
                $table->string('id', 191)->primary();
                $table->string('refund_id', 191);
                $table->foreign('refund_id')->references('id')->on('sale_refunds')->restrictOnDelete();
                $table->string('refund_method', 30);
                $table->unsignedBigInteger('amount_centavos');
                $table->string('settlement_state', 20)->default('PENDING');
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['refund_id', 'settlement_state']);
            });
        }

        if (! Schema::hasTable('points_customers')) {
            Schema::create('points_customers', function (Blueprint $table) {
                $table->string('id', 191)->primary();
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                $table->char('store_uuid', 36);
                $table->string('name');
                $table->string('phone', 40)->nullable();
                $table->string('member_code', 191)->nullable();
                $table->integer('points_balance')->default(0);
                $table->timestamps();
                $table->index(['store_uuid', 'phone']);
                $table->index(['store_uuid', 'member_code']);
            });
        }

        if (! Schema::hasTable('points_loyalty_transactions')) {
            Schema::create('points_loyalty_transactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->restrictOnDelete();
                $table->char('store_uuid', 36);
                $table->string('event_key', 191);
                $table->string('points_customer_id', 191);
                $table->foreign('points_customer_id')->references('id')->on('points_customers')->restrictOnDelete();
                $table->string('sale_id', 191)->nullable();
                $table->string('refund_id', 191)->nullable();
                $table->string('transaction_type', 30);
                $table->integer('points_delta');
                $table->integer('balance_after');
                $table->unsignedBigInteger('authorized_by_user_id')->nullable();
                $table->string('authorized_by_role', 40)->nullable();
                $table->text('reason')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['store_uuid', 'event_key'], 'points_store_event_unique');
                $table->index(['store_id', 'points_customer_id']);
            });
        }

        if (! Schema::hasTable('license_public_keys')) {
            Schema::create('license_public_keys', function (Blueprint $table) {
                $table->string('key_id', 191)->primary();
                $table->text('public_key_base64');
                $table->string('status', 20);
                $table->timestamp('valid_from')->useCurrent();
                $table->timestamp('retired_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('license_signing_requests')) {
            Schema::create('license_signing_requests', function (Blueprint $table) {
                $table->id();
                $table->char('store_uuid', 36);
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->string('tier', 20)->default('PRO');
                $table->string('licensee')->nullable();
                $table->unsignedInteger('duration_days')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->string('status', 30)->default('PENDING_SIGNATURE');
                $table->text('signed_token')->nullable();
                $table->char('replaced_store_uuid', 36)->nullable();
                $table->unsignedBigInteger('requested_by_user_id');
                $table->string('verified_by_key_id', 191)->nullable();
                $table->timestamps();
                $table->index(['store_uuid', 'status']);
            });
        }

        if (! Schema::hasTable('capos_migration_metadata')) {
            Schema::create('capos_migration_metadata', function (Blueprint $table) {
                $table->string('key', 191)->primary();
                $table->json('value');
                $table->timestamps();
            });
        }

        foreach (['sales', 'shifts', 'sale_refunds', 'drawer_movements', 'points_customers', 'points_loyalty_transactions', 'pos_cart_void_logs'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'store_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->foreignId('store_id')->nullable()->constrained('stores')->restrictOnDelete();
                });
            }
        }

        if (Schema::hasTable('stock_movements') && ! Schema::hasColumn('stock_movements', 'store_id')) {
            Schema::table('stock_movements', function (Blueprint $table) {
                $table->foreignId('store_id')->nullable()->constrained('stores')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('capos_migration_metadata');
        Schema::dropIfExists('license_signing_requests');
        Schema::dropIfExists('license_public_keys');
        Schema::dropIfExists('points_loyalty_transactions');
        Schema::dropIfExists('points_customers');
        Schema::dropIfExists('refund_settlements');
        Schema::dropIfExists('sale_refund_items');
        Schema::dropIfExists('sale_refunds');
        Schema::dropIfExists('drawer_movements');
    }
};
