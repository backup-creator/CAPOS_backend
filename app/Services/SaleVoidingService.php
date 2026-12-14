<?php

namespace App\Services;

use App\Models\BusinessDay;
use App\Models\Customer;
use App\Models\InventoryLog;
use App\Models\LoyaltyTransaction;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleVoidingService
{
    public function __construct(
        private readonly PosPinService $pins,
        private readonly TenantAuditLogger $audit,
        private readonly StoreInventoryService $inventory,
    ) {}

    public function void(
        Sale $sale,
        string $pin,
        string $reason,
        User $actor,
        bool $restoreInventory = true,
    ): void {
        $manager = $this->pins->matchingUsers($pin)
            ->first(fn (User $candidate): bool => in_array($candidate->role, ['tenant_admin', 'manager'], true));
        if (! $manager) {
            throw ValidationException::withMessages([
                'manager_pin' => ['A valid active Manager or Owner PIN is required to void a sale.'],
            ]);
        }

        DB::transaction(function () use ($sale, $manager, $reason, $actor, $restoreInventory): void {
            $sale = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($sale->status === 'voided') {
                throw ValidationException::withMessages(['sale' => ['This sale has already been voided.']]);
            }

            $sale->load(['items', 'payments', 'shift', 'businessDay']);
            $store = Store::query()
                ->where('tenant_id', $sale->tenant_id)
                ->when($sale->store_id !== null, fn ($query) => $query->whereKey($sale->store_id))
                ->orderBy('id')
                ->firstOrFail();
            if ($actor->role !== 'tenant_admin'
                && ! $actor->stores()->whereKey($store->id)->exists()) {
                abort(404);
            }
            if ($manager->role === 'manager'
                && ! $manager->stores()->whereKey($store->id)->exists()) {
                throw ValidationException::withMessages([
                    'manager_pin' => ['A Manager PIN assigned to this branch is required to void the sale.'],
                ]);
            }
            $shift = Shift::query()->whereKey($sale->shift_id)->lockForUpdate()->firstOrFail();
            $currentBusinessDay = BusinessDay::query()
                ->where('store_id', $store->id)
                ->where('status', 'open')
                ->latest('opened_at')
                ->first();
            $isPriorShift = $shift->status !== 'open'
                || ($sale->business_day_id !== null && $sale->business_day_id !== $currentBusinessDay?->id);

            if ($isPriorShift && $manager->role !== 'tenant_admin') {
                throw ValidationException::withMessages([
                    'manager_pin' => ['Only an Owner can void a sale from a prior shift or business day.'],
                ]);
            }

            if ($restoreInventory) {
                foreach ($sale->items as $item) {
                    $product = Product::withTrashed()->whereKey($item->product_id)->lockForUpdate()->first();
                    if (! $product || ! $product->track_inventory) {
                        continue;
                    }

                    $storeStock = $this->inventory->change($product, $store, (float) $item->quantity);
                    $product->refresh();
                    InventoryLog::create([
                        'store_id' => $store->id,
                        'product_id' => $product->id,
                        'user_id' => $manager->id,
                        'reference_uuid' => $sale->uuid,
                        'type' => 'void_restore',
                        'qty_change' => $item->quantity,
                        'qty_after' => $storeStock,
                        'notes' => 'Voided sale '.$sale->order_number,
                        'batch_number' => $item->batch_number,
                        'expiry_date' => $item->expiry_date,
                    ]);
                }
            }

            foreach ($sale->payments as $payment) {
                $field = $payment->method === 'cash' ? 'total_cash_sales' : 'total_ewallet_sales';
                $shift->forceFill([
                    $field => max(0, (float) $shift->{$field} - (float) $payment->amount),
                ])->save();
            }

            $shift->refresh();
            $expectedCash = (float) $shift->opening_cash + (float) $shift->total_cash_sales
                + (float) $shift->total_cash_in - (float) $shift->total_cash_out;
            $shift->update([
                'expected_cash' => $expectedCash,
                'short_over' => $shift->status === 'closed' && $shift->actual_cash !== null
                    ? (float) $shift->actual_cash - $expectedCash
                    : $shift->short_over,
            ]);

            $this->reverseLoyalty($sale);

            $sale->update([
                'status' => 'voided',
                'voided_by' => $manager->id,
                'voided_by_user_id' => $manager->id,
                'voided_at' => now(),
                'void_reason' => $reason,
                'inventory_restored' => $restoreInventory,
                'voided_on_prior_shift' => $isPriorShift,
            ]);

            $this->audit->record(
                'sales.voided',
                (int) $sale->tenant_id,
                (int) $actor->id,
                [
                    'sale_uuid' => $sale->uuid,
                    'authorized_by_user_id' => $manager->id,
                    'business_day_id' => $sale->business_day_id,
                    'shift_id' => $sale->shift_id,
                    'inventory_restored' => $restoreInventory,
                    'prior_shift_override' => $isPriorShift,
                    'reason' => $reason,
                ],
            );
        });
    }

    private function reverseLoyalty(Sale $sale): void
    {
        $transactions = LoyaltyTransaction::query()
            ->where('sale_id', $sale->id)
            ->lockForUpdate()
            ->get();
        $hasPointTransactions = $transactions->contains(fn (LoyaltyTransaction $transaction): bool => (int) $transaction->points_delta !== 0);
        $programType = $sale->loyalty_program_type ?? ($hasPointTransactions ? 'points' : 'stamps');
        if ($programType === 'points') {
            $earned = (int) $transactions->where('type', 'earn')->sum('points_delta');
            $redeemed = abs((int) $transactions->where('type', 'redeem')->sum('points_delta'));
            $earned = $earned > 0 ? $earned : (int) $sale->loyalty_points_earned;
            $redeemed = $redeemed > 0 ? $redeemed : (int) $sale->loyalty_points_redeemed;
            $customer = $sale->customer_id
                ? Customer::query()->whereKey($sale->customer_id)->lockForUpdate()->first()
                : null;

            if (! $customer) {
                return;
            }

            $customer->forceFill([
                'points_balance' => max(0, (int) $customer->points_balance - $earned + $redeemed),
                'lifetime_points' => max(0, (int) $customer->lifetime_points - $earned),
                'total_visits' => max(0, (int) $customer->total_visits - 1),
            ])->save();

            if ($earned > 0 || $redeemed > 0) {
                LoyaltyTransaction::create([
                    'customer_id' => $customer->id,
                    'sale_id' => $sale->id,
                    'type' => 'void_reversal',
                    'stamps_delta' => 0,
                    'points_delta' => $redeemed - $earned,
                    'notes' => "Reverse {$earned} earned points and restore {$redeemed} redeemed points for voided sale {$sale->order_number}",
                ]);
            }

            return;
        }

        $earned = (int) $transactions->where('type', 'earn')->sum('stamps_delta');
        $redeemed = abs((int) $transactions->where('type', 'redeem')->sum('stamps_delta'));
        $earned = $earned > 0 ? $earned : (int) $sale->loyalty_stamps_earned;
        $redeemed = $redeemed > 0 ? $redeemed : (int) $sale->loyalty_stamps_redeemed;
        $customer = $sale->customer_id
            ? Customer::query()->whereKey($sale->customer_id)->lockForUpdate()->first()
            : null;

        if (! $customer) {
            return;
        }

        $customer->forceFill([
            'stamps_balance' => max(0, (int) $customer->stamps_balance - $earned + $redeemed),
            'lifetime_stamps' => max(0, (int) $customer->lifetime_stamps - $earned),
            'total_visits' => max(0, (int) $customer->total_visits - 1),
        ])->save();

        if ($earned > 0 || $redeemed > 0) {
            LoyaltyTransaction::create([
                'customer_id' => $customer->id,
                'sale_id' => $sale->id,
                'type' => 'void_reversal',
                'stamps_delta' => $redeemed - $earned,
                'points_delta' => 0,
                'notes' => "Reverse {$earned} earned stamps and restore {$redeemed} redeemed stamps for voided sale {$sale->order_number}",
            ]);
        }
    }
}
