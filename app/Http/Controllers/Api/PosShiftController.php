<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessDay;
use App\Models\DrawerMovement;
use App\Models\Shift;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Accounting\Money;
use App\Services\Accounting\ZSnapshotBuilder;
use App\Services\PosPinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosShiftController extends Controller
{
    public function start(Request $request, PosPinService $pins, Money $money): JsonResponse
    {
        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'pin' => ['required', 'digits_between:4,6'],
            'cashier_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('tenant_id', $request->user()->tenant_id)->where('is_active', true),
            ],
            'opening_cash' => ['required', 'numeric', 'min:0'],
            'device_name' => ['nullable', 'string', 'max:255'],
            'store_uuid' => ['nullable', 'uuid'],
        ]);

        $cashierId = (int) ($data['cashier_id'] ?? $request->user()->id);
        $this->authorizeCashierSelection($request->user(), $cashierId);
        $cashier = $this->requirePinMatch($pins, $data['pin'], $cashierId);

        $store = Store::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->when($request->filled('store_uuid'), fn ($query) => $query->where('store_uuid', $request->string('store_uuid')->toString()))
            ->orderBy('id')
            ->first();
        if (! $store) {
            if (! $request->filled('store_uuid')) {
                $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
                $settings = StoreSetting::query()->first();
                $store = Store::create([
                    'tenant_id' => $tenant->id,
                    'store_uuid' => (string) $tenant->uuid,
                    'name' => $tenant->name,
                    'tax_regime' => $settings?->vat_registered ? 'VAT_REGISTERED' : 'NON_VAT',
                    'vat_rate' => $settings?->vat_rate ?? 12,
                    'vat_registered' => (bool) ($settings?->vat_registered ?? false),
                    'allow_negative_stock' => (bool) ($settings?->allow_negative_stock ?? false),
                    'require_pin_for_line_void' => (bool) ($settings?->require_pin_for_line_void ?? true),
                ]);
            }
        }
        if (! $store) {
            abort(403, 'The store_uuid does not belong to the authenticated tenant.');
        }

        $shift = DB::transaction(function () use ($data, $cashier, $store, $money): Shift {
            $existing = Shift::query()->where('uuid', $data['uuid'])->lockForUpdate()->first();
            if ($existing) {
                if ($existing->cashier_id !== $cashier->id || $existing->status !== 'open') {
                    throw ValidationException::withMessages(['shift' => ['This shift reference is already in use.']]);
                }
                DrawerMovement::query()->firstOrCreate([
                    'store_uuid' => $store->store_uuid,
                    'event_key' => 'shift:'.$existing->uuid.':opening_float',
                ], [
                    'store_id' => $store->id,
                    'shift_id' => $existing->uuid,
                    'movement_type' => 'OPENING_FLOAT',
                    'amount_centavos' => (int) ($existing->opening_float_cents
                        ?? $money->pesosToCentavos((string) $existing->opening_cash)),
                    'source_type' => 'SHIFT',
                    'source_id' => $existing->uuid,
                    'authorized_by_user_id' => $cashier->id,
                    'authorized_by_role' => $cashier->role,
                    'reason' => 'Shift opening float',
                    'created_at' => now(),
                ]);

                return $existing;
            }

            $businessDay = BusinessDay::query()->where('status', 'open')->lockForUpdate()->first();
            if (! $businessDay) {
                throw ValidationException::withMessages([
                    'business_day' => ['Start the business day before opening a cashier shift.'],
                ]);
            }

            $activeShift = Shift::query()
                ->where('cashier_id', $cashier->id)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();
            if ($activeShift) {
                throw ValidationException::withMessages(['shift' => ['This team member already has an open shift.']]);
            }

            $openingCentavos = $money->pesosToCentavos((string) $data['opening_cash']);
            $shift = Shift::create([
                'uuid' => $data['uuid'],
                'store_id' => $store->id,
                'cashier_id' => $cashier->id,
                'business_day_id' => $businessDay->id,
                'device_name' => $data['device_name'] ?? null,
                'opened_at' => now(),
                'opening_cash' => $data['opening_cash'],
                'expected_cash' => $data['opening_cash'],
                'status' => 'open',
                'opening_float_cents' => $openingCentavos,
                'opening_float_event_key' => 'shift:'.$data['uuid'].':opening_float',
                'is_v15_immutable' => true,
            ]);
            $businessDay->increment('opening_float_total', (float) $data['opening_cash']);
            DrawerMovement::create([
                'store_id' => $store->id,
                'store_uuid' => $store->store_uuid,
                'shift_id' => $shift->uuid,
                'event_key' => 'shift:'.$shift->uuid.':opening_float',
                'movement_type' => 'OPENING_FLOAT',
                'amount_centavos' => $openingCentavos,
                'source_type' => 'SHIFT',
                'source_id' => $shift->uuid,
                'authorized_by_user_id' => $cashier->id,
                'authorized_by_role' => $cashier->role,
                'reason' => 'Shift opening float',
                'created_at' => now(),
            ]);

            return $shift->refresh();
        });

        return response()->json(['shift' => $this->shiftPayload($shift)], 201);
    }

    public function end(Request $request, string $uuid, PosPinService $pins, ZSnapshotBuilder $snapshotBuilder): JsonResponse
    {
        $data = $request->validate([
            'pin' => ['required', 'digits_between:4,6'],
            'user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('tenant_id', $request->user()->tenant_id)->where('is_active', true),
            ],
            'actual_cash' => ['required', 'numeric', 'min:0'],
        ]);

        $shift = DB::transaction(function () use ($request, $data, $pins, $uuid, $snapshotBuilder): Shift {
            $shift = Shift::query()->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            if ($shift->status === 'closed') {
                throw ValidationException::withMessages(['shift' => ['This shift is already closed.']]);
            }

            $matches = $pins->matchingUsers($data['pin'], $data['user_id'] ?? null);
            $matchedUser = $matches->first(fn (User $user): bool => $user->id === $shift->cashier_id || $user->role === 'tenant_admin');
            if (! $matchedUser) {
                throw ValidationException::withMessages(['pin' => ['Use the cashier PIN or a workspace admin PIN to end this shift.']]);
            }
            if ($request->user()->role !== 'tenant_admin' && $request->user()->id !== $shift->cashier_id) {
                abort(403);
            }

            $openingCentavos = (int) ($shift->opening_float_cents
                ?? app(Money::class)->pesosToCentavos((string) $shift->opening_cash));
            $drawerMovements = DrawerMovement::query()->where('shift_id', $shift->uuid)->get();
            $expectedCash = (int) $drawerMovements->sum('amount_centavos');
            $countedCash = app(Money::class)->pesosToCentavos((string) $data['actual_cash']);
            $completedSales = $shift->sales()->where('status', 'completed')->get();
            $voidedSales = $shift->sales()->where('status', 'voided')->get();
            $completedCentavos = (int) $completedSales->sum(
                fn ($sale): int => (int) ($sale->net_centavos ?? app(Money::class)->pesosToCentavos((string) $sale->grand_total)),
            );
            $cashSalesCentavos = (int) $completedSales
                ->flatMap(fn ($sale) => $sale->payments)
                ->where('method', 'cash')
                ->sum(fn ($payment): int => (int) ($payment->applied_centavos
                    ?? app(Money::class)->pesosToCentavos((string) $payment->amount)));
            $gcashSalesCentavos = (int) $completedSales
                ->flatMap(fn ($sale) => $sale->payments)
                ->where('method', 'gcash')
                ->sum(fn ($payment): int => (int) ($payment->applied_centavos
                    ?? app(Money::class)->pesosToCentavos((string) $payment->amount)));
            $mayaSalesCentavos = (int) $completedSales
                ->flatMap(fn ($sale) => $sale->payments)
                ->where('method', 'maya')
                ->sum(fn ($payment): int => (int) ($payment->applied_centavos
                    ?? app(Money::class)->pesosToCentavos((string) $payment->amount)));
            $snapshot = $snapshotBuilder->build(
                $shift,
                $completedSales->count(),
                $completedCentavos,
                $voidedSales->count(),
                (int) $voidedSales->sum(fn ($sale): int => (int) ($sale->net_centavos
                    ?? app(Money::class)->pesosToCentavos((string) $sale->grand_total))),
                $cashSalesCentavos,
                $gcashSalesCentavos,
                $mayaSalesCentavos,
                (string) ($completedSales->first()?->tax_regime ?? 'NON_VAT'),
                (int) $completedSales->sum(fn ($sale): int => (int) ($sale->taxable_sales_total ? app(Money::class)->pesosToCentavos((string) $sale->taxable_sales_total) : 0)),
                (int) $completedSales->sum(fn ($sale): int => (int) ($sale->vat_exempt_sales_total ? app(Money::class)->pesosToCentavos((string) $sale->vat_exempt_sales_total) : 0)),
                (int) $completedSales->sum(fn ($sale): int => (int) ($sale->zero_rated_sales_total ? app(Money::class)->pesosToCentavos((string) $sale->zero_rated_sales_total) : 0)),
                (int) $completedSales->sum(fn ($sale): int => (int) ($sale->vat_amount ? app(Money::class)->pesosToCentavos((string) $sale->vat_amount) : 0)),
                (int) $completedSales->sum(fn ($sale): int => (int) ($sale->senior_pwd_discount_amount ? app(Money::class)->pesosToCentavos((string) $sale->senior_pwd_discount_amount) : 0)),
                false,
                $countedCash,
                $expectedCash,
            );
            $shift->update([
                'closed_at' => now(),
                'actual_cash' => $data['actual_cash'],
                'expected_cash' => app(Money::class)->centavosToPesos($expectedCash),
                'short_over' => app(Money::class)->centavosToPesos($countedCash - $expectedCash),
                'status' => 'closed',
                'z_snapshot_json' => $snapshot,
                'is_v15_immutable' => true,
            ]);

            return $shift->refresh();
        });

        return response()->json([
            'shift' => $this->shiftPayload($shift),
            'cash_variance' => $shift->short_over,
            'digital_payment_total' => $shift->total_ewallet_sales,
        ]);
    }

    private function requirePinMatch(PosPinService $pins, string $pin, int $cashierId): User
    {
        $cashier = $pins->matchingUsers($pin, $cashierId)->first();
        if (! $cashier) {
            throw ValidationException::withMessages(['pin' => ['That POS PIN does not match the selected active team member.']]);
        }

        return $cashier;
    }

    private function authorizeCashierSelection(User $actor, int $cashierId): void
    {
        abort_unless($actor->role === 'tenant_admin' || $actor->id === $cashierId, 403);
    }

    private function shiftPayload(Shift $shift): array
    {
        return $shift->only([
            'uuid', 'cashier_id', 'business_day_id', 'device_name', 'opened_at', 'closed_at', 'opening_cash',
            'total_cash_sales', 'total_ewallet_sales', 'total_cash_in', 'total_cash_out',
            'expected_cash', 'actual_cash', 'short_over', 'status', 'notes',
        ]);
    }
}
