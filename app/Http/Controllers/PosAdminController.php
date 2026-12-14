<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\InventoryLog;
use App\Models\LoyaltyProgram;
use App\Models\Modifier;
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
use App\Services\PosPinService;
use App\Services\SaleVoidingService;
use App\Services\StoreAccessService;
use App\Services\StoreInventoryService;
use App\Services\TenantAuditLogger;
use App\Services\TenantMediaService;
use App\Support\StoreArchetypes;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PosAdminController extends Controller
{
    public function products(
        Request $request,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ): Response {
        $selectionPage = $this->storeSelectionPage($request, $storeAccess, '/products', 'Select a store for products');
        if ($selectionPage !== null) {
            return $selectionPage;
        }
        $settings = StoreSetting::query()->first();
        $store = $storeAccess->resolve(
            $request->user(),
            $request->query('store_uuid'),
        );
        $products = Product::with(['category', 'variants', 'modifiers'])->orderBy('name')->get();
        $products->each(fn (Product $product) => $product->setAttribute(
            'stock_qty',
            $inventory->stockFor($store, (int) $product->id),
        ));

        return Inertia::render('pos/Products', [
            'products' => $products,
            'categories' => Category::orderBy('sort_order')->orderBy('name')->get(),
            'modifiers' => Modifier::with('products:id')->orderBy('name')->get(),
            'selectedStoreUuid' => $store->store_uuid,
            'storeMode' => $settings?->store_mode ?? 'retail',
            'enabledModules' => $settings?->enabled_modules ?? [$settings?->store_mode ?? 'retail'],
            'vatRegistered' => $settings?->vat_registered ?? false,
        ]);
    }

    public function saveProduct(
        Request $request,
        TenantMediaService $media,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
        ?Product $product = null,
    ): RedirectResponse {
        $validated = $request->validate([
            'store_uuid' => ['nullable', 'uuid', Rule::exists('stores', 'store_uuid')->where('tenant_id', $request->user()->tenant_id)],
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:255'],
            'barcode' => ['nullable', 'string', 'max:255'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'tax_category' => ['nullable', Rule::in(['standard', 'exempt', 'zero_rated'])],
            'stock_qty' => [$product ? 'nullable' : 'required', 'numeric', 'min:0'],
            'low_stock_threshold' => ['required', 'numeric', 'min:0'],
            'unit_name' => ['required', 'string', 'max:40'],
            'purchase_unit_name' => ['nullable', 'string', 'max:40'],
            'units_per_purchase' => ['required', 'numeric', 'gt:0'],
            'has_variants' => ['sometimes', 'boolean'],
            'track_inventory' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'batch_number' => ['nullable', 'string', 'max:255'],
            'expiry_date' => ['nullable', 'date'],
            'image' => ['nullable', 'image', 'max:5120'],
        ]);
        if (! in_array('specialty_expiry', StoreSetting::query()->first()?->enabled_modules ?? [], true)) {
            unset($validated['batch_number'], $validated['expiry_date']);
        }

        if ($request->hasFile('image')) {
            $validated['image_path'] = $media->store($request->file('image'), 'products', $product?->image_path);
        }

        $validated['has_variants'] = $request->boolean('has_variants');
        $validated['track_inventory'] = $request->boolean('track_inventory');
        $validated['is_active'] = $request->boolean('is_active');
        $startingStock = (float) ($validated['stock_qty'] ?? 0);
        unset($validated['stock_qty']);
        $store = $storeAccess->resolve($request->user(), $validated['store_uuid'] ?? null);
        unset($validated['store_uuid']);

        DB::transaction(function () use ($product, $validated, $startingStock, $request, $store, $inventory): void {
            if ($product) {
                $product->update($validated);

                return;
            }

            $product = Product::create([...$validated, 'stock_qty' => 0]);
            if ($startingStock > 0) {
                $storeStock = $inventory->change($product, $store, $startingStock);
                InventoryLog::create([
                    'store_id' => $store->id,
                    'product_id' => $product->id,
                    'user_id' => $request->user()->id,
                    'type' => 'adjustment',
                    'qty_change' => $startingStock,
                    'qty_after' => $storeStock,
                    'notes' => 'Initial stock entered when product was created.',
                ]);
            }
        });

        return back()->with('success', 'Product saved.');
    }

    public function deleteProduct(Product $product): RedirectResponse
    {
        $product->delete();

        return back()->with('success', 'Product archived.');
    }

    public function saveCategory(Request $request, ?Category $category = null): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'color' => ['sometimes', 'required', 'string', 'regex:/\A#[0-9A-Fa-f]{6}\z/'],
        ]);
        $validated['slug'] = Str::slug($validated['slug'] ?: $validated['name']);
        $validated['sort_order'] ??= 0;
        $validated['color'] ??= $category?->color ?? Category::DEFAULT_COLOR;
        $categoryQuery = Category::withTrashed()->where('slug', $validated['slug']);
        if ($category) {
            $categoryQuery->where('id', '!=', $category->id);
        }
        if ($categoryQuery->exists()) {
            throw ValidationException::withMessages(['slug' => ['This category slug is already in use.']]);
        }
        $validated['is_active'] = $request->boolean('is_active');
        $category ? $category->update($validated) : Category::create($validated);

        return back()->with('success', 'Category saved.');
    }

    public function deleteCategory(Category $category): RedirectResponse
    {
        $category->delete();

        return back()->with('success', 'Category archived.');
    }

    public function saveVariant(Request $request, ?ProductVariant $variant = null): RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:255'],
            'barcode' => ['nullable', 'string', 'max:255'],
            'cost_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $data['is_active'] = $request->boolean('is_active');
        $productIds = array_unique(array_filter([$variant?->product_id, (int) $data['product_id']]));
        $variant ? $variant->update($data) : ProductVariant::create($data);
        foreach ($productIds as $productId) {
            Product::whereKey($productId)->update([
                'has_variants' => ProductVariant::where('product_id', $productId)->exists(),
                'updated_at' => now(),
            ]);
        }

        return back()->with('success', 'Variant saved.');
    }

    public function deleteVariant(ProductVariant $variant): RedirectResponse
    {
        $productId = $variant->product_id;
        $variant->delete();
        Product::whereKey($productId)->update([
            'has_variants' => ProductVariant::where('product_id', $productId)->exists(),
            'updated_at' => now(),
        ]);

        return back()->with('success', 'Variant deleted.');
    }

    public function saveModifier(Request $request, ?Modifier $modifier = null): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'additional_price' => ['required', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'product_ids' => ['sometimes', 'array'],
            'product_ids.*' => ['integer', Rule::exists('products', 'id')->where('tenant_id', $request->user()->tenant_id)],
        ]);
        $productIds = $data['product_ids'] ?? [];
        unset($data['product_ids']);
        $data['is_active'] = $request->boolean('is_active');
        $modifier ??= new Modifier;
        $modifier->fill($data)->save();
        $affectedProductIds = array_unique([
            ...$modifier->products()->pluck('products.id')->all(),
            ...$productIds,
        ]);
        $modifier->products()->sync($productIds);
        if ($affectedProductIds) {
            Product::whereIn('id', $affectedProductIds)->update(['updated_at' => now()]);
        }

        return back()->with('success', 'Modifier saved.');
    }

    public function deleteModifier(Modifier $modifier): RedirectResponse
    {
        $productIds = $modifier->products()->pluck('products.id');
        $modifier->delete();
        Product::whereIn('id', $productIds)->update(['updated_at' => now()]);

        return back()->with('success', 'Modifier deleted.');
    }

    public function inventory(
        Request $request,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ): Response {
        $filters = $request->validate([
            'store_uuid' => ['nullable', 'uuid', Rule::exists('stores', 'store_uuid')->where('tenant_id', $request->user()->tenant_id)],
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'type' => ['nullable', 'in:stock_in,sale,void_return,void_restore,adjustment,spoilage'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $selectionPage = $this->storeSelectionPage($request, $storeAccess, '/inventory', 'Select a store for inventory');
        if ($selectionPage !== null) {
            return $selectionPage;
        }
        $store = $storeAccess->resolve($request->user(), $filters['store_uuid'] ?? null);
        $query = InventoryLog::with(['product', 'user'])->latest();
        $query->where('store_id', $store->id);
        if (! empty($filters['product_id'])) {
            $query->where('product_id', $filters['product_id']);
        }
        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }

        $products = Product::orderBy('name')->get(['id', 'name', 'stock_qty', 'unit_name', 'purchase_unit_name', 'units_per_purchase']);
        $products->each(fn (Product $product) => $product->setAttribute(
            'stock_qty',
            $inventory->stockFor($store, (int) $product->id),
        ));

        return Inertia::render('pos/Inventory', [
            'products' => $products,
            'selectedStoreUuid' => $store->store_uuid,
            'logs' => $query->paginate(30)->withQueryString(),
            'filters' => $filters,
            'enabledModules' => StoreSetting::query()->first()?->enabled_modules ?? [],
        ]);
    }

    public function stockIn(
        Request $request,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ): RedirectResponse {
        $data = $request->validate([
            'store_uuid' => ['nullable', 'uuid', Rule::exists('stores', 'store_uuid')->where('tenant_id', $request->user()->tenant_id)],
            'product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'purchase_unit' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'batch_number' => ['nullable', 'string', 'max:255'],
            'expiry_date' => ['nullable', 'date'],
        ]);
        if (! in_array('specialty_expiry', StoreSetting::query()->first()?->enabled_modules ?? [], true)) {
            unset($data['batch_number'], $data['expiry_date']);
        }
        $store = $storeAccess->resolve($request->user(), $data['store_uuid'] ?? null);

        DB::transaction(function () use ($data, $request, $store, $inventory): void {
            $product = Product::lockForUpdate()->findOrFail($data['product_id']);
            $quantity = (float) $data['quantity'];
            if ($request->boolean('purchase_unit') && $product->purchase_unit_name) {
                $quantity *= (float) $product->units_per_purchase;
            }
            $storeStock = $inventory->change($product, $store, $quantity);
            $product->refresh();
            InventoryLog::create([
                'store_id' => $store->id,
                'product_id' => $product->id,
                'user_id' => $request->user()->id,
                'type' => 'stock_in',
                'qty_change' => $quantity,
                'qty_after' => $storeStock,
                'notes' => $data['notes'] ?? null,
                'batch_number' => $data['batch_number'] ?? null,
                'expiry_date' => $data['expiry_date'] ?? null,
            ]);
        });

        return back()->with('success', 'Stock received.');
    }

    public function stockAdjust(
        Request $request,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ): RedirectResponse {
        $data = $request->validate([
            'store_uuid' => ['nullable', 'uuid', Rule::exists('stores', 'store_uuid')->where('tenant_id', $request->user()->tenant_id)],
            'product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'type' => ['required', 'in:adjustment,spoilage'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'direction' => ['required_if:type,adjustment', 'nullable', 'in:in,out'],
            'notes' => ['required', 'string', 'max:1000'],
        ]);
        $store = $storeAccess->resolve($request->user(), $data['store_uuid'] ?? null);

        DB::transaction(function () use ($data, $request, $store, $inventory): void {
            $product = Product::lockForUpdate()->findOrFail($data['product_id']);
            $change = $data['type'] === 'spoilage' || ($data['direction'] ?? 'out') === 'out'
                ? -(float) $data['quantity']
                : (float) $data['quantity'];
            if ($inventory->stockFor($store, (int) $product->id) + $change < 0) {
                throw ValidationException::withMessages(['quantity' => ['The movement cannot reduce stock below zero.']]);
            }
            $storeStock = $inventory->change($product, $store, $change);
            $product->refresh();
            InventoryLog::create([
                'store_id' => $store->id,
                'product_id' => $product->id,
                'user_id' => $request->user()->id,
                'type' => $data['type'],
                'qty_change' => $change,
                'qty_after' => $storeStock,
                'notes' => $data['notes'],
            ]);
        });

        return back()->with('success', 'Inventory updated.');
    }

    public function shifts(
        Request $request,
        EntitlementService $entitlements,
        StoreAccessService $storeAccess,
    ): Response {
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        $filters = $request->validate([
            'store_uuid' => ['nullable', 'uuid', Rule::exists('stores', 'store_uuid')->where('tenant_id', $request->user()->tenant_id)],
        ]);
        $selectionPage = $this->storeSelectionPage($request, $storeAccess, '/shifts', 'Select a store for shifts');
        if ($selectionPage !== null) {
            return $selectionPage;
        }
        $store = $storeAccess->resolve($request->user(), $filters['store_uuid'] ?? null);
        $shifts = Shift::with('cashier')
            ->when($request->user()->role === 'tenant_user', fn ($query) => $query->where('cashier_id', $request->user()->id))
            ->where('store_id', $store->id)
            ->latest('opened_at')
            ->paginate(30);
        $reportsLevel = $entitlements->planFor($tenant)->reports_level;
        if ($reportsLevel !== 'full') {
            $shifts->getCollection()->each(fn (Shift $shift) => $shift->makeHidden(['short_over']));
        }

        return Inertia::render('pos/Shifts', [
            'shifts' => $shifts,
            'reportsLevel' => $reportsLevel,
            'selectedStoreUuid' => $store->store_uuid,
        ]);
    }

    public function closeShift(
        Request $request,
        Shift $shift,
        PosPinService $pins,
        StoreAccessService $storeAccess,
    ): RedirectResponse {
        abort_unless($request->user()->role === 'tenant_admin'
            || ($storeAccess->storesFor($request->user())->whereKey($shift->store_id)->exists()
                && ($request->user()->role === 'manager' || $shift->cashier_id === $request->user()->id)), 403);
        $data = $request->validate([
            'actual_cash' => ['required', 'numeric', 'min:0'],
            'pin' => ['required', 'digits_between:4,6'],
            'notes' => ['nullable', 'string'],
        ]);
        $validPin = $pins->matchingUsers($data['pin'])->contains(
            fn (User $user): bool => $user->id === $shift->cashier_id || $user->role === 'tenant_admin',
        );
        if (! $validPin) {
            throw ValidationException::withMessages(['pin' => ['Use the cashier PIN or a workspace admin PIN to end this shift.']]);
        }
        abort_if($shift->status === 'closed', 422, 'Shift is already closed.');
        $expected = (float) $shift->opening_cash + (float) $shift->total_cash_sales + (float) $shift->total_cash_in - (float) $shift->total_cash_out;
        $shift->update([
            'closed_at' => now(),
            'actual_cash' => $data['actual_cash'],
            'expected_cash' => $expected,
            'short_over' => (float) $data['actual_cash'] - $expected,
            'status' => 'closed',
            'notes' => $data['notes'] ?? $shift->notes,
        ]);

        return back()->with('success', 'Shift closed.');
    }

    public function sales(Request $request, StoreAccessService $storeAccess): Response
    {
        $filters = $request->validate([
            'store_uuid' => ['nullable', 'uuid', Rule::exists('stores', 'store_uuid')->where('tenant_id', $request->user()->tenant_id)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'status' => ['nullable', 'in:completed,voided'],
        ]);
        $selectionPage = $this->storeSelectionPage($request, $storeAccess, '/sales', 'Select a store for sales');
        if ($selectionPage !== null) {
            return $selectionPage;
        }
        $store = $storeAccess->resolve($request->user(), $filters['store_uuid'] ?? null);
        $query = Sale::with(['cashier', 'items.assignedStaff', 'payments', 'voidedBy', 'customer', 'loyaltyTransactions'])
            ->when($request->user()->role === 'tenant_user', fn ($query) => $query->where('cashier_id', $request->user()->id))
            ->where('store_id', $store->id)
            ->latest('sold_at');
        if (! empty($filters['from'])) {
            $query->whereDate('sold_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('sold_at', '<=', $filters['to']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $plan = app(EntitlementService::class)->planFor(Tenant::query()->findOrFail($request->user()->tenant_id));
        $enabledModules = StoreSetting::query()->first()?->enabled_modules ?? [];
        $staffBreakdown = collect();
        if ($request->user()->role === 'tenant_admin' && in_array('service', $enabledModules, true)) {
            $staffBreakdown = DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->join('users', 'users.id', '=', 'sale_items.assigned_staff_id')
                ->where('sales.tenant_id', $request->user()->tenant_id)
                ->where('sales.store_id', $store->id)
                ->where('sales.status', 'completed')
                ->when(! empty($filters['from']), fn ($query) => $query->whereDate('sales.sold_at', '>=', $filters['from']))
                ->when(! empty($filters['to']), fn ($query) => $query->whereDate('sales.sold_at', '<=', $filters['to']))
                ->selectRaw('users.id as staff_id, users.name, SUM(sale_items.quantity) as jobs, SUM(sale_items.line_total) as sales_total, SUM(sale_items.commission_amount) as commission_total')
                ->groupBy('users.id', 'users.name')
                ->orderByDesc('sales_total')
                ->get();
        }

        $sales = $query->paginate(30)->withQueryString();
        $loyaltyProgram = LoyaltyProgram::query()->first();
        $sales->getCollection()->each(function (Sale $sale) use ($loyaltyProgram): void {
            if (! $sale->customer) {
                return;
            }

            $sale->setAttribute('receipt_loyalty', [
                'customer' => ['name' => $sale->customer->name],
                'program_type' => $sale->loyalty_program_type ?? 'stamps',
                'stamps_balance' => $sale->loyalty_balance_after ?? $sale->customer->stamps_balance,
                'stamps_earned' => $sale->loyalty_stamps_earned
                    ?? (int) $sale->loyaltyTransactions->where('type', 'earn')->sum('stamps_delta'),
                'stamps_redeemed' => $sale->loyalty_stamps_redeemed
                    ?? abs((int) $sale->loyaltyTransactions->where('type', 'redeem')->sum('stamps_delta')),
                'stamps_required' => $sale->loyalty_stamps_required ?? $loyaltyProgram?->stamps_required,
                'points_balance' => $sale->loyalty_points_balance_after ?? $sale->customer->points_balance,
                'points_earned' => $sale->loyalty_points_earned
                    ?? (int) $sale->loyaltyTransactions->where('type', 'earn')->sum('points_delta'),
                'points_redeemed' => $sale->loyalty_points_redeemed
                    ?? abs((int) $sale->loyaltyTransactions->where('type', 'redeem')->sum('points_delta')),
            ]);
            $sale->unsetRelation('customer');
            $sale->unsetRelation('loyaltyTransactions');
        });
        $reportsLevel = $plan->reports_level;
        if ($reportsLevel !== 'full') {
            $sales->getCollection()->each(function (Sale $sale): void {
                $sale->makeHidden(['total_cost']);
                $sale->items->each(fn ($item) => $item->makeHidden(['unit_cost']));
            });
        }
        if ($request->user()->role === 'tenant_user') {
            $sales->getCollection()->each(
                fn (Sale $sale) => $sale->items->each(fn ($item) => $item->makeHidden(['commission_amount'])),
            );
        }

        return Inertia::render('pos/Sales', [
            'sales' => $sales,
            'filters' => $filters,
            'reportsLevel' => $reportsLevel,
            'enabledModules' => $enabledModules,
            'staffBreakdown' => $staffBreakdown,
            'canViewStaffCommission' => $request->user()->role === 'tenant_admin',
            'receiptSettings' => StoreSetting::query()->first([
                'store_name', 'store_address', 'contact_number', 'store_mode', 'receipt_header_note',
                'receipt_address', 'receipt_contact', 'receipt_tin', 'receipt_footer_note', 'receipt_footer',
                'receipt_paper_width',
            ]),
            'selectedStoreUuid' => $store->store_uuid,
        ]);
    }

    public function logReceiptReprint(Request $request, Sale $sale, TenantAuditLogger $audit): RedirectResponse
    {
        abort_unless(
            $request->user()->role === 'tenant_admin'
                || ($request->user()->stores()->whereKey($sale->store_id)->exists()
                    && ($request->user()->role !== 'tenant_user' || $sale->cashier_id === $request->user()->id)),
            404,
        );

        $audit->record(
            'sales.receipt_reprinted',
            (int) $request->user()->tenant_id,
            (int) $request->user()->id,
            ['sale_uuid' => $sale->uuid, 'daily_order_no' => $sale->daily_order_no],
            $request,
        );

        return back();
    }

    public function updateServiceStatus(Request $request, SaleItem $saleItem): RedirectResponse
    {
        abort_unless(in_array('service', StoreSetting::query()->first()?->enabled_modules ?? [], true), 403);
        abort_unless(
            $request->user()->role === 'tenant_admin'
                || ($request->user()->stores()->whereKey($saleItem->sale?->store_id)->exists()
                    && $saleItem->assigned_staff_id === $request->user()->id),
            403,
        );
        $data = $request->validate(['service_status' => ['required', 'in:pending,ready,claimed']]);
        $saleItem->update($data);

        return back()->with('success', 'Job status updated.');
    }

    public function voidSale(Request $request, Sale $sale, SaleVoidingService $voider): RedirectResponse
    {
        $data = $request->validate([
            'manager_pin' => ['required', 'digits_between:4,6'],
            'void_reason' => ['required', 'string', 'max:1000'],
            'inventory_restored' => ['sometimes', 'boolean'],
        ]);
        $voider->void(
            $sale,
            $data['manager_pin'],
            $data['void_reason'],
            $request->user(),
            $request->boolean('inventory_restored', true),
        );

        return back()->with('success', 'Sale voided.');
    }

    public function voidTerminalSale(
        Request $request,
        string $saleUuid,
        SaleVoidingService $voider,
    ): JsonResponse {
        $data = $request->validate([
            'manager_pin' => ['required', 'digits_between:4,6'],
            'void_reason' => ['required', 'string', 'max:1000'],
            'inventory_restored' => ['sometimes', 'boolean'],
        ]);
        $sale = Sale::query()->where('uuid', $saleUuid)->firstOrFail();
        $voider->void(
            $sale,
            $data['manager_pin'],
            $data['void_reason'],
            $request->user(),
            $request->boolean('inventory_restored', true),
        );

        $sale->refresh()->load(['voidedBy', 'shift']);

        return response()->json([
            'message' => 'Sale voided.',
            'sale' => [
                'uuid' => $sale->uuid,
                'status' => $sale->status,
                'voided_at' => $sale->voided_at?->toIso8601String(),
                'void_reason' => $sale->void_reason,
                'inventory_restored' => $sale->inventory_restored,
                'voided_by_user' => $sale->voidedBy?->only(['id', 'name']),
            ],
            'shift' => $sale->shift?->only([
                'uuid', 'status', 'opening_cash', 'total_cash_sales', 'total_ewallet_sales',
                'total_cash_in', 'total_cash_out', 'expected_cash', 'actual_cash',
            ]),
        ]);
    }

    public function settings(EntitlementService $entitlements): Response
    {
        $this->authorizeSettings();
        $tenant = Tenant::query()->findOrFail(request()->user()->tenant_id);

        return Inertia::render('pos/Settings', [
            'settings' => StoreSetting::first(),
            'presets' => StoreArchetypes::presets(),
            'moduleOptions' => StoreArchetypes::moduleOptions(),
            'availableModules' => $entitlements->availableModules($tenant),
            'canManageBusinessSettings' => request()->user()->role === 'tenant_admin',
        ]);
    }

    public function updateSettings(
        Request $request,
        TenantMediaService $media,
        EntitlementService $entitlements,
        PosPinService $pins,
    ): RedirectResponse {
        $this->authorizeSettings();
        if ($request->user()->role === 'manager') {
            $data = $request->validate([
                'allow_negative_stock' => ['required', 'boolean'],
                'require_pin_for_line_void' => ['required', 'boolean'],
            ]);
            $settings = StoreSetting::query()->firstOrCreate([], [
                'store_name' => 'My Store',
                'store_mode' => 'retail',
                'payment_config' => ['cash' => ['enabled' => true]],
            ]);
            $settings->update($data);

            return back()->with('success', 'POS controls saved.');
        }

        $settings = StoreSetting::firstOrCreate([], [
            'store_name' => 'My Store',
            'store_mode' => 'retail',
            'payment_config' => ['cash' => ['enabled' => true]],
        ]);
        $data = $request->validate([
            'store_name' => ['required', 'string', 'max:255'],
            'store_address' => ['nullable', 'string', 'max:1000'],
            'contact_number' => ['nullable', 'string', 'max:50'],
            'store_mode' => ['required', Rule::in(array_keys(StoreArchetypes::presets()))],
            'enabled_modules' => ['sometimes', 'array'],
            'enabled_modules.*' => ['string', Rule::in(array_keys(StoreArchetypes::moduleOptions()))],
            'receipt_footer' => ['nullable', 'string', 'max:1000'],
            'receipt_header_note' => ['nullable', 'string', 'max:1000'],
            'receipt_address' => ['nullable', 'string', 'max:1000'],
            'receipt_contact' => ['nullable', 'string', 'max:50'],
            'receipt_tin' => ['nullable', 'string', 'max:50'],
            'receipt_footer_note' => ['nullable', 'string', 'max:500'],
            'receipt_paper_width' => ['required', Rule::in(['58mm', '80mm'])],
            'manager_pin' => ['nullable', 'digits_between:4,6'],
            'allow_negative_stock' => ['sometimes', 'boolean'],
            'require_pin_for_line_void' => ['sometimes', 'boolean'],
            'vat_registered' => ['sometimes', 'boolean'],
            'vat_rate' => ['sometimes', 'numeric', 'gt:0', 'max:100'],
            'payment_config' => ['nullable', 'array'],
            'payment_config.cash.enabled' => ['sometimes', 'boolean'],
            'payment_config.gcash.enabled' => ['sometimes', 'boolean'],
            'payment_config.maya.enabled' => ['sometimes', 'boolean'],
            'payment_config.bank_transfer.enabled' => ['sometimes', 'boolean'],
            'gcash_qr' => ['nullable', 'image', 'max:5120'],
            'maya_qr' => ['nullable', 'image', 'max:5120'],
            'bank_transfer_qr' => ['nullable', 'image', 'max:5120'],
        ]);
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        $enabledModules = array_values(array_unique($data['enabled_modules'] ?? StoreArchetypes::modulesForPreset($data['store_mode'])));
        if (! in_array($data['store_mode'], $enabledModules, true)) {
            $enabledModules[] = $data['store_mode'];
        }
        $entitlements->assertModulesAvailable($tenant, $enabledModules);

        $paymentConfig = $settings->payment_config ?? [];
        foreach (['cash', 'gcash', 'maya', 'bank_transfer'] as $method) {
            $paymentConfig[$method] = ['enabled' => $request->boolean("payment_config.{$method}.enabled")];
        }
        foreach (['gcash', 'maya', 'bank_transfer'] as $method) {
            $field = "{$method}_qr";
            if ($request->hasFile($field)) {
                $paymentConfig["{$method}_qr_path"] = $media->store(
                    $request->file($field),
                    'payment-qr',
                    $paymentConfig["{$method}_qr_path"] ?? null,
                );
            }
        }

        $settings->fill([
            'store_name' => $data['store_name'],
            'store_address' => $data['store_address'] ?? null,
            'contact_number' => $data['contact_number'] ?? null,
            'store_mode' => $data['store_mode'],
            'enabled_modules' => $enabledModules,
            'receipt_footer' => $data['receipt_footer'] ?? '',
            'receipt_header_note' => $data['receipt_header_note'] ?? null,
            'receipt_address' => $data['receipt_address'] ?? null,
            'receipt_contact' => $data['receipt_contact'] ?? null,
            'receipt_tin' => $data['receipt_tin'] ?? null,
            'receipt_footer_note' => $data['receipt_footer_note'] ?? 'Thank you for supporting local!',
            'receipt_paper_width' => $data['receipt_paper_width'],
            'payment_config' => $paymentConfig,
            'allow_negative_stock' => array_key_exists('allow_negative_stock', $data)
                ? $request->boolean('allow_negative_stock')
                : $settings->allow_negative_stock,
            'require_pin_for_line_void' => array_key_exists('require_pin_for_line_void', $data)
                ? $request->boolean('require_pin_for_line_void')
                : $settings->require_pin_for_line_void,
            'vat_registered' => array_key_exists('vat_registered', $data)
                ? $request->boolean('vat_registered')
                : $settings->vat_registered,
            'vat_rate' => $data['vat_rate'] ?? $settings->vat_rate,
        ])->save();
        $tenant->update(['store_mode' => $data['store_mode']]);
        if (! empty($data['manager_pin'])) {
            $request->user()->update(['pin_hash' => Hash::make($data['manager_pin'])]);
            $pins->setPin($request->user(), $data['manager_pin']);
        }

        return back()->with('success', 'Store settings saved.');
    }

    public function users(Request $request, StoreAccessService $storeAccess): Response
    {
        $this->authorizeManagement();

        return Inertia::render('pos/Users', [
            'users' => User::with('stores:id,name,store_uuid')
                ->orderBy('name')
                ->get([
                    'id', 'name', 'email', 'role', 'is_active', 'commission_rate', 'created_at',
                    'pin_hash', 'pos_pin_hash',
                ])
                ->map(fn (User $user): array => [
                    ...$user->only(['id', 'name', 'email', 'role', 'is_active', 'commission_rate', 'created_at']),
                    'has_pin' => $user->pin_hash !== null,
                    'has_pos_pin' => $user->pos_pin_hash !== null,
                    'store_uuids' => $user->stores->pluck('store_uuid')->values(),
                    'store_names' => $user->stores->pluck('name')->values(),
                ]),
            'stores' => $storeAccess->storesFor($request->user())
                ->orderBy('name')
                ->get(['id', 'store_uuid', 'name']),
            'enabledModules' => StoreSetting::query()->first()?->enabled_modules ?? [],
        ]);
    }

    public function saveUser(
        Request $request,
        PosPinService $posPins,
        ?string $user = null,
    ): RedirectResponse {
        $this->authorizeManagement();
        $managedUser = $user === null ? null : User::query()->findOrFail((int) $user);
        $isRegularStaff = $request->input('role') === 'tenant_user';
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.$managedUser?->id],
            'role' => ['required', 'in:tenant_admin,manager,tenant_user'],
            'password' => [$managedUser ? 'nullable' : 'required', 'string', 'min:8'],
            'pin' => [
                Rule::excludeIf($isRegularStaff),
                'nullable',
                'digits_between:4,6',
            ],
            'pos_pin' => ['nullable', 'digits_between:4,6'],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'clear_pin' => [
                Rule::excludeIf($isRegularStaff),
                'sometimes',
                'boolean',
            ],
            'clear_pos_pin' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'store_uuids' => [
                ...($request->input('role') === 'tenant_admin'
                    ? ['nullable', 'array']
                    : [
                        Rule::requiredIf(
                            $managedUser === null || $managedUser->role !== $request->input('role'),
                        ),
                        'sometimes',
                        'array',
                        'min:1',
                    ]),
            ],
            'store_uuids.*' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('stores', 'store_uuid')->where('tenant_id', $request->user()->tenant_id),
            ],
        ]);
        $pinErrors = [];
        $tenantId = (int) $request->user()->tenant_id;

        if ($data['role'] !== 'tenant_user' && ! empty($data['pin'])
            && $posPins->isManagerPinAssignedToAnotherActiveUser($data['pin'], $tenantId, $managedUser?->id)) {
            $pinErrors['pin'] = ['This Manager PIN is already assigned to another active user.'];
        }

        if (! empty($data['pos_pin'])
            && $posPins->isPosPinAssignedToAnotherActiveUser($data['pos_pin'], $tenantId, $managedUser?->id)) {
            $pinErrors['pos_pin'] = ['This POS PIN is already assigned to another active user.'];
        }

        if ($pinErrors !== []) {
            throw ValidationException::withMessages($pinErrors);
        }

        $attributes = [
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'],
            'is_active' => $request->boolean('is_active'),
            'commission_rate' => $data['commission_rate'] ?? $managedUser?->commission_rate ?? 0,
        ];
        if (! empty($data['password'])) {
            $attributes['password'] = Hash::make($data['password']);
        }
        if ($data['role'] === 'tenant_user') {
            $attributes['pin_hash'] = null;
        } elseif (! empty($data['pin'])) {
            $attributes['pin_hash'] = Hash::make($data['pin']);
        } elseif ($request->boolean('clear_pin')) {
            $attributes['pin_hash'] = null;
        }
        $emailNeedsVerification = $managedUser === null || $managedUser->email !== $data['email'];
        if ($managedUser && $emailNeedsVerification) {
            $attributes['email_verified_at'] = null;
        }

        if ($managedUser) {
            $managedUser->update($attributes);
            $savedUser = $managedUser;
        } else {
            $savedUser = User::create($attributes);
        }

        $storeIds = $data['role'] === 'tenant_admin'
            ? []
            : (array_key_exists('store_uuids', $data)
                ? Store::query()
                    ->where('tenant_id', $request->user()->tenant_id)
                    ->whereIn('store_uuid', $data['store_uuids'])
                    ->pluck('id')
                    ->mapWithKeys(fn (int $storeId): array => [
                        $storeId => ['tenant_id' => $request->user()->tenant_id],
                    ])
                    ->all()
                : $savedUser->stores()
                    ->get()
                    ->mapWithKeys(fn (Store $store): array => [
                        $store->id => ['tenant_id' => $request->user()->tenant_id],
                    ])
                    ->all());
        $savedUser->stores()->sync($storeIds);

        if (! empty($data['pos_pin'])) {
            $posPins->setPin($savedUser, $data['pos_pin']);
        } elseif ($request->boolean('clear_pos_pin')) {
            $posPins->setPin($savedUser, null);
        }

        if ($emailNeedsVerification) {
            event(new Registered($savedUser));
        }

        return back()->with('success', 'User saved.');
    }

    private function storeSelectionPage(
        Request $request,
        StoreAccessService $storeAccess,
        string $destination,
        string $title,
    ): ?Response {
        $stores = $storeAccess->storesFor($request->user())->orderBy('name')->get(['store_uuid', 'name']);
        if (
            $request->query('store_uuid') !== null
            || $storeAccess->selectedStoreUuid($request->user()) !== null
            || $stores->count() <= 1
        ) {
            return null;
        }

        return Inertia::render('pos/StoreSelection', [
            'destination' => $destination,
            'title' => $title,
        ]);
    }

    private function authorizeManagement(): void
    {
        abort_unless(request()->user()->role === 'tenant_admin', 403);
    }

    private function authorizeSettings(): void
    {
        abort_unless(in_array(request()->user()->role, ['tenant_admin', 'manager'], true), 403);
    }
}
