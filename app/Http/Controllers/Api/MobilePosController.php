<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Tenant;
use App\Services\Accounting\ZSnapshotBuilder;
use App\Services\EntitlementService;
use App\Services\LoyaltyService;
use App\Services\PosPinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MobilePosController extends Controller
{
    public function endShift(
        Request $request,
        PosShiftController $shifts,
        PosPinService $pins,
        ZSnapshotBuilder $snapshotBuilder,
    ): JsonResponse {
        $data = $request->validate(['shift_uuid' => ['required', 'string', 'max:255']]);

        return $shifts->end($request, $data['shift_uuid'], $pins, $snapshotBuilder);
    }

    public function loyaltyCustomers(
        Request $request,
        EntitlementService $entitlements,
        LoyaltyService $loyalty,
    ): JsonResponse {
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        abort_unless(in_array('loyalty', $entitlements->availableModules($tenant), true), 403);
        abort_unless($loyalty->enabledProgramFor($tenant, $entitlements), 403, 'Loyalty is not enabled for this store.');

        $search = trim($request->string('search')->toString());
        $customers = Customer::query()
            ->when($search !== '', fn ($query) => $query->where(function ($query) use ($search): void {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            }))
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name', 'phone', 'stamps_balance', 'lifetime_stamps', 'points_balance', 'lifetime_points', 'total_visits']);

        return response()->json(['customers' => $customers]);
    }
}
