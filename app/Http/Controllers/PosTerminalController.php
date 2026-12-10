<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Shift;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\LoyaltyService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PosTerminalController extends Controller
{
    public function index(Request $request, EntitlementService $entitlements, LoyaltyService $loyalty): Response
    {
        abort_unless(in_array($request->user()->role, ['tenant_admin', 'manager', 'tenant_user'], true), 403);
        $settings = StoreSetting::query()->first();
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        $loyaltyProgram = $loyalty->enabledProgramFor($tenant, $entitlements);

        return Inertia::render('pos/Terminal', [
            'userId' => $request->user()->id,
            'userRole' => $request->user()->role,
            'products' => Product::query()
                ->where('is_active', true)
                ->with([
                    'variants' => fn ($query) => $query->where('is_active', true)->orderBy('name'),
                    'modifiers' => fn ($query) => $query->where('is_active', true)->orderBy('name'),
                ])
                ->orderBy('name')
                ->get(),
            'categories' => Category::query()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(),
            'settings' => $settings,
            'loyaltyProgram' => $loyaltyProgram,
            'customers' => $loyaltyProgram
                ? Customer::query()->orderBy('name')->limit(1000)->get([
                    'id', 'name', 'phone', 'stamps_balance', 'lifetime_stamps', 'total_visits', 'privacy_consent_at',
                ])
                : [],
            'staff' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'activeShift' => Shift::query()
                ->when($request->user()->role === 'tenant_user', fn ($query) => $query->where('cashier_id', $request->user()->id))
                ->where('status', 'open')
                ->latest('opened_at')
                ->first(),
        ]);
    }
}
