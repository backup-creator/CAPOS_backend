<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CaposReconcileV15 extends Command
{
    protected $signature = 'capos:reconcile-v15';

    protected $description = 'Reconcile legacy decimal totals and v15 centavo data per store.';

    public function handle(): int
    {
        if (! Schema::hasTable('stores') || ! Schema::hasTable('sales') || ! Schema::hasTable('shifts')) {
            $this->error('v15 schema is missing. Run php artisan migrate first.');

            return self::FAILURE;
        }

        $pass = true;
        $rows = [];

        $tenantIds = DB::table('tenants')->pluck('id');
        foreach ($tenantIds as $tenantId) {
            $stores = DB::table('stores')->where('tenant_id', $tenantId)->get();
            if ($stores->isEmpty()) {
                $pass = false;
                $rows[] = [
                    (string) $tenantId,
                    'MISSING',
                    'no store',
                    'FAIL',
                ];

                continue;
            }

            foreach ($stores as $store) {
                $validUuid = Str::isUuid((string) $store->store_uuid);
                $sales = DB::table('sales')->where('store_id', $store->id)->get(['grand_total', 'net_centavos']);
                $legacyNetCentavos = (int) $sales->sum(fn ($sale): int => $this->pesosToCentavos($sale->grand_total));
                $migratedNetCentavos = (int) $sales->sum(fn ($sale): int => (int) ($sale->net_centavos ?? 0));
                $drift = $legacyNetCentavos - $migratedNetCentavos;

                $orphanSales = DB::table('sales')->where('tenant_id', $tenantId)->whereNull('store_id')->count();
                $orphanShifts = DB::table('shifts')->where('tenant_id', $tenantId)->whereNull('store_id')->count();
                $orphanSaleItems = DB::table('sale_items')
                    ->leftJoin('sales', 'sale_items.sale_id', '=', 'sales.id')
                    ->where('sale_items.tenant_id', $tenantId)
                    ->whereNull('sales.id')
                    ->count();

                $stampCount = Schema::hasTable('loyalty_transactions')
                    ? DB::table('loyalty_transactions')->count()
                    : 0;
                $stampBaseline = null;
                if (Schema::hasTable('capos_migration_metadata')) {
                    $metadata = DB::table('capos_migration_metadata')
                        ->where('key', 'legacy_stamp_loyalty_transactions_count')
                        ->value('value');
                    if ($metadata !== null) {
                        $decoded = json_decode((string) $metadata, true);
                        $stampBaseline = is_array($decoded) ? (int) ($decoded['count'] ?? 0) : null;
                    }
                }
                $stampUnchanged = $stampBaseline === null || $stampCount === $stampBaseline;

                $status = $validUuid
                    && $drift === 0
                    && $orphanSales === 0
                    && $orphanShifts === 0
                    && $orphanSaleItems === 0
                    && $stampUnchanged
                    ? 'PASS'
                    : 'FAIL';
                if ($status === 'FAIL') {
                    $pass = false;
                }

                $rows[] = [
                    (string) $store->store_uuid,
                    (string) $sales->count(),
                    (string) $drift,
                    'sales='.$orphanSales.', shifts='.$orphanShifts.', items='.$orphanSaleItems,
                    'stamp='.$stampCount.'/baseline='.($stampBaseline ?? 'none'),
                    $status,
                ];
            }
        }

        $this->table(
            ['store_uuid', 'sales', 'centavo_drift', 'orphans', 'stamp_loyalty', 'status'],
            $rows,
        );

        if (! $pass) {
            $this->error('V15 reconciliation failed.');

            return self::FAILURE;
        }

        $this->info('V15 reconciliation passed.');

        return self::SUCCESS;
    }

    private function pesosToCentavos($amount): int
    {
        return (int) round(((float) $amount) * 100, 0, PHP_ROUND_HALF_UP);
    }
}
