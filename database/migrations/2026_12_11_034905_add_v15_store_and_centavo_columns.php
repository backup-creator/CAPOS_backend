<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $columns = [
                'client_sale_id', 'tax_regime', 'sc_pwd_id', 'sc_pwd_name',
                'discount_authorized_by_user_id', 'discount_authorized_by_role', 'discount_reason',
                'void_authorized_by_user_id', 'void_authorized_by_role', 'void_reason',
            ];
            foreach ($columns as $column) {
                if (! Schema::hasColumn('sales', $column)) {
                    match ($column) {
                        'client_sale_id' => $table->string('client_sale_id', 191)->nullable(),
                        'tax_regime' => $table->string('tax_regime', 20)->nullable(),
                        'receipt_json' => $table->json('receipt_json')->nullable(),
                        default => $table->string($column, 191)->nullable(),
                    };
                }
            }
            if (! Schema::hasColumn('sales', 'gross_centavos')) {
                $table->unsignedBigInteger('gross_centavos')->nullable();
            }
            if (! Schema::hasColumn('sales', 'line_discount_centavos')) {
                $table->unsignedBigInteger('line_discount_centavos')->default(0);
            }
            if (! Schema::hasColumn('sales', 'allocated_cart_discount_centavos')) {
                $table->unsignedBigInteger('allocated_cart_discount_centavos')->default(0);
            }
            if (! Schema::hasColumn('sales', 'sc_pwd_discount_centavos')) {
                $table->unsignedBigInteger('sc_pwd_discount_centavos')->default(0);
            }
            if (! Schema::hasColumn('sales', 'vat_exempt_centavos')) {
                $table->unsignedBigInteger('vat_exempt_centavos')->default(0);
            }
            if (! Schema::hasColumn('sales', 'vat_amount_centavos')) {
                $table->unsignedBigInteger('vat_amount_centavos')->default(0);
            }
            if (! Schema::hasColumn('sales', 'net_centavos')) {
                $table->unsignedBigInteger('net_centavos')->nullable();
            }
            if (! Schema::hasColumn('sales', 'receipt_json')) {
                $table->json('receipt_json')->nullable();
            }
        });

        if (Schema::hasTable('sales')) {
            try {
                Schema::table('sales', function (Blueprint $table) {
                    $table->unique(['store_id', 'client_sale_id'], 'sales_store_client_sale_unique');
                });
            } catch (Throwable) {
            }
        }

        Schema::table('sale_items', function (Blueprint $table) {
            if (! Schema::hasColumn('sale_items', 'line_index')) {
                $table->unsignedInteger('line_index')->nullable();
            }
            if (! Schema::hasColumn('sale_items', 'is_open_price')) {
                $table->boolean('is_open_price')->default(false);
            }
            if (! Schema::hasColumn('sale_items', 'is_sc_pwd_eligible')) {
                $table->boolean('is_sc_pwd_eligible')->default(false);
            }
            foreach ([
                'gross_centavos',
                'line_discount_centavos',
                'allocated_cart_discount_centavos',
                'sc_pwd_discount_centavos',
                'vat_exempt_centavos',
                'vat_amount_centavos',
                'net_centavos',
            ] as $column) {
                if (! Schema::hasColumn('sale_items', $column)) {
                    $unsigned = $column === 'net_centavos' || $column === 'gross_centavos';
                    $unsigned
                        ? $table->unsignedBigInteger($column)->nullable()
                        : $table->unsignedBigInteger($column)->default(0);
                }
            }
            if (! Schema::hasColumn('sale_items', 'unit_cost_centavos')) {
                $table->unsignedBigInteger('unit_cost_centavos')->nullable();
            }
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable()->change();
            $table->decimal('quantity', 12, 4)->nullable()->change();
        });

        Schema::table('payments', function (Blueprint $table) {
            if (! Schema::hasColumn('payments', 'tender_method')) {
                $table->string('tender_method', 30)->nullable()->after('sale_id');
            }
            if (! Schema::hasColumn('payments', 'tendered_centavos')) {
                $table->unsignedBigInteger('tendered_centavos')->nullable();
            }
            if (! Schema::hasColumn('payments', 'applied_centavos')) {
                $table->unsignedBigInteger('applied_centavos')->nullable();
            }
            if (! Schema::hasColumn('payments', 'change_centavos')) {
                $table->unsignedBigInteger('change_centavos')->default(0);
            }
        });

        Schema::table('shifts', function (Blueprint $table) {
            if (! Schema::hasColumn('shifts', 'opening_float_cents')) {
                $table->unsignedBigInteger('opening_float_cents')->nullable();
            }
            if (! Schema::hasColumn('shifts', 'opening_float_event_key')) {
                $table->string('opening_float_event_key', 191)->nullable();
            }
            if (! Schema::hasColumn('shifts', 'z_snapshot_json')) {
                $table->json('z_snapshot_json')->nullable();
            }
            if (! Schema::hasColumn('shifts', 'is_v15_immutable')) {
                $table->boolean('is_v15_immutable')->default(true);
            }
        });
        if (Schema::hasColumn('shifts', 'status') && Schema::hasColumn('shifts', 'is_v15_immutable')) {
            DB::table('shifts')->where('status', 'closed')->update(['is_v15_immutable' => false]);
        }

        if (Schema::hasTable('shifts')) {
            try {
                Schema::table('shifts', function (Blueprint $table) {
                    $table->unique(['store_id', 'opening_float_event_key'], 'shifts_store_opening_float_unique');
                });
            } catch (Throwable) {
            }
        }

        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'cost_price_centavos')) {
                $table->unsignedBigInteger('cost_price_centavos')->nullable();
            }
            if (! Schema::hasColumn('products', 'reorder_level')) {
                $table->decimal('reorder_level', 12, 4)->nullable();
            }
            if (! Schema::hasColumn('products', 'is_sc_pwd_eligible')) {
                $table->boolean('is_sc_pwd_eligible')->default(false);
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('sales')) {
            try {
                Schema::table('sales', function (Blueprint $table) {
                    $table->dropUnique('sales_store_client_sale_unique');
                });
            } catch (Throwable) {
            }
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn([
                    'client_sale_id', 'tax_regime', 'gross_centavos', 'line_discount_centavos',
                    'allocated_cart_discount_centavos', 'sc_pwd_discount_centavos',
                    'vat_exempt_centavos', 'vat_amount_centavos', 'net_centavos',
                    'sc_pwd_id', 'sc_pwd_name', 'discount_authorized_by_user_id',
                    'discount_authorized_by_role', 'discount_reason',
                    'void_authorized_by_user_id', 'void_authorized_by_role', 'void_reason', 'receipt_json',
                ]);
            });
        }
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn([
                'line_index', 'is_open_price', 'is_sc_pwd_eligible', 'gross_centavos',
                'line_discount_centavos', 'allocated_cart_discount_centavos',
                'sc_pwd_discount_centavos', 'vat_exempt_centavos', 'vat_amount_centavos',
                'net_centavos', 'unit_cost_centavos',
            ]);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn([
                'tender_method', 'tendered_centavos', 'applied_centavos', 'change_centavos',
            ]);
        });
        Schema::table('shifts', function (Blueprint $table) {
            try {
                $table->dropUnique('shifts_store_opening_float_unique');
            } catch (Throwable) {
            }
            $table->dropColumn([
                'opening_float_cents', 'opening_float_event_key', 'z_snapshot_json', 'is_v15_immutable',
            ]);
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['cost_price_centavos', 'reorder_level', 'is_sc_pwd_eligible']);
        });
    }
};
