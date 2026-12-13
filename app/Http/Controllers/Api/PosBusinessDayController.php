<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessDay;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BusinessDayReadingService;
use App\Services\PosPinService;
use App\Services\StoreAccessService;
use App\Services\TenantAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PosBusinessDayController extends Controller
{
    public function current(
        Request $request,
        BusinessDayReadingService $readings,
        StoreAccessService $storeAccess,
    ): JsonResponse {
        $data = $request->validate([
            'store_uuid' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $store = $storeAccess->resolve($request->user(), $data['store_uuid'] ?? null);
        $tenantId = (int) $request->user()->tenant_id;
        $businessDay = BusinessDay::query()
            ->where('store_id', $store->id)
            ->where('status', 'open')
            ->latest('opened_at')
            ->first();

        return response()->json([
            'business_day' => $businessDay
                ? $readings->readingPayload($businessDay, $readings->businessDayTotals($businessDay))
                : null,
            'latest_z_reading' => $readings->latestZReading($tenantId, (int) $store->id),
            'business_date_today' => now(config('app.timezone'))->toDateString(),
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    public function start(
        Request $request,
        PosPinService $pins,
        StoreAccessService $storeAccess,
    ): JsonResponse {
        $this->authorizeManager($request);
        $data = $request->validate([
            'pin' => ['required', 'digits_between:4,6'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'store_uuid' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $manager = $this->requireManagerPin($pins, $data['pin']);
        $tenantId = (int) $request->user()->tenant_id;
        $store = $storeAccess->resolve($request->user(), $data['store_uuid'] ?? null);
        $businessDate = now(config('app.timezone'))->toDateString();

        $businessDay = DB::transaction(function () use ($tenantId, $store, $businessDate, $manager, $data): BusinessDay {
            Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            if (BusinessDay::query()->where('store_id', $store->id)->where('status', 'open')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['business_day' => ['A business day is already open.']]);
            }
            if (BusinessDay::query()->where('store_id', $store->id)->whereDate('business_date', $businessDate)->exists()) {
                throw ValidationException::withMessages(['business_day' => ['A business day has already been opened and closed for today.']]);
            }

            return BusinessDay::create([
                'store_id' => $store->id,
                'business_date' => $businessDate,
                'status' => 'open',
                'opened_by' => $manager->id,
                'opened_at' => now(),
                'notes' => $data['notes'] ?? null,
            ]);
        });

        return response()->json([
            'business_day' => [
                ...$businessDay->toArray(),
                'store_uuid' => $store->store_uuid,
            ],
        ], 201);
    }

    public function reopen(
        Request $request,
        PosPinService $pins,
        BusinessDayReadingService $readings,
        StoreAccessService $storeAccess,
        TenantAuditLogger $audit,
    ): JsonResponse {
        $this->authorizeManager($request);
        $data = $request->validate([
            'pin' => ['required', 'digits_between:4,6'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'store_uuid' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $data['reason'] = trim($data['reason']);
        if (mb_strlen($data['reason']) < 5) {
            throw ValidationException::withMessages([
                'reason' => ['The reason must be at least 5 characters.'],
            ]);
        }
        $manager = $this->requireManagerPin($pins, $data['pin']);
        $tenantId = (int) $request->user()->tenant_id;
        $store = $storeAccess->resolve($request->user(), $data['store_uuid'] ?? null);
        $businessDate = now(config('app.timezone'))->toDateString();

        $businessDay = DB::transaction(function () use ($request, $data, $manager, $readings, $audit, $tenantId, $store, $businessDate): BusinessDay {
            Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            if (BusinessDay::query()->where('tenant_id', $tenantId)->where('store_id', $store->id)->where('status', 'open')->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['business_day' => ['A business day is already open.']]);
            }

            $businessDay = BusinessDay::query()
                ->where('tenant_id', $tenantId)
                ->where('store_id', $store->id)
                ->whereDate('business_date', $businessDate)
                ->where('status', 'closed')
                ->whereNotNull('z_reading_number')
                ->lockForUpdate()
                ->first();
            if (! $businessDay) {
                throw ValidationException::withMessages([
                    'business_day' => ['There is no finalized Z-Reading for today to reopen.'],
                ]);
            }

            $immutableClosedShifts = Shift::query()
                ->where('business_day_id', $businessDay->id)
                ->where('status', 'closed')
                ->where('is_v15_immutable', true)
                ->whereNotNull('z_snapshot_json')
                ->exists();
            if ($immutableClosedShifts) {
                abort(409, 'V15 immutable closed shifts cannot be reopened or mutated.');
            }

            $openShifts = Shift::query()
                ->where('business_day_id', $businessDay->id)
                ->where('status', 'open')
                ->lockForUpdate()
                ->count();
            if ($openShifts > 0) {
                throw ValidationException::withMessages([
                    'shifts' => ["Close all {$openShifts} cashier shift(s) before reopening the business day."],
                ]);
            }

            $businessDay->load(['opener:id,name', 'closer:id,name']);
            $readingSnapshot = $readings->readingPayload($businessDay, $businessDay->only([
                'opening_float_total', 'gross_sales', 'discounts_total', 'loyalty_discounts_total', 'net_sales',
                'cash_total', 'gcash_total', 'maya_total', 'expected_cash_total', 'actual_cash_total',
                'cash_variance_total', 'transactions_count', 'voided_count', 'voided_sales_total',
                'cart_void_count', 'cart_void_total', 'taxable_sales_total', 'vat_amount_total',
                'vat_exempt_sales_total', 'zero_rated_sales_total', 'senior_pwd_discount_total',
                'first_receipt_no', 'last_receipt_no',
            ]));
            $readingSnapshot['business_date'] = $businessDay->business_date->toDateString();
            $readingSnapshot['opener'] = $businessDay->opener?->only(['name']);
            $readingSnapshot['closer'] = $businessDay->closer?->only(['name']);
            $reopenedAt = now();

            $audit->record('business_day.reopened', $tenantId, $manager->id, [
                'business_day_id' => $businessDay->id,
                'store_id' => $store->id,
                'store_uuid' => $store->store_uuid,
                'business_date' => $businessDate,
                'z_reading_number' => (int) $businessDay->z_reading_number,
                'reason' => trim($data['reason']),
                'reopened_at' => $reopenedAt->toIso8601String(),
                'reopened_by' => $manager->only(['id', 'name']),
                'reading_snapshot' => $readingSnapshot,
            ], $request);

            $liveTotals = $readings->businessDayTotals($businessDay);
            unset($liveTotals['open_shifts_count'], $liveTotals['daily_order_count']);
            $businessDay->forceFill([
                'status' => 'open',
                'z_reading_number' => null,
                'closed_by' => null,
                'closed_at' => null,
                'cumulative_grand_total' => 0,
                ...$liveTotals,
            ])->save();

            return $businessDay->refresh();
        });

        return response()->json([
            'business_day' => $readings->readingPayload($businessDay, $readings->businessDayTotals($businessDay)),
            'latest_z_reading' => $readings->latestZReading($tenantId, (int) $store->id),
            'business_date_today' => now(config('app.timezone'))->toDateString(),
            'reopened_by' => $manager->only(['id', 'name']),
        ]);
    }

    public function zReadingPreview(
        Request $request,
        BusinessDayReadingService $readings,
        StoreAccessService $storeAccess,
    ): JsonResponse {
        $data = $request->validate([
            'store_uuid' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $store = $storeAccess->resolve($request->user(), $data['store_uuid'] ?? null);
        $businessDay = BusinessDay::query()
            ->where('store_id', $store->id)
            ->where('status', 'open')
            ->latest('opened_at')
            ->first();
        if (! $businessDay) {
            throw ValidationException::withMessages(['business_day' => ['Start a business day before preparing an end-of-day reading.']]);
        }

        $totals = $readings->businessDayTotals($businessDay);

        return response()->json([
            'business_day' => $readings->readingPayload($businessDay, $totals),
            'can_close' => $totals['open_shifts_count'] === 0,
            'open_shifts_count' => $totals['open_shifts_count'],
            'message' => $totals['open_shifts_count'] === 0
                ? 'All cashier shifts are closed.'
                : 'Close all cashier shifts before ending the business day.',
        ]);
    }

    public function end(
        Request $request,
        PosPinService $pins,
        BusinessDayReadingService $readings,
        StoreAccessService $storeAccess,
    ): JsonResponse {
        $this->authorizeManager($request);
        $data = $request->validate([
            'pin' => ['required', 'digits_between:4,6'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'store_uuid' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $manager = $this->requireManagerPin($pins, $data['pin']);
        $store = $storeAccess->resolve($request->user(), $data['store_uuid'] ?? null);

        $businessDay = DB::transaction(function () use ($data, $manager, $readings, $store): BusinessDay {
            $businessDay = BusinessDay::query()
                ->where('store_id', $store->id)
                ->where('status', 'open')
                ->lockForUpdate()
                ->firstOrFail();
            $openShifts = Shift::query()->where('business_day_id', $businessDay->id)
                ->where('status', 'open')->lockForUpdate()->count();
            if ($openShifts > 0) {
                throw ValidationException::withMessages([
                    'shifts' => ["Close all {$openShifts} cashier shift(s) before ending the business day."],
                ]);
            }

            $snapshot = $readings->snapshot($businessDay);
            $businessDay->forceFill([
                ...$snapshot,
                'status' => 'closed',
                'closed_by' => $manager->id,
                'closed_at' => now(),
                'notes' => $data['notes'] ?? $businessDay->notes,
            ])->save();

            return $businessDay->refresh();
        });

        return response()->json([
            'business_day' => $readings->readingPayload($businessDay, $businessDay->only([
                'opening_float_total', 'gross_sales', 'discounts_total', 'loyalty_discounts_total', 'net_sales',
                'cash_total', 'gcash_total', 'maya_total', 'expected_cash_total', 'actual_cash_total',
                'cash_variance_total', 'transactions_count', 'voided_count', 'first_receipt_no', 'last_receipt_no',
            ])),
            'latest_z_reading' => $readings->latestZReading(
                (int) $request->user()->tenant_id,
                (int) $store->id,
            ),
            'business_date_today' => now(config('app.timezone'))->toDateString(),
            'closed_by' => $manager->only(['id', 'name']),
        ]);
    }

    public function xReading(
        Request $request,
        BusinessDayReadingService $readings,
        StoreAccessService $storeAccess,
    ): JsonResponse {
        $data = $request->validate([
            'store_uuid' => ['sometimes', 'nullable', 'uuid'],
            'shift_uuid' => ['sometimes', 'nullable', 'string'],
        ]);
        $store = $storeAccess->resolve($request->user(), $data['store_uuid'] ?? null);
        $query = Shift::query()->where('status', 'open');
        $query->where('store_id', $store->id);
        if ($request->user()->role !== 'tenant_admin') {
            $query->where('cashier_id', $request->user()->id);
        } elseif (! empty($data['shift_uuid'])) {
            $query->where('uuid', $data['shift_uuid']);
        }
        $shift = $query->latest('opened_at')->firstOrFail();

        return response()->json([
            'reading' => 'X-Reading',
            'shift' => $shift->only(['uuid', 'cashier_id', 'opened_at', 'opening_cash', 'status']),
            'totals' => $readings->shiftTotals($shift),
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    public function history(
        Request $request,
        BusinessDayReadingService $readings,
        StoreAccessService $storeAccess,
    ): Response {
        abort_unless(in_array($request->user()->role, ['tenant_admin', 'manager'], true), 403);

        $tenantId = (int) $request->user()->tenant_id;
        $data = $request->validate([
            'store_uuid' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $stores = $storeAccess->storesFor($request->user())->orderBy('name')->get(['id', 'store_uuid', 'name']);
        $storeUuid = $data['store_uuid'] ?? $storeAccess->selectedStoreUuid($request->user());
        $store = $storeUuid === null && $stores->count() > 1
            ? null
            : $storeAccess->resolve($request->user(), $storeUuid);
        $perPage = 25;
        $page = LengthAwarePaginator::resolveCurrentPage();
        $limit = $page * $perPage;
        if ($store === null) {
            return Inertia::render('pos/BusinessDayReports', [
                'readings' => new LengthAwarePaginator([], 0, $perPage, $page, [
                    'path' => $request->url(),
                    'query' => $request->query(),
                ]),
                'stores' => $stores,
                'selectedStoreUuid' => null,
            ]);
        }
        $closedReadingsQuery = BusinessDay::query()
            ->where('tenant_id', $tenantId)
            ->where('store_id', $store->id)
            ->where('status', 'closed')
            ->whereNotNull('z_reading_number');
        $closedReadings = (clone $closedReadingsQuery)
            ->with(['opener:id,name', 'closer:id,name', 'store:id,store_uuid'])
            ->orderByDesc('z_reading_number')
            ->limit($limit)
            ->get()
            ->map(fn (BusinessDay $businessDay): array => $businessDay->toArray());
        $archivedReadings = $readings->archivedZReadings($tenantId, (int) $store->id, $limit)
            ->map(function (array $reading): array {
                $reading['id'] = 'reopened-'.$reading['business_day_id'].'-'.$reading['z_reading_number'];

                return $reading;
            });
        $items = $closedReadings
            ->concat($archivedReadings)
            ->sortByDesc('z_reading_number')
            ->values()
            ->slice(($page - 1) * $perPage, $perPage)
            ->values();
        $total = (clone $closedReadingsQuery)->count()
            + $readings->archivedZReadings($tenantId, (int) $store->id)->count();

        return Inertia::render('pos/BusinessDayReports', [
            'readings' => new LengthAwarePaginator($items, $total, $perPage, $page, [
                'path' => $request->url(),
                'query' => $request->query(),
            ]),
            'stores' => $stores,
            'selectedStoreUuid' => $store->store_uuid,
        ]);
    }

    private function authorizeManager(Request $request): void
    {
        abort_unless(in_array($request->user()->role, ['tenant_admin', 'manager'], true), 403);
    }

    private function requireManagerPin(PosPinService $pins, string $pin): User
    {
        $manager = $pins->matchingUsers($pin)
            ->first(fn (User $user): bool => in_array($user->role, ['tenant_admin', 'manager'], true));
        if (! $manager) {
            throw ValidationException::withMessages([
                'pin' => ['A Tenant Admin or Manager PIN is required for this business-day action.'],
            ]);
        }

        return $manager;
    }
}
