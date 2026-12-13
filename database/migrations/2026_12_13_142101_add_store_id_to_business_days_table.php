<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('business_days', 'store_id')) {
            Schema::table('business_days', function (Blueprint $table) {
                $table->foreignId('store_id')
                    ->nullable()
                    ->after('tenant_id')
                    ->constrained('stores')
                    ->nullOnDelete();
            });
        }

        DB::table('business_days')
            ->whereNull('store_id')
            ->orderBy('id')
            ->chunkById(100, function ($businessDays): void {
                $primaryStores = DB::table('stores')
                    ->whereIn('tenant_id', $businessDays->pluck('tenant_id')->unique())
                    ->orderBy('id')
                    ->get(['id', 'tenant_id'])
                    ->unique('tenant_id')
                    ->keyBy('tenant_id');

                foreach ($businessDays->groupBy('tenant_id') as $tenantId => $tenantBusinessDays) {
                    $storeId = $primaryStores->get($tenantId)?->id;
                    if ($storeId !== null) {
                        DB::table('business_days')
                            ->whereIn('id', $tenantBusinessDays->pluck('id'))
                            ->update(['store_id' => $storeId]);
                    }
                }
            });

        Schema::table('business_days', function (Blueprint $table) {
            if (! Schema::hasIndex('business_days', 'business_days_store_id_business_date_unique')) {
                $table->unique(['store_id', 'business_date']);
            }
            if (! Schema::hasIndex('business_days', 'business_days_store_id_z_reading_number_unique')) {
                $table->unique(['store_id', 'z_reading_number']);
            }
            if (! Schema::hasIndex('business_days', 'business_days_tenant_id_store_id_status_business_date_index')) {
                $table->index(['tenant_id', 'store_id', 'status', 'business_date']);
            }

            if (Schema::hasIndex('business_days', 'business_days_tenant_id_business_date_unique')) {
                $table->dropUnique('business_days_tenant_id_business_date_unique');
            }
            if (Schema::hasIndex('business_days', 'business_days_tenant_id_z_reading_number_unique')) {
                $table->dropUnique('business_days_tenant_id_z_reading_number_unique');
            }
            if (Schema::hasIndex('business_days', 'business_days_tenant_id_status_business_date_index')) {
                $table->dropIndex('business_days_tenant_id_status_business_date_index');
            }
        });
    }

    public function down(): void
    {
        $hasDuplicateBusinessDates = DB::table('business_days')
            ->select(['tenant_id', 'business_date'])
            ->groupBy('tenant_id', 'business_date')
            ->havingRaw('COUNT(*) > 1')
            ->exists();
        $hasDuplicateZReadings = DB::table('business_days')
            ->whereNotNull('z_reading_number')
            ->select(['tenant_id', 'z_reading_number'])
            ->groupBy('tenant_id', 'z_reading_number')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasDuplicateBusinessDates || $hasDuplicateZReadings) {
            throw new RuntimeException('Cannot restore tenant-scoped business-day uniqueness while stores have overlapping dates or Z-Reading numbers.');
        }

        Schema::table('business_days', function (Blueprint $table) {
            $table->unique(['tenant_id', 'business_date']);
            $table->unique(['tenant_id', 'z_reading_number']);
            $table->index(['tenant_id', 'status', 'business_date']);

            $table->dropUnique(['store_id', 'business_date']);
            $table->dropUnique(['store_id', 'z_reading_number']);
            $table->dropIndex(['tenant_id', 'store_id', 'status', 'business_date']);
            $table->dropConstrainedForeignId('store_id');
        });
    }
};
