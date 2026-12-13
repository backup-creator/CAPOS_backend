<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\PosBusinessDayController;
use App\Http\Controllers\Api\PosPinController;
use App\Http\Controllers\Api\PosShiftController;
use App\Http\Controllers\Api\SyncController;
use App\Services\Accounting\Money;
use App\Services\Accounting\ZSnapshotBuilder;
use App\Services\BusinessDayReadingService;
use App\Services\EntitlementService;
use App\Services\LoyaltyService;
use App\Services\PosPinService;
use App\Services\SaleTaxService;
use App\Services\SaleVoidingService;
use App\Services\StoreAccessService;
use App\Services\StoreInventoryService;
use App\Services\TenantAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LegacyPosDecommissionController extends Controller
{
    public function gone(Request $request): mixed
    {
        if (config('capos.legacy_pos_compatibility', false)) {
            return $this->legacyWebAction($request);
        }

        return $this->legacyGone($request);
    }

    public function legacySyncPush(
        Request $request,
        SyncController $sync,
        SaleTaxService $taxes,
        StoreInventoryService $inventory,
        StoreAccessService $storeAccess,
    ): JsonResponse {
        if (! config('capos.legacy_pos_compatibility', false)) {
            return $this->legacyGone($request);
        }

        return $sync->push($request, $taxes, $inventory, $storeAccess);
    }

    public function legacyApiPos(Request $request): mixed
    {
        if (! config('capos.legacy_pos_compatibility', false)) {
            return $this->legacyGone($request);
        }

        $path = $request->path();
        if (str_contains($path, 'pin/verify')) {
            return app(PosPinController::class)->verify($request, app(PosPinService::class));
        }
        if (str_ends_with($path, '/shifts/start')) {
            return app(PosShiftController::class)->start(
                $request,
                app(PosPinService::class),
                app(Money::class),
                app(StoreAccessService::class),
            );
        }
        if (preg_match('#/shifts/[^/]+/end$#', $path)) {
            return app(PosShiftController::class)->end(
                $request,
                (string) $request->route('uuid'),
                app(PosPinService::class),
                app(ZSnapshotBuilder::class),
            );
        }
        if (str_contains($path, '/shifts/current/x-reading')) {
            return app(PosBusinessDayController::class)->xReading(
                $request,
                app(BusinessDayReadingService::class),
                app(StoreAccessService::class),
            );
        }
        if (str_ends_with($path, '/business-day/start')) {
            return app(PosBusinessDayController::class)->start(
                $request,
                app(PosPinService::class),
                app(StoreAccessService::class),
            );
        }
        if (str_ends_with($path, '/business-day/reopen')) {
            return app(PosBusinessDayController::class)->reopen(
                $request,
                app(PosPinService::class),
                app(BusinessDayReadingService::class),
                app(StoreAccessService::class),
                app(TenantAuditLogger::class),
            );
        }
        if (str_ends_with($path, '/business-day/z-reading-preview')) {
            return app(PosBusinessDayController::class)->zReadingPreview(
                $request,
                app(BusinessDayReadingService::class),
                app(StoreAccessService::class),
            );
        }
        if (str_ends_with($path, '/business-day/end')) {
            return app(PosBusinessDayController::class)->end(
                $request,
                app(PosPinService::class),
                app(BusinessDayReadingService::class),
                app(StoreAccessService::class),
            );
        }
        if (str_ends_with($path, '/business-day/current')) {
            return app(PosBusinessDayController::class)->current(
                $request,
                app(BusinessDayReadingService::class),
                app(StoreAccessService::class),
            );
        }

        return $this->legacyGone($request);
    }

    private function legacyWebAction(Request $request): mixed
    {
        $name = (string) optional($request->route())->getName();
        if (str_ends_with($name, '.sync.push')) {
            return app(SyncController::class)->push(
                $request,
                app(SaleTaxService::class),
                app(StoreInventoryService::class),
                app(StoreAccessService::class),
            );
        }
        if (str_ends_with($name, '.cart-void')) {
            return app(SyncController::class)->recordCartVoid(
                $request,
                app(PosPinService::class),
                app(StoreAccessService::class),
            );
        }
        if (str_ends_with($name, '.inventory.quick-stock-in')) {
            return app(SyncController::class)->quickStockIn(
                $request,
                app(PosPinService::class),
                app(StoreAccessService::class),
                app(StoreInventoryService::class),
            );
        }
        if (str_ends_with($name, '.customers.store')) {
            return app(LoyaltySettingsController::class)->storeCustomer(
                $request,
                app(EntitlementService::class),
                app(LoyaltyService::class),
            );
        }
        if (str_ends_with($name, '.pin.verify')) {
            return app(PosPinController::class)->verify($request, app(PosPinService::class));
        }
        if (str_ends_with($name, '.shifts.start')) {
            return app(PosShiftController::class)->start(
                $request,
                app(PosPinService::class),
                app(Money::class),
                app(StoreAccessService::class),
            );
        }
        if (str_contains($name, '.shifts.') && str_ends_with($name, '.end')) {
            return app(PosShiftController::class)->end(
                $request,
                (string) $request->route('uuid'),
                app(PosPinService::class),
                app(ZSnapshotBuilder::class),
            );
        }
        if (str_ends_with($name, '.business-day.start')) {
            return app(PosBusinessDayController::class)->start(
                $request,
                app(PosPinService::class),
                app(StoreAccessService::class),
            );
        }
        if (str_ends_with($name, '.business-day.reopen')) {
            return app(PosBusinessDayController::class)->reopen(
                $request,
                app(PosPinService::class),
                app(BusinessDayReadingService::class),
                app(StoreAccessService::class),
                app(TenantAuditLogger::class),
            );
        }
        if (str_ends_with($name, '.business-day.end')) {
            return app(PosBusinessDayController::class)->end(
                $request,
                app(PosPinService::class),
                app(BusinessDayReadingService::class),
                app(StoreAccessService::class),
            );
        }
        if (str_ends_with($name, '.shifts.close')) {
            return app(PosAdminController::class)->closeShift(
                $request,
                $request->route('shift'),
                app(PosPinService::class),
            );
        }
        if (str_ends_with($name, '.terminal.sales.void')) {
            return app(PosAdminController::class)->voidTerminalSale(
                $request,
                (string) $request->route('saleUuid'),
                app(SaleVoidingService::class),
            );
        }
        if (str_ends_with($name, '.sales.void')) {
            return app(PosAdminController::class)->voidSale(
                $request,
                $request->route('sale'),
                app(SaleVoidingService::class),
            );
        }

        return $this->legacyGone($request);
    }

    private function legacyGone(Request $request): JsonResponse
    {
        return response()->json([
            'code' => 'LEGACY_WEB_POS_DECOMMISSIONED',
            'message' => 'Legacy live-register operations are retired. Use the CA-POS Flutter terminal.',
            'details' => [],
            'request_id' => $request->header('X-Request-ID'),
        ], 410);
    }
}
