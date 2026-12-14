<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessDay;
use App\Models\CashMovement;
use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryLog;
use App\Models\LoyaltyTransaction;
use App\Models\Modifier;
use App\Models\Payment;
use App\Models\PosCartVoidLog;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shift;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\LoyaltyService;
use App\Services\PosPinService;
use App\Services\SaleTaxService;
use App\Services\SaleVoidingService;
use App\Services\StoreAccessService;
use App\Services\StoreInventoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class SyncController extends Controller
{
    public function pull(
        Request $request,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ): JsonResponse {
        $validated = $request->validate([
            'last_synced_at' => ['nullable', 'date'],
            'store_uuid' => [
                'nullable',
                'uuid',
                Rule::exists('stores', 'store_uuid')->where('tenant_id', $request->user()->tenant_id),
            ],
        ]);
        $store = $storeAccess->resolve($request->user(), $validated['store_uuid'] ?? null);
        $since = isset($validated['last_synced_at'])
            ? Carbon::parse($validated['last_synced_at'])->toDateTimeString()
            : null;
        $changed = static function (Builder $query) use ($since): void {
            if ($since) {
                $query->where('updated_at', '>=', $since);
            }
        };

        $settings = StoreSetting::query();
        if ($since) {
            $settings->where('updated_at', '>=', $since);
        }

        $products = Product::withTrashed()->with(['variants', 'modifiers'])->where(function (Builder $query) use ($since): void {
            if ($since) {
                $query->where('updated_at', '>=', $since);
            }
        })->get();
        $products->each(fn (Product $product) => $product->setAttribute(
            'stock_qty',
            $inventory->stockFor($store, (int) $product->id),
        ));
        $categories = Category::withTrashed()->get();

        $storeSettings = $settings->first();
        if ($storeSettings) {
            $config = $storeSettings->payment_config ?? [];
            foreach (['gcash_qr_path', 'maya_qr_path', 'bank_transfer_qr_path'] as $key) {
                if (! empty($config[$key])) {
                    $config[str_replace('_path', '_url', $key)] = Storage::disk('public')->url($config[$key]);
                }
            }
            $storeSettings->payment_config = $config;
        }

        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        $loyaltyProgram = app(LoyaltyService::class)->enabledProgramFor(
            $tenant,
            app(EntitlementService::class),
        );

        return response()->json([
            'categories' => $categories,
            'products' => $products,
            'store_uuid' => $store->store_uuid,
            'stores' => $storeAccess->storesFor($request->user())->orderBy('id')->get(['store_uuid', 'name']),
            'product_variants' => ProductVariant::withTrashed()->when($since, $changed)->get(),
            'modifiers' => Modifier::withTrashed()->when($since, $changed)->get(),
            'store_settings' => $storeSettings,
            'loyalty_program' => $loyaltyProgram,
            'customers' => $loyaltyProgram
                ? Customer::query()
                    ->when($since, fn (Builder $query) => $query->where('updated_at', '>=', $since))
                    ->orderBy('name')
                    ->get([
                        'id', 'name', 'phone', 'stamps_balance', 'lifetime_stamps', 'points_balance',
                        'lifetime_points', 'total_visits', 'privacy_consent_at',
                    ])
                : [],
            'staff' => User::where('is_active', true)
                ->where(fn ($query) => $query
                    ->where('role', 'tenant_admin')
                    ->orWhereHas('stores', fn ($storesQuery) => $storesQuery->whereKey($store->id)))
                ->get(['id', 'name', 'role'])
                ->map(fn (User $staff): array => [
                    'id' => $staff->id,
                    'name' => $staff->name,
                    'role' => $staff->role,
                ]),
            'synced_at' => now()->toIso8601String(),
        ]);
    }

    public function recordCartVoid(
        Request $request,
        PosPinService $pins,
        StoreAccessService $storeAccess,
    ): JsonResponse {
        $user = $request->user();
        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'store_uuid' => [
                'nullable',
                'uuid',
                Rule::exists('stores', 'store_uuid')->where('tenant_id', $user->tenant_id),
            ],
            'shift_uuid' => ['nullable', 'uuid'],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('tenant_id', $user->tenant_id)],
            'product_name' => ['required', 'string', 'max:255'],
            'qty_removed' => ['required', 'numeric', 'gt:0'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'amount_voided' => ['required', 'numeric', 'min:0'],
            'action_type' => ['required', Rule::in(['decrease_qty', 'remove_item', 'clear_cart'])],
            'reason' => ['nullable', 'string', 'max:1000'],
            'occurred_at' => ['required', 'date'],
            'authorized_by_user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('tenant_id', $user->tenant_id)->where('is_active', true),
            ],
            'manager_pin' => ['nullable', 'digits_between:4,6'],
        ]);
        $store = $storeAccess->resolve($user, $data['store_uuid'] ?? null);
        $settings = StoreSetting::query()->first();
        $authorizedBy = null;
        if (! empty($data['manager_pin'])) {
            $authorizedBy = $pins->matchingUsers($data['manager_pin'])
                ->first(fn (User $candidate): bool => in_array($candidate->role, ['tenant_admin', 'manager'], true)
                    && ($candidate->role === 'tenant_admin'
                        || $storeAccess->storesFor($candidate)->whereKey($store->id)->exists()));
            if (! $authorizedBy) {
                throw ValidationException::withMessages([
                    'manager_pin' => ['A valid active Manager or Owner PIN is required.'],
                ]);
            }
        } elseif (! empty($data['authorized_by_user_id'])) {
            $authorizedBy = User::query()->whereKey($data['authorized_by_user_id'])
                ->whereIn('role', ['tenant_admin', 'manager'])
                ->where('is_active', true)
                ->first();
            if (! $authorizedBy) {
                throw ValidationException::withMessages([
                    'authorized_by_user_id' => ['The authorizing user must be an active Manager or Owner.'],
                ]);
            }
        } elseif (in_array($user->role, ['tenant_admin', 'manager'], true)) {
            $authorizedBy = $user;
        }
        if ($authorizedBy?->role === 'manager'
            && ! $storeAccess->storesFor($authorizedBy)->whereKey($store->id)->exists()) {
            throw ValidationException::withMessages([
                'authorized_by_user_id' => ['The authorizing Manager is not assigned to this branch.'],
            ]);
        }

        if ($authorizedBy && empty($data['manager_pin']) && $authorizedBy->id !== $user->id) {
            throw ValidationException::withMessages([
                'manager_pin' => ['A Manager or Owner must authorize this action with their own active session or PIN.'],
            ]);
        }
        if ($settings?->require_pin_for_line_void && ! $authorizedBy) {
            throw ValidationException::withMessages([
                'manager_pin' => ['A Manager or Owner PIN is required before removing cart items.'],
            ]);
        }
        if (($settings?->require_pin_for_line_void || $authorizedBy) && empty($data['reason'])) {
            throw ValidationException::withMessages([
                'reason' => ['Provide a reason for this cart void.'],
            ]);
        }

        $log = $this->persistCartVoid($data, $user, $authorizedBy, $store);

        return response()->json(['cart_void' => $log]);
    }

    public function quickStockIn(
        Request $request,
        PosPinService $pins,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ): JsonResponse {
        $user = $request->user();
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('tenant_id', $user->tenant_id)],
            'store_uuid' => [
                'nullable',
                'uuid',
                Rule::exists('stores', 'store_uuid')->where('tenant_id', $user->tenant_id),
            ],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'manager_pin' => ['required', 'digits_between:4,6'],
            'batch_number' => ['nullable', 'string', 'max:255'],
            'expiry_date' => ['nullable', 'date'],
        ]);
        $store = $storeAccess->resolve($user, $data['store_uuid'] ?? null);
        $manager = $pins->matchingUsers($data['manager_pin'])
            ->first(fn (User $candidate): bool => in_array($candidate->role, ['tenant_admin', 'manager'], true)
                && ($candidate->role === 'tenant_admin'
                    || $storeAccess->storesFor($candidate)->whereKey($store->id)->exists()));
        if (! $manager) {
            throw ValidationException::withMessages([
                'manager_pin' => ['A valid active Manager or Owner PIN is required.'],
            ]);
        }

        $settings = StoreSetting::query()->first();
        if (! in_array('specialty_expiry', $settings?->enabled_modules ?? [], true)) {
            $data['batch_number'] = null;
            $data['expiry_date'] = null;
        }

        $product = DB::transaction(function () use ($data, $manager, $user, $store, $inventory): Product {
            $product = Product::query()->lockForUpdate()->findOrFail($data['product_id']);
            $quantityAfter = $inventory->change($product, $store, (float) $data['quantity']);
            $product->refresh();
            $product->setAttribute('stock_qty', $quantityAfter);
            InventoryLog::create([
                'store_id' => $store->id,
                'product_id' => $product->id,
                'user_id' => $manager->id,
                'type' => 'stock_in',
                'qty_change' => $data['quantity'],
                'qty_after' => $quantityAfter,
                'notes' => 'POS manager quick stock-in by '.$user->name,
                'batch_number' => $data['batch_number'] ?? null,
                'expiry_date' => $data['expiry_date'] ?? null,
            ]);

            return $product;
        });

        return response()->json(['product' => $product]);
    }

    public function push(
        Request $request,
        SaleTaxService $taxes,
        StoreInventoryService $inventory,
        StoreAccessService $storeAccess,
    ): JsonResponse {
        $request->validate([
            'shifts' => ['sometimes', 'array'],
            'cash_movements' => ['sometimes', 'array'],
            'sales' => ['sometimes', 'array'],
            'cart_voids' => ['sometimes', 'array'],
        ]);

        $user = $request->user();
        $synced = ['shifts' => [], 'cash_movements' => [], 'sales' => [], 'cart_voids' => []];
        $errors = ['shifts' => [], 'cash_movements' => [], 'sales' => [], 'cart_voids' => []];
        $loyaltyResults = [];
        $dailyOrderNumbers = [];
        $saleIds = [];
        $summaryShiftUuids = [];

        foreach ($request->input('shifts', []) as $index => $payload) {
            $uuid = is_array($payload) ? ($payload['uuid'] ?? (string) $index) : (string) $index;
            try {
                $this->syncShift($payload, $user, $storeAccess);
                $synced['shifts'][] = $uuid;
                $summaryShiftUuids[$uuid] = true;
            } catch (ValidationException $exception) {
                $errors['shifts'][] = ['uuid' => $uuid, 'message' => collect($exception->errors())->flatten()->implode(' ')];
            } catch (Throwable $exception) {
                Log::error('Shift sync failed.', ['uuid' => $uuid, 'exception' => $exception]);
                $errors['shifts'][] = ['uuid' => $uuid, 'message' => 'Unable to sync this shift due to a server error.'];
            }
        }

        foreach ($request->input('cash_movements', []) as $index => $payload) {
            $uuid = is_array($payload) ? ($payload['uuid'] ?? (string) $index) : (string) $index;
            try {
                $this->syncCashMovement($payload, $user);
                $synced['cash_movements'][] = $uuid;
            } catch (ValidationException $exception) {
                $errors['cash_movements'][] = ['uuid' => $uuid, 'message' => collect($exception->errors())->flatten()->implode(' ')];
            } catch (Throwable $exception) {
                Log::error('Cash movement sync failed.', ['uuid' => $uuid, 'exception' => $exception]);
                $errors['cash_movements'][] = ['uuid' => $uuid, 'message' => 'Unable to sync this cash movement due to a server error.'];
            }
        }

        foreach ($request->input('sales', []) as $index => $payload) {
            $uuid = is_array($payload) ? ($payload['uuid'] ?? (string) $index) : (string) $index;
            try {
                $sale = $this->syncSale($payload, $user, $taxes, $inventory, $storeAccess);
                $synced['sales'][] = $uuid;
                $dailyOrderNumbers[$uuid] = $sale->daily_order_no;
                $saleIds[$uuid] = $sale->id;
                $summaryShiftUuids[$payload['shift_uuid']] = true;
                if ($sale->customer_id) {
                    $customer = $sale->customer()->first();
                    if ($customer) {
                        $transactions = LoyaltyTransaction::query()->where('sale_id', $sale->id)->get();
                        $loyaltyResults[$uuid] = [
                            'customer_id' => $customer->id,
                            'phone' => $customer->phone,
                            'program_type' => $sale->loyalty_program_type ?? 'stamps',
                            'stamps_balance' => $sale->loyalty_balance_after ?? $customer->stamps_balance,
                            'lifetime_stamps' => $customer->lifetime_stamps,
                            'points_balance' => $sale->loyalty_points_balance_after ?? $customer->points_balance,
                            'lifetime_points' => $customer->lifetime_points,
                            'total_visits' => $customer->total_visits,
                            'stamps_earned' => $sale->loyalty_stamps_earned ?? (int) $transactions->where('type', 'earn')->sum('stamps_delta'),
                            'stamps_redeemed' => $sale->loyalty_stamps_redeemed ?? abs((int) $transactions->where('type', 'redeem')->sum('stamps_delta')),
                            'stamps_required' => $sale->loyalty_stamps_required,
                            'points_earned' => $sale->loyalty_points_earned ?? (int) $transactions->where('type', 'earn')->sum('points_delta'),
                            'points_redeemed' => $sale->loyalty_points_redeemed ?? abs((int) $transactions->where('type', 'redeem')->sum('points_delta')),
                        ];
                    }
                }
            } catch (ValidationException $exception) {
                $errors['sales'][] = ['uuid' => $uuid, 'message' => collect($exception->errors())->flatten()->implode(' ')];
            } catch (Throwable $exception) {
                Log::error('Sale sync failed.', ['uuid' => $uuid, 'exception' => $exception]);
                $errors['sales'][] = ['uuid' => $uuid, 'message' => 'Unable to sync this sale due to a server error.'];
            }
        }

        foreach ($request->input('cart_voids', []) as $index => $payload) {
            $uuid = is_array($payload) ? ($payload['uuid'] ?? (string) $index) : (string) $index;
            try {
                $this->syncCartVoid($payload, $user, $storeAccess);
                $synced['cart_voids'][] = $uuid;
            } catch (ValidationException $exception) {
                $errors['cart_voids'][] = ['uuid' => $uuid, 'message' => collect($exception->errors())->flatten()->implode(' ')];
            } catch (Throwable $exception) {
                Log::error('Cart void sync failed.', ['uuid' => $uuid, 'exception' => $exception]);
                $errors['cart_voids'][] = ['uuid' => $uuid, 'message' => 'Unable to sync this cart void due to a server error.'];
            }
        }

        $shiftSummaries = Shift::query()
            ->whereIn('uuid', array_keys($summaryShiftUuids))
            ->get([
                'uuid', 'status', 'opened_at', 'closed_at', 'opening_cash', 'total_cash_sales',
                'total_ewallet_sales', 'total_cash_in', 'total_cash_out', 'expected_cash', 'actual_cash',
            ])
            ->keyBy('uuid');

        return response()->json([
            'synced_uuids' => $synced,
            'errors' => $errors,
            'shift_summaries' => $shiftSummaries,
            'loyalty_results' => $loyaltyResults,
            'daily_order_numbers' => $dailyOrderNumbers,
            'sale_ids' => $saleIds,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function syncCartVoid(array $payload, User $user, StoreAccessService $storeAccess): PosCartVoidLog
    {
        $data = Validator::make($payload, [
            'uuid' => ['required', 'uuid'],
            'store_uuid' => [
                'nullable',
                'uuid',
                Rule::exists('stores', 'store_uuid')->where('tenant_id', $user->tenant_id),
            ],
            'shift_uuid' => ['nullable', 'uuid'],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('tenant_id', $user->tenant_id)],
            'product_name' => ['required', 'string', 'max:255'],
            'qty_removed' => ['required', 'numeric', 'gt:0'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'amount_voided' => ['required', 'numeric', 'min:0'],
            'action_type' => ['required', Rule::in(['decrease_qty', 'remove_item', 'clear_cart'])],
            'reason' => ['nullable', 'string', 'max:1000'],
            'occurred_at' => ['required', 'date'],
            'authorized_by_user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('tenant_id', $user->tenant_id)->where('is_active', true),
            ],
            'offline_authorized' => ['sometimes', 'boolean'],
        ])->validate();
        $store = $storeAccess->resolve($user, $data['store_uuid'] ?? null);
        $authorizedBy = null;
        if (! empty($data['authorized_by_user_id'])) {
            $authorizedBy = User::query()->whereKey($data['authorized_by_user_id'])
                ->whereIn('role', ['tenant_admin', 'manager'])
                ->where('is_active', true)
                ->first();
            if (! $authorizedBy) {
                throw ValidationException::withMessages([
                    'authorized_by_user_id' => ['The authorizing user must be an active Manager or Owner.'],
                ]);
            }
        }
        if ($authorizedBy?->role === 'manager'
            && ! $storeAccess->storesFor($authorizedBy)->whereKey($store->id)->exists()) {
            throw ValidationException::withMessages([
                'authorized_by_user_id' => ['The authorizing Manager is not assigned to this branch.'],
            ]);
        }

        $settings = StoreSetting::query()->first();
        if ($settings?->require_pin_for_line_void
            && (! $authorizedBy || ! ($data['offline_authorized'] ?? false))) {
            throw ValidationException::withMessages([
                'authorized_by_user_id' => ['A verified Manager or Owner PIN is required for this cart void.'],
            ]);
        }
        if (($settings?->require_pin_for_line_void || $authorizedBy) && empty($data['reason'])) {
            throw ValidationException::withMessages([
                'reason' => ['Provide a reason for this cart void.'],
            ]);
        }

        return $this->persistCartVoid($data, $user, $authorizedBy, $store);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function persistCartVoid(array $data, User $cashier, ?User $authorizedBy, Store $store): PosCartVoidLog
    {
        $existing = PosCartVoidLog::query()->where('uuid', $data['uuid'])->first();
        if ($existing) {
            abort_unless((int) $existing->store_id === (int) $store->id, 404);

            return $existing;
        }

        $expectedAmount = round((float) $data['qty_removed'] * (float) $data['unit_price'], 2);
        if (abs($expectedAmount - (float) $data['amount_voided']) > 0.01) {
            throw ValidationException::withMessages([
                'amount_voided' => ['The voided amount must equal quantity removed multiplied by unit price.'],
            ]);
        }

        $shift = ! empty($data['shift_uuid'])
            ? Shift::query()->where('uuid', $data['shift_uuid'])->firstOrFail()
            : Shift::query()
                ->where('store_id', $store->id)
                ->where('cashier_id', $cashier->id)
                ->where('status', 'open')
                ->latest('opened_at')
                ->first();
        if ($shift && $shift->store_id !== null && (int) $shift->store_id !== (int) $store->id) {
            abort(404);
        }
        if ($shift && $cashier->role !== 'tenant_admin'
            && (! $cashier->stores()->whereKey($store->id)->exists()
                || ($cashier->role !== 'manager' && (int) $shift->cashier_id !== (int) $cashier->id))) {
            abort(404);
        }
        if ($shift && $shift->store_id === null) {
            $shift->update(['store_id' => $store->id]);
        }

        $businessDay = $shift?->business_day_id
            ? BusinessDay::query()->find($shift->business_day_id)
            : BusinessDay::query()
                ->where('store_id', $store->id)
                ->where('status', 'open')
                ->latest('opened_at')
                ->first();

        return PosCartVoidLog::create([
            'uuid' => $data['uuid'],
            'store_id' => $store->id,
            'business_day_id' => $businessDay?->id,
            'shift_id' => $shift?->id,
            'cashier_user_id' => $cashier->id,
            'authorized_by_user_id' => $authorizedBy?->id,
            'product_id' => $data['product_id'],
            'product_name' => $data['product_name'],
            'qty_removed' => $data['qty_removed'],
            'unit_price' => $data['unit_price'],
            'amount_voided' => $data['amount_voided'],
            'reason' => $data['reason'] ?? null,
            'action_type' => $data['action_type'],
            'occurred_at' => $data['occurred_at'],
        ]);
    }

    private function syncShift(array $payload, User $user, StoreAccessService $storeAccess): Shift
    {
        Validator::make($payload, [
            'uuid' => ['required', 'uuid'],
            'store_uuid' => ['nullable', 'uuid'],
            'opened_at' => ['required', 'date'],
            'opening_cash' => ['required', 'numeric', 'min:0'],
            'closed_at' => ['nullable', 'date'],
            'actual_cash' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', 'in:open,closed'],
            'device_name' => ['nullable', 'string', 'max:255'],
            'cashier_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('tenant_id', $user->tenant_id)->where('is_active', true),
            ],
            'business_day_id' => [
                'nullable',
                'integer',
                Rule::exists('business_days', 'id')->where('tenant_id', $user->tenant_id),
            ],
            'notes' => ['nullable', 'string'],
        ])->validate();

        return DB::transaction(function () use ($payload, $user, $storeAccess): Shift {
            $cashierId = (int) ($payload['cashier_id'] ?? $user->id);
            if ($cashierId !== $user->id && $user->role !== 'tenant_admin') {
                throw ValidationException::withMessages(['cashier_id' => ['You cannot sync a shift for another team member.']]);
            }
            $requestedStoreUuid = $payload['store_uuid'] ?? null;
            $shift = Shift::where('uuid', $payload['uuid'])->lockForUpdate()->first();
            $store = $shift?->store_id !== null
                ? Store::query()->whereKey($shift->store_id)->where('tenant_id', $user->tenant_id)->firstOrFail()
                : $storeAccess->resolve($user, $requestedStoreUuid);
            if ($requestedStoreUuid !== null && $requestedStoreUuid !== $store->store_uuid) {
                throw ValidationException::withMessages(['store_uuid' => ['The shift branch cannot be changed.']]);
            }
            if ($shift !== null && $shift->store_id === null) {
                $shift->update(['store_id' => $store->id]);
            }
            if (! $shift) {
                if (Shift::query()->where('cashier_id', $cashierId)->where('status', 'open')->exists()) {
                    throw ValidationException::withMessages(['shift' => ['This team member already has an open shift.']]);
                }
                if (isset($payload['business_day_id'])) {
                    $businessDay = BusinessDay::query()
                        ->whereKey($payload['business_day_id'])
                        ->where('store_id', $store->id)
                        ->first();
                    if (! $businessDay) {
                        throw ValidationException::withMessages([
                            'business_day_id' => ['The business day does not belong to the selected store.'],
                        ]);
                    }
                } else {
                    $businessDay = BusinessDay::query()
                        ->where('store_id', $store->id)
                        ->where('status', 'open')
                        ->lockForUpdate()
                        ->first();
                    if (! $businessDay) {
                        throw ValidationException::withMessages([
                            'business_day' => ['Start the business day before syncing a cashier shift.'],
                        ]);
                    }
                }
                $shift = Shift::create([
                    'uuid' => $payload['uuid'],
                    'store_id' => $store->id,
                    'cashier_id' => $cashierId,
                    'business_day_id' => $businessDay->id,
                    'device_name' => $payload['device_name'] ?? null,
                    'opened_at' => $payload['opened_at'],
                    'opening_cash' => $payload['opening_cash'],
                    'expected_cash' => $payload['opening_cash'],
                    'status' => 'open',
                    'notes' => $payload['notes'] ?? null,
                ]);
                $businessDay->increment('opening_float_total', (float) $payload['opening_cash']);
            } elseif (! $this->canManageShift($user, $shift)) {
                throw ValidationException::withMessages(['shift' => ['This shift is not available to this user.']]);
            }

            if (($payload['status'] ?? null) === 'closed' || ! empty($payload['closed_at'])) {
                $shift->refresh();
                if ($shift->status !== 'closed') {
                    $shift->closed_at = $payload['closed_at'] ?? now();
                    $shift->actual_cash = $payload['actual_cash'] ?? null;
                    $shift->status = 'closed';
                    $shift->expected_cash = $this->expectedCash($shift);
                    $shift->short_over = $shift->actual_cash === null
                        ? null
                        : (float) $shift->actual_cash - (float) $shift->expected_cash;
                    $shift->save();
                }
            }

            return $shift;
        });
    }

    private function syncCashMovement(array $payload, User $user): CashMovement
    {
        Validator::make($payload, [
            'uuid' => ['required', 'uuid'],
            'shift_uuid' => ['required', 'uuid'],
            'type' => ['required', 'in:in,out'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'max:255'],
            'recorded_at' => ['nullable', 'date'],
        ])->validate();

        return DB::transaction(function () use ($payload, $user): CashMovement {
            $existing = CashMovement::where('uuid', $payload['uuid'])->first();
            if ($existing) {
                return $existing;
            }

            $shift = Shift::where('uuid', $payload['shift_uuid'])->lockForUpdate()->firstOrFail();
            $recordedAt = Carbon::parse($payload['recorded_at'] ?? now());
            if (! $this->canManageShift($user, $shift)
                || ($shift->status === 'closed' && (! $shift->closed_at || $recordedAt->gt($shift->closed_at)))) {
                throw ValidationException::withMessages(['shift' => ['Cash movements must belong to this user and be recorded before the shift closes.']]);
            }

            $movement = CashMovement::create([
                'uuid' => $payload['uuid'],
                'shift_id' => $shift->id,
                'user_id' => $user->id,
                'type' => $payload['type'],
                'amount' => $payload['amount'],
                'reason' => $payload['reason'],
                'recorded_at' => $recordedAt,
            ]);

            $field = $payload['type'] === 'in' ? 'total_cash_in' : 'total_cash_out';
            $shift->increment($field, $payload['amount']);
            $shift->refresh();
            $this->refreshShiftCash($shift);

            return $movement;
        });
    }

    private function syncSale(
        array $payload,
        User $user,
        SaleTaxService $taxes,
        StoreInventoryService $inventory,
        StoreAccessService $storeAccess,
    ): Sale {
        Validator::make($payload, [
            'uuid' => ['required', 'uuid'],
            'shift_uuid' => ['required', 'uuid'],
            'store_uuid' => [
                'nullable',
                'uuid',
                Rule::exists('stores', 'store_uuid')->where('tenant_id', $user->tenant_id),
            ],
            'order_number' => ['required', 'string', 'max:255'],
            'subtotal' => ['required', 'numeric', 'min:0'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_reason' => ['nullable', 'string', 'max:255'],
            'order_type' => ['nullable', 'in:dine_in,take_out,delivery'],
            'table_label' => ['nullable', 'string', 'max:100'],
            'grand_total' => ['required', 'numeric', 'min:0'],
            'total_cost' => ['nullable', 'numeric', 'min:0'],
            'sold_at' => ['required', 'date'],
            'status' => ['nullable', 'in:completed,voided'],
            'offline_queued' => ['sometimes', 'boolean'],
            'customer_id' => [
                'nullable',
                'integer',
                'min:1',
                Rule::exists('customers', 'id')->where('tenant_id', $user->tenant_id),
            ],
            'customer_snapshot' => ['nullable', 'array'],
            'customer_snapshot.name' => ['required_with:customer_snapshot', 'string', 'max:255'],
            'customer_snapshot.phone' => ['required_with:customer_snapshot', 'string', 'regex:/^09[0-9]{9}$/'],
            'customer_snapshot.privacy_consent' => ['nullable', 'boolean'],
            'customer_snapshot.privacy_consent_at' => ['nullable', 'date'],
            'loyalty_redeem' => ['sometimes', 'boolean'],
            'loyalty_discount_php' => ['nullable', 'numeric', 'min:0'],
            'loyalty_points_redeemed' => ['sometimes', 'integer', 'min:0'],
            'loyalty_reward_item_uuid' => ['nullable', 'uuid'],
            'void_reason' => ['required_if:status,voided', 'nullable', 'string', 'max:1000'],
            'manager_pin' => ['required_if:status,voided', 'nullable', 'digits_between:4,6'],
            'sale_items' => ['required', 'array', 'min:1'],
            'sale_items.*.uuid' => ['required', 'uuid'],
            'sale_items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('tenant_id', $user->tenant_id)],
            'sale_items.*.product_variant_id' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->where('tenant_id', $user->tenant_id)],
            'sale_items.*.product_name' => ['required', 'string', 'max:255'],
            'sale_items.*.variant_name' => ['nullable', 'string', 'max:255'],
            'sale_items.*.modifiers_json' => ['nullable', 'array'],
            'sale_items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'sale_items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'sale_items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'sale_items.*.line_total' => ['required', 'numeric', 'min:0'],
            'sale_items.*.assigned_staff_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('tenant_id', $user->tenant_id)->where('is_active', true),
            ],
            'sale_items.*.service_status' => ['nullable', 'in:pending,ready,claimed'],
            'sale_items.*.item_note' => ['nullable', 'string', 'max:1000'],
            'sale_items.*.unit_name' => ['nullable', 'string', 'max:40'],
            'sale_items.*.batch_number' => ['nullable', 'string', 'max:255'],
            'sale_items.*.expiry_date' => ['nullable', 'date'],
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.uuid' => ['required', 'uuid'],
            'payments.*.method' => ['required', 'in:cash,gcash,maya,bank_transfer'],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'payments.*.amount_tendered' => ['nullable', 'numeric', 'min:0'],
            'payments.*.change_amount' => ['nullable', 'numeric', 'min:0'],
            'payments.*.reference_number' => ['nullable', 'string', 'max:255'],
            'payments.*.paid_at' => ['required', 'date'],
        ])->validate();

        $paymentTotal = collect($payload['payments'])->sum(fn (array $payment): float => (float) $payment['amount']);
        if (abs($paymentTotal - (float) $payload['grand_total']) > 0.01) {
            throw ValidationException::withMessages(['payments' => ['Payment amounts must equal the sale total.']]);
        }

        $itemTotal = collect($payload['sale_items'])->sum(fn (array $item): float => (float) $item['line_total']);
        if (abs($itemTotal - (float) $payload['subtotal']) > 0.01) {
            throw ValidationException::withMessages(['sale_items' => ['Item totals must equal the sale subtotal.']]);
        }

        if (abs((float) $payload['subtotal'] - (float) ($payload['discount_amount'] ?? 0) - (float) $payload['grand_total']) > 0.01) {
            throw ValidationException::withMessages(['grand_total' => ['The sale total must equal subtotal less discount.']]);
        }

        foreach ($payload['sale_items'] as $item) {
            if (! empty($item['product_variant_id']) && ! ProductVariant::whereKey($item['product_variant_id'])
                ->where('product_id', $item['product_id'])->exists()) {
                throw ValidationException::withMessages(['sale_items' => ['A selected variant does not belong to its product.']]);
            }
        }

        return DB::transaction(function () use ($payload, $user, $taxes, $inventory, $storeAccess): Sale {
            $existing = Sale::where('uuid', $payload['uuid'])->lockForUpdate()->first();
            if ($existing) {
                if ($user->role !== 'tenant_admin'
                    && ! $user->stores()->whereKey($existing->store_id)->exists()) {
                    abort(404);
                }
                if (($payload['status'] ?? 'completed') === 'voided' && $existing->status !== 'voided') {
                    app(SaleVoidingService::class)->void($existing, $payload['manager_pin'], $payload['void_reason'], $user);
                }

                return $existing->refresh();
            }

            app(EntitlementService::class)->assertMonthlySalesCapacity(
                Tenant::query()->findOrFail($user->tenant_id),
            );

            $shift = Shift::where('uuid', $payload['shift_uuid'])->lockForUpdate()->firstOrFail();
            $store = $shift->store_id === null
                ? $storeAccess->resolve($user, $payload['store_uuid'] ?? null)
                : Store::query()
                    ->whereKey($shift->store_id)
                    ->where('tenant_id', $user->tenant_id)
                    ->firstOrFail();
            if (isset($payload['store_uuid']) && $payload['store_uuid'] !== $store->store_uuid) {
                throw ValidationException::withMessages([
                    'store_uuid' => ['The sale branch must match the shift branch.'],
                ]);
            }
            if ($shift->store_id === null) {
                $shift->update(['store_id' => $store->id]);
            }
            if ($user->role !== 'tenant_admin'
                && ! $user->stores()->whereKey($store->id)->exists()) {
                throw ValidationException::withMessages([
                    'shift' => ['This shift belongs to a branch you cannot access.'],
                ]);
            }
            if ($shift->status === 'closed'
                && (bool) $shift->is_v15_immutable
                && $shift->z_snapshot_json !== null) {
                throw ValidationException::withMessages([
                    'shift' => ['Open a shift before completing an online sale.'],
                ]);
            }
            if (! ($payload['offline_queued'] ?? true) && $shift->status !== 'open') {
                throw ValidationException::withMessages(['shift' => ['Open a shift before completing an online sale.']]);
            }
            $soldAt = Carbon::parse($payload['sold_at']);
            if (! $this->canManageShift($user, $shift)
                || ($shift->status === 'closed' && (! $shift->closed_at || $soldAt->gt($shift->closed_at)))) {
                throw ValidationException::withMessages(['shift' => ['Sales must belong to this user and be recorded before the shift closes.']]);
            }

            $settings = StoreSetting::query()->first();
            $products = [];
            $requestedQuantities = [];
            foreach ($payload['sale_items'] as $item) {
                $product = Product::withTrashed()->whereKey($item['product_id'])->lockForUpdate()->firstOrFail();
                $products[$product->id] = $product;
                $requestedQuantities[$product->id] = ($requestedQuantities[$product->id] ?? 0)
                    + (float) $item['quantity'];
            }
            if (! ($settings?->allow_negative_stock ?? false)) {
                foreach ($requestedQuantities as $productId => $quantity) {
                    $product = $products[$productId];
                    if ($product->track_inventory && $quantity > $inventory->stockFor($store, (int) $productId)) {
                        throw ValidationException::withMessages([
                            'sale_items' => ["Insufficient stock for {$product->name}."],
                        ]);
                    }
                }
            }

            $taxSnapshot = $taxes->calculate(
                $payload['sale_items'],
                $products,
                (float) $payload['subtotal'],
                (float) ($payload['discount_amount'] ?? 0),
                (float) ($payload['loyalty_discount_php'] ?? 0),
                $payload['discount_reason'] ?? null,
                $settings,
            );

            $sale = Sale::create([
                'uuid' => $payload['uuid'],
                'store_id' => $store->id,
                'shift_id' => $shift->id,
                'business_day_id' => $shift->business_day_id,
                'cashier_id' => $shift->cashier_id,
                'order_number' => $payload['order_number'],
                'daily_order_no' => $this->nextDailyOrderNumber($shift),
                'subtotal' => $payload['subtotal'],
                'discount_amount' => $payload['discount_amount'] ?? 0,
                'loyalty_discount_php' => $payload['loyalty_discount_php'] ?? 0,
                'discount_reason' => $payload['discount_reason'] ?? null,
                'order_type' => $payload['order_type'] ?? null,
                'table_label' => $payload['table_label'] ?? null,
                'grand_total' => $payload['grand_total'],
                'taxable_sales_total' => $taxSnapshot['taxable_sales_total'],
                'vat_amount' => $taxSnapshot['vat_amount'],
                'vat_exempt_sales_total' => $taxSnapshot['vat_exempt_sales_total'],
                'zero_rated_sales_total' => $taxSnapshot['zero_rated_sales_total'],
                'senior_pwd_discount_amount' => $taxSnapshot['senior_pwd_discount_amount'],
                'total_cost' => $payload['total_cost'] ?? collect($payload['sale_items'])->sum(fn (array $item): float => (float) $item['unit_cost'] * (float) $item['quantity']),
                'status' => 'completed',
                'sold_at' => $payload['sold_at'],
                'customer_id' => $payload['customer_id'] ?? null,
            ]);

            foreach ($payload['sale_items'] as $item) {
                $product = $products[$item['product_id']];
                $assignedStaff = isset($item['assigned_staff_id'])
                    ? User::whereKey($item['assigned_staff_id'])->lockForUpdate()->firstOrFail()
                    : null;
                SaleItem::create([
                    'uuid' => $item['uuid'],
                    'sale_id' => $sale->id,
                    'product_id' => $item['product_id'],
                    'product_variant_id' => $item['product_variant_id'] ?? null,
                    'product_name' => $item['product_name'],
                    'variant_name' => $item['variant_name'] ?? null,
                    'unit_name' => $item['unit_name'] ?? $product->unit_name,
                    'batch_number' => $item['batch_number'] ?? $product->batch_number,
                    'expiry_date' => $item['expiry_date'] ?? $product->expiry_date,
                    'modifiers_json' => $item['modifiers_json'] ?? null,
                    'quantity' => $item['quantity'],
                    'unit_cost' => $item['unit_cost'],
                    'unit_price' => $item['unit_price'],
                    'line_total' => $item['line_total'],
                    'tax_category_snapshot' => $taxSnapshot['tax_categories'][$product->id] ?? null,
                    'assigned_staff_id' => $assignedStaff?->id,
                    'service_status' => $item['service_status'] ?? null,
                    'item_note' => $item['item_note'] ?? null,
                    'commission_amount' => $assignedStaff
                        ? round((float) $item['line_total'] * (float) $assignedStaff->commission_rate / 100, 2)
                        : 0,
                ]);

                if ($product->track_inventory) {
                    $storeStock = $inventory->change($product, $store, -(float) $item['quantity']);
                    $product->refresh();
                    InventoryLog::create([
                        'store_id' => $store->id,
                        'product_id' => $product->id,
                        'user_id' => $user->id,
                        'reference_uuid' => $sale->uuid,
                        'type' => 'sale',
                        'qty_change' => -$item['quantity'],
                        'qty_after' => $storeStock,
                        'notes' => 'Sale '.$sale->order_number,
                    ]);
                }
            }

            foreach ($payload['payments'] as $payment) {
                Payment::create([...$payment, 'sale_id' => $sale->id]);
            }

            app(LoyaltyService::class)->applyToSale($sale, $payload, $user, app(EntitlementService::class));
            $this->adjustShiftSales($shift, $sale, 1);
            if (($payload['status'] ?? 'completed') === 'voided') {
                app(SaleVoidingService::class)->void($sale, $payload['manager_pin'], $payload['void_reason'], $user);
            }

            return $sale->refresh();
        });
    }

    private function adjustShiftSales(Shift $shift, Sale $sale, int $direction): void
    {
        foreach ($sale->payments as $payment) {
            $field = $payment->method === 'cash' ? 'total_cash_sales' : 'total_ewallet_sales';
            $shift->increment($field, (float) $payment->amount * $direction);
        }

        $shift->refresh();
        $this->refreshShiftCash($shift);
    }

    private function refreshShiftCash(Shift $shift): void
    {
        $expectedCash = $this->expectedCash($shift);
        $shift->update([
            'expected_cash' => $expectedCash,
            'short_over' => $shift->status === 'closed' && $shift->actual_cash !== null
                ? (float) $shift->actual_cash - $expectedCash
                : $shift->short_over,
        ]);
    }

    private function expectedCash(Shift $shift): float
    {
        return (float) $shift->opening_cash + (float) $shift->total_cash_sales
            + (float) $shift->total_cash_in - (float) $shift->total_cash_out;
    }

    private function canManageShift(User $user, Shift $shift): bool
    {
        if ($user->role === 'tenant_admin') {
            return true;
        }

        return $shift->store_id !== null
            && $user->stores()->whereKey($shift->store_id)->exists()
            && ($user->role === 'manager' || $shift->cashier_id === $user->id);
    }

    private function nextDailyOrderNumber(Shift $shift): ?int
    {
        if (! $shift->business_day_id) {
            return null;
        }

        $businessDay = BusinessDay::query()->whereKey($shift->business_day_id)->lockForUpdate()->firstOrFail();

        return (int) $businessDay->sales()->max('daily_order_no') + 1;
    }
}
