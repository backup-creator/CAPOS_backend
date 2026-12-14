<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\LoyaltyService;
use App\Services\StoreAccessService;
use App\Services\StoreInventoryService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PosTerminalController extends Controller
{
    public function index(
        Request $request,
        EntitlementService $entitlements,
        LoyaltyService $loyalty,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ): Response {
        abort_unless(in_array($request->user()->role, ['tenant_admin', 'manager', 'tenant_user'], true), 403);
        $settings = StoreSetting::query()->first();
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        $stores = $storeAccess->storesFor($request->user())->orderBy('name')->get(['store_uuid', 'name']);
        $storeUuid = $request->query('store_uuid') ?? $storeAccess->selectedStoreUuid($request->user());
        if ($storeUuid === null && $stores->count() > 1) {
            return Inertia::render('pos/StoreSelection', [
                'destination' => '/pos/terminal',
                'title' => 'Select a store for the POS terminal',
            ]);
        }
        $store = $storeAccess->resolve($request->user(), $storeUuid);
        $products = Product::query()
            ->where('is_active', true)
            ->with([
                'variants' => fn ($query) => $query->where('is_active', true)->orderBy('name'),
                'modifiers' => fn ($query) => $query->where('is_active', true)->orderBy('name'),
            ])
            ->orderBy('name')
            ->get();
        $products->each(fn (Product $product) => $product->setAttribute(
            'stock_qty',
            $inventory->stockFor($store, (int) $product->id),
        ));
        $loyaltyProgram = $loyalty->enabledProgramFor($tenant, $entitlements);

        return Inertia::render('pos/Terminal', [
            'userId' => $request->user()->id,
            'userRole' => $request->user()->role,
            'products' => $products,
            'categories' => Category::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(),
            'stores' => $stores,
            'selectedStoreUuid' => $store->store_uuid,
            'defaultStoreUuid' => Store::query()
                ->where('tenant_id', $request->user()->tenant_id)
                ->orderBy('id')
                ->value('store_uuid'),
            'settings' => $settings,
            'loyaltyProgram' => $loyaltyProgram,
            'customers' => $loyaltyProgram
                ? Customer::query()->orderBy('name')->limit(1000)->get([
                    'id', 'name', 'phone', 'stamps_balance', 'lifetime_stamps', 'points_balance',
                    'lifetime_points', 'total_visits', 'privacy_consent_at',
                ])
                : [],
            'staff' => User::query()
                ->where('is_active', true)
                ->where(fn ($query) => $query
                    ->where('role', 'tenant_admin')
                    ->orWhereHas('stores', fn ($storesQuery) => $storesQuery->whereKey($store->id)))
                ->orderBy('name')
                ->get(['id', 'name']),
            'activeShift' => Shift::query()
                ->when($request->user()->role === 'tenant_user', fn ($query) => $query->where('cashier_id', $request->user()->id))
                ->where('store_id', $store->id)
                ->where('status', 'open')
                ->latest('opened_at')
                ->first(),
        ]);
    }
}
