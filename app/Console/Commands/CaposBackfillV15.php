<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CaposBackfillV15 extends Command
{
    protected $signature = 'capos:backfill-v15';

    protected $description = 'Backfill canonical stores and v15 centavo fields from legacy Laravel data.';

    public function handle(): int
    {
        if (! Schema::hasTable('stores') || ! Schema::hasTable('tenants')) {
            $this->error('v15 schema is missing. Run php artisan migrate first.');

            return self::FAILURE;
        }

        $tenantCount = 0;
        $storeCount = 0;

        DB::table('tenants')->orderBy('id')->chunkById(100, function ($tenants) use (&$tenantCount, &$storeCount): void {
            foreach ($tenants as $tenant) {
                $tenantCount++;
                $settings = DB::table('store_settings')->where('tenant_id', $tenant->id)->first();
                $taxRegime = ! empty($settings?->vat_registered)
                    ? 'VAT_REGISTERED'
                    : 'NON_VAT';

                $storeUuid = Str::isUuid((string) $tenant->uuid)
                    ? (string) $tenant->uuid
                    : (string) Str::uuid();

                $store = DB::table('stores')->where('tenant_id', $tenant->id)->first();
                if ($store) {
                    DB::table('stores')->where('id', $store->id)->update([
                        'name' => $tenant->name,
                        'tax_regime' => $store->tax_regime ?: $taxRegime,
                        'vat_rate' => $settings?->vat_rate ?? 12,
                        'vat_registered' => (bool) ($settings?->vat_registered ?? false),
                        'allow_negative_stock' => (bool) ($settings?->allow_negative_stock ?? false),
                        'require_pin_for_line_void' => (bool) ($settings?->require_pin_for_line_void ?? true),
                        'updated_at' => now(),
                    ]);
                    $storeId = (int) $store->id;
                    $storeUuid = (string) $store->store_uuid;
                } else {
                    $storeId = (int) DB::table('stores')->insertGetId([
                        'tenant_id' => $tenant->id,
                        'store_uuid' => $storeUuid,
                        'name' => $tenant->name,
                        'tax_regime' => $taxRegime,
                        'vat_rate' => $settings?->vat_rate ?? 12,
                        'vat_registered' => (bool) ($settings?->vat_registered ?? false),
                        'allow_negative_stock' => (bool) ($settings?->allow_negative_stock ?? false),
                        'require_pin_for_line_void' => (bool) ($settings?->require_pin_for_line_void ?? true),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $storeCount++;
                }

                DB::table('shifts')->where('tenant_id', $tenant->id)->whereNull('store_id')
                    ->update(['store_id' => $storeId]);
                DB::table('sales')->where('tenant_id', $tenant->id)->whereNull('store_id')
                    ->update(['store_id' => $storeId]);
                if (Schema::hasTable('pos_cart_void_logs')) {
                    DB::table('pos_cart_void_logs')->where('tenant_id', $tenant->id)->whereNull('store_id')
                        ->update(['store_id' => $storeId]);
                }

                $this->backfillSales($tenant->id, $storeId, $storeUuid);
                $this->backfillPayments($tenant->id);
                $this->backfillShifts($tenant->id, $storeId, $storeUuid);
                $this->backfillProducts($tenant->id);
            }
        });

        if (Schema::hasTable('capos_migration_metadata')) {
            DB::table('capos_migration_metadata')->updateOrInsert(
                ['key' => 'legacy_stamp_loyalty_transactions_count'],
                [
                    'value' => json_encode([
                        'count' => Schema::hasTable('loyalty_transactions')
                            ? DB::table('loyalty_transactions')->count()
                            : 0,
                    ], JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ],
            );
        }

        $this->info("Backfilled {$tenantCount} tenant(s) and created {$storeCount} primary store(s).");

        return self::SUCCESS;
    }

    private function backfillSales(int $tenantId, int $storeId, string $storeUuid): void
    {
        DB::table('sales')->where('tenant_id', $tenantId)->orderBy('id')->chunkById(200, function ($sales) use ($storeId): void {
            foreach ($sales as $sale) {
                $taxRegime = DB::table('store_settings')->where('tenant_id', $sale->tenant_id)->value('vat_registered')
                    ? 'VAT_REGISTERED'
                    : 'NON_VAT';

                DB::table('sales')->where('id', $sale->id)->update([
                    'store_id' => $storeId,
                    'client_sale_id' => $sale->uuid,
                    'tax_regime' => $taxRegime,
                    'gross_centavos' => $this->pesosToCentavos($sale->subtotal),
                    'line_discount_centavos' => $this->pesosToCentavos($sale->discount_amount ?? 0),
                    'allocated_cart_discount_centavos' => 0,
                    'sc_pwd_discount_centavos' => $this->pesosToCentavos($sale->senior_pwd_discount_amount ?? 0),
                    'vat_exempt_centavos' => $this->pesosToCentavos($sale->vat_exempt_sales_total ?? 0),
                    'vat_amount_centavos' => $this->pesosToCentavos($sale->vat_amount ?? 0),
                    'net_centavos' => $this->pesosToCentavos($sale->grand_total),
                ]);

                $items = DB::table('sale_items')
                    ->where('sale_id', $sale->id)
                    ->orderBy('id')
                    ->get();
                $lineIndex = 0;
                foreach ($items as $item) {
                    $knownCost = (float) ($item->unit_cost ?? 0) > 0
                        ? $this->pesosToCentavos($item->unit_cost)
                        : null;
                    $gross = $this->pesosToCentavos($item->line_total);

                    DB::table('sale_items')->where('id', $item->id)->update([
                        'line_index' => $item->batch_number ? $lineIndex : $lineIndex,
                        'is_open_price' => false,
                        'is_sc_pwd_eligible' => false,
                        'gross_centavos' => $gross,
                        'line_discount_centavos' => 0,
                        'allocated_cart_discount_centavos' => 0,
                        'sc_pwd_discount_centavos' => 0,
                        'vat_exempt_centavos' => 0,
                        'vat_amount_centavos' => 0,
                        'net_centavos' => $gross,
                        'unit_cost_centavos' => $knownCost,
                    ]);
                    $lineIndex++;
                }
            }
        });
    }

    private function backfillPayments(int $tenantId): void
    {
        $saleIds = DB::table('sales')->where('tenant_id', $tenantId)->pluck('id');
        if ($saleIds->isEmpty()) {
            return;
        }

        DB::table('payments')
            ->whereIn('sale_id', $saleIds)
            ->orderBy('id')
            ->chunkById(200, function ($payments): void {
                foreach ($payments as $payment) {
                    $method = mb_strtoupper((string) $payment->method);
                    DB::table('payments')->where('id', $payment->id)->update([
                        'tender_method' => $method,
                        'tendered_centavos' => $this->pesosToCentavos(
                            $payment->amount_tendered ?? $payment->amount,
                        ),
                        'applied_centavos' => $this->pesosToCentavos($payment->amount),
                        'change_centavos' => $this->pesosToCentavos($payment->change_amount ?? 0),
                    ]);
                }
            });
    }

    private function backfillProducts(int $tenantId): void
    {
        DB::table('products')->where('tenant_id', $tenantId)->orderBy('id')->chunkById(200, function ($products): void {
            foreach ($products as $product) {
                DB::table('products')->where('id', $product->id)->update([
                    'cost_price_centavos' => (float) ($product->cost_price ?? 0) > 0
                        ? $this->pesosToCentavos($product->cost_price)
                        : null,
                    'reorder_level' => $product->low_stock_threshold ?? null,
                    'is_sc_pwd_eligible' => false,
                ]);
            }
        });
    }

    private function backfillShifts(int $tenantId, int $storeId, string $storeUuid): void
    {
        $reopenedBusinessDayIds = [];
        if (Schema::hasTable('tenant_audit_logs')) {
            foreach (DB::table('tenant_audit_logs')
                ->where('tenant_id', $tenantId)
                ->where('action', 'business_day.reopened')
                ->get(['metadata']) as $audit) {
                $metadata = json_decode((string) $audit->metadata, true);
                if (isset($metadata['business_day_id'])) {
                    $reopenedBusinessDayIds[] = (int) $metadata['business_day_id'];
                }
            }
        }

        DB::table('shifts')->where('tenant_id', $tenantId)->orderBy('id')->chunkById(200, function ($shifts) use (
            $storeId,
            $storeUuid,
            $reopenedBusinessDayIds,
        ): void {
            foreach ($shifts as $shift) {
                $opening = $this->pesosToCentavos($shift->opening_cash ?? 0);
                $completed = DB::table('sales')
                    ->where('shift_id', $shift->id)
                    ->where('status', 'completed')
                    ->get(['subtotal', 'grand_total', 'taxable_sales_total', 'vat_amount',
                        'vat_exempt_sales_total', 'zero_rated_sales_total', 'senior_pwd_discount_amount']);
                $voided = DB::table('sales')->where('shift_id', $shift->id)->where('status', 'voided')->get();
                $completedIds = DB::table('sales')
                    ->where('shift_id', $shift->id)
                    ->where('status', 'completed')
                    ->pluck('id');
                $payments = $completedIds->isEmpty()
                    ? collect()
                    : DB::table('payments')->whereIn('sale_id', $completedIds)->get(['method', 'amount']);

                $cashCentavos = $this->sumPaymentCentavos($payments, 'cash');
                $gcashCentavos = $this->sumPaymentCentavos($payments, 'gcash');
                $mayaCentavos = $this->sumPaymentCentavos($payments, 'maya');
                $cashIn = 0;
                $cashOut = 0;
                if (Schema::hasTable('cash_movements')) {
                    $movements = DB::table('cash_movements')->where('shift_id', $shift->id)->get(['type', 'amount']);
                    foreach ($movements as $movement) {
                        $centavos = $this->pesosToCentavos($movement->amount);
                        if ($movement->type === 'in') {
                            $cashIn += $centavos;
                        } elseif ($movement->type === 'out') {
                            $cashOut += $centavos;
                        }
                    }
                }

                $completedTotal = (int) $completed->sum(fn ($sale): int => $this->pesosToCentavos($sale->grand_total));
                $voidedTotal = (int) $voided->sum(fn ($sale): int => $this->pesosToCentavos($sale->grand_total));
                $expected = $opening + $cashCentavos + $cashIn - $cashOut;
                $counted = $this->pesosToCentavos($shift->actual_cash ?? 0);
                $taxRegime = DB::table('stores')->where('id', $storeId)->value('tax_regime') ?: 'LEGACY';
                $taxable = (int) $completed->sum(fn ($sale): int => $this->pesosToCentavos($sale->taxable_sales_total ?? 0));
                $vat = (int) $completed->sum(fn ($sale): int => $this->pesosToCentavos($sale->vat_amount ?? 0));
                $vatExempt = (int) $completed->sum(fn ($sale): int => $this->pesosToCentavos($sale->vat_exempt_sales_total ?? 0));
                $zeroRated = (int) $completed->sum(fn ($sale): int => $this->pesosToCentavos($sale->zero_rated_sales_total ?? 0));
                $seniorPwd = (int) $completed->sum(fn ($sale): int => $this->pesosToCentavos($sale->senior_pwd_discount_amount ?? 0));

                $legacyReopened = in_array((int) ($shift->business_day_id ?? 0), $reopenedBusinessDayIds, true);
                $isImmutable = mb_strtolower((string) $shift->status) === 'closed' && ! $legacyReopened;

                $snapshot = [
                    'shift_id' => (string) $shift->uuid,
                    'opening_float_cents' => $opening,
                    'completed_sales_count' => $completed->count(),
                    'completed_sales_total_cents' => $completedTotal,
                    'voided_sales_count' => $voided->count(),
                    'voided_sales_total_cents' => $voidedTotal,
                    'cash_sales_cents' => $cashCentavos,
                    'gcash_sales_cents' => $gcashCentavos,
                    'maya_sales_cents' => $mayaCentavos,
                    'tax_regime_sales' => $taxRegime,
                    'taxableSalesCentavos' => $taxable,
                    'vatExemptSalesCentavos' => $vatExempt,
                    'zeroRatedSalesCentavos' => $zeroRated,
                    'vatAmountCentavos' => $vat,
                    'seniorPwdDiscountCentavos' => $seniorPwd,
                    'accountantReviewRequired' => false,
                    'expected_cash_cents' => $expected,
                    'openingFloatCentavos' => $opening,
                    'cashSalesInCentavos' => $cashCentavos,
                    'voidCashOutCentavos' => 0,
                    'refundCashOutCentavos' => 0,
                    'pettyCashInCentavos' => $cashIn,
                    'pettyCashOutCentavos' => $cashOut > 0 ? -$cashOut : 0,
                    'expectedCashCentavos' => $expected,
                    'counted_cash_cents' => $counted,
                    'variance_cents' => $counted - $expected,
                    'closed_at' => $shift->closed_at,
                    'closed_by_user_id' => (string) ($shift->cashier_id ?? ''),
                    'closed_by_role' => 'tenant_user',
                ];

                DB::table('shifts')->where('id', $shift->id)->update([
                    'store_id' => $storeId,
                    'opening_float_cents' => $opening,
                    'opening_float_event_key' => 'shift:'.(string) $shift->uuid.':opening_float',
                    'z_snapshot_json' => mb_strtolower((string) $shift->status) === 'closed'
                        ? json_encode($snapshot, JSON_THROW_ON_ERROR)
                        : null,
                    'is_v15_immutable' => $isImmutable,
                ]);

                if (mb_strtolower((string) $shift->status) !== 'closed'
                    && Schema::hasTable('drawer_movements')
                    && ! DB::table('drawer_movements')
                        ->where('store_uuid', $storeUuid)
                        ->where('event_key', 'shift:'.(string) $shift->uuid.':opening_float')
                        ->exists()) {
                    DB::table('drawer_movements')->insert([
                        'store_id' => $storeId,
                        'store_uuid' => $storeUuid,
                        'shift_id' => (string) $shift->uuid,
                        'event_key' => 'shift:'.(string) $shift->uuid.':opening_float',
                        'movement_type' => 'OPENING_FLOAT',
                        'amount_centavos' => $opening,
                        'source_type' => 'SHIFT',
                        'source_id' => (string) $shift->uuid,
                        'authorized_by_user_id' => $shift->cashier_id,
                        'authorized_by_role' => 'tenant_user',
                        'reason' => 'Legacy opening float backfill',
                        'created_at' => $shift->opened_at ?? now(),
                    ]);
                }
            }
        });
    }

    private function sumPaymentCentavos($payments, string $method): int
    {
        return (int) $payments
            ->where('method', $method)
            ->sum(fn ($payment): int => $this->pesosToCentavos($payment->amount));
    }

    private function pesosToCentavos($amount): int
    {
        return (int) round(((float) $amount) * 100, 0, PHP_ROUND_HALF_UP);
    }
}
