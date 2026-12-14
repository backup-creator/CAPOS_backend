<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CloudHqCsvController;
use App\Http\Controllers\Api\CloudHqReportingController;
use App\Http\Controllers\Api\MobileAuthController;
use App\Http\Controllers\Api\MobileBootstrapController;
use App\Http\Controllers\Api\MobileCategoryController;
use App\Http\Controllers\Api\MobileInventoryController;
use App\Http\Controllers\Api\MobilePettyCashController;
use App\Http\Controllers\Api\MobilePointsLoyaltyController;
use App\Http\Controllers\Api\MobilePosController;
use App\Http\Controllers\Api\MobileProductController;
use App\Http\Controllers\Api\MobileRefundController;
use App\Http\Controllers\Api\MobileSalesController;
use App\Http\Controllers\Api\MobileStaffController;
use App\Http\Controllers\Api\MobileStoreSettingsController;
use App\Http\Controllers\Api\PlatformSaasController;
use App\Http\Controllers\Api\PosBusinessDayController;
use App\Http\Controllers\Api\PosPinController;
use App\Http\Controllers\Api\PosShiftController;
use App\Http\Controllers\Api\SaasBillingController;
use App\Http\Controllers\Api\SaasTenantController;
use App\Http\Controllers\Api\ShiftSummaryController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\TenantPortabilityController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\LegacyPosDecommissionController;
use App\Http\Controllers\LoyaltySettingsController;
use App\Http\Controllers\MobileAdminBridgeController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('api.health');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth');
Route::get('/v1/plans', [SaasTenantController::class, 'plans'])->middleware('throttle:public-api');
Route::post('/v1/auth/register-tenant', [SaasTenantController::class, 'register'])->middleware('throttle:auth');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
});

Route::middleware(['auth:sanctum', 'tenant.suspended.guard', 'tenant.context'])->prefix('pos')->group(function () {
    Route::post('/pin/verify', [LegacyPosDecommissionController::class, 'legacyApiPos'])->middleware('throttle:10,1');
    Route::post('/shifts/start', [LegacyPosDecommissionController::class, 'legacyApiPos'])->middleware('throttle:10,1');
    Route::post('/shifts/{uuid}/end', [LegacyPosDecommissionController::class, 'legacyApiPos'])
        ->whereUuid('uuid')->middleware('throttle:10,1');
    Route::get('/shifts/current/x-reading', [LegacyPosDecommissionController::class, 'legacyApiPos'])->middleware('throttle:30,1');
    Route::get('/business-day/current', [LegacyPosDecommissionController::class, 'legacyApiPos'])->middleware('throttle:60,1');
    Route::post('/business-day/start', [LegacyPosDecommissionController::class, 'legacyApiPos'])->middleware('throttle:5,1');
    Route::post('/business-day/reopen', [LegacyPosDecommissionController::class, 'legacyApiPos'])->middleware('throttle:5,1');
    Route::get('/business-day/z-reading-preview', [LegacyPosDecommissionController::class, 'legacyApiPos'])->middleware('throttle:30,1');
    Route::post('/business-day/end', [LegacyPosDecommissionController::class, 'legacyApiPos'])->middleware('throttle:5,1');
});

Route::middleware(['auth:sanctum', 'tenant.suspended.guard', 'tenant.context'])
    ->post('/sync/push', [LegacyPosDecommissionController::class, 'legacySyncPush']);

Route::middleware(['auth:sanctum', 'tenant.suspended.guard', 'tenant.context', 'throttle:tenant-api'])->group(function () {
    Route::get('/v1/tenant/usage', [SaasTenantController::class, 'usage']);
    Route::get('/v1/tenant/export-data', [TenantPortabilityController::class, 'export']);
    Route::delete('/v1/tenant/account', [TenantPortabilityController::class, 'delete']);
});

Route::middleware(['auth:sanctum', 'tenant.suspended.guard', 'tenant.context', 'tenant.admin'])
    ->post('/v1/tenant/stores', [SaasTenantController::class, 'createStore'])
    ->middleware(['plan.entitlement:max_stores', 'throttle:tenant-api']);

Route::middleware(['auth:sanctum', 'tenant.admin', 'throttle:tenant-api'])->group(function () {
    Route::post('/v1/billing/checkout', [SaasBillingController::class, 'checkout']);
    Route::post('/v1/billing/store-addons/checkout', [SaasBillingController::class, 'checkoutStoreAddon']);
    Route::post('/v1/billing/checkout/simulate', [SaasBillingController::class, 'simulateCheckout']);
    Route::post('/v1/billing/downgrade', [SaasBillingController::class, 'downgrade']);
    Route::post('/v1/billing/cancel', [SaasBillingController::class, 'cancel']);
});
Route::middleware(['auth:sanctum', 'throttle:tenant-api'])->get('/v1/billing/invoices', [SaasBillingController::class, 'invoices']);

Route::post('/v1/billing/webhooks/simulated', [SaasBillingController::class, 'webhook'])
    ->middleware('throttle:public-api');

Route::middleware(['auth:sanctum', 'platform.admin'])->prefix('v1/platform')->group(function () {
    Route::get('/tenants', [PlatformSaasController::class, 'tenants']);
    Route::patch('/tenants/{tenant}/status', [PlatformSaasController::class, 'status']);
    Route::patch('/tenants/{tenant}/plan', [PlatformSaasController::class, 'plan']);
});

Route::middleware([
    'auth:sanctum',
    'tenant.suspended.guard',
    'tenant.context',
    'throttle:tenant-api',
    'api.usage',
])->group(function () {
    Route::get('/reports/cloud-hq', [CloudHqReportingController::class, 'summary'])
        ->middleware('plan.entitlement:cloud_hq_reports,api_calls_per_day');
    Route::get('/reports/cloud-hq/portfolio', [CloudHqReportingController::class, 'portfolio'])
        ->middleware('plan.entitlement:cloud_hq_reports,api_calls_per_day');
    Route::get('/csv/inventory/export', [CloudHqCsvController::class, 'inventoryExport'])
        ->middleware('plan.entitlement:csv_bulk_import,api_calls_per_day');
    Route::post('/csv/inventory/import/preview', [CloudHqCsvController::class, 'inventoryImportPreview'])
        ->middleware('plan.entitlement:csv_bulk_import,api_calls_per_day');
    Route::post('/csv/inventory/import/commit', [CloudHqCsvController::class, 'inventoryImportCommit'])
        ->middleware('plan.entitlement:csv_bulk_import,api_calls_per_day');
    Route::get('/csv/sales/export', [CloudHqCsvController::class, 'salesExport'])
        ->middleware('plan.entitlement:csv_bulk_import,api_calls_per_day');
    Route::get('/sync/pull', [SyncController::class, 'pull'])
        ->middleware('plan.entitlement:api_calls_per_day');
    Route::get('/shifts/{uuid}/summary', [ShiftSummaryController::class, 'show'])
        ->middleware('plan.entitlement:api_calls_per_day');
});

Route::prefix('v1/mobile')->group(function () {
    Route::post('/auth/login', [MobileAuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [MobileAuthController::class, 'logout'])->middleware('throttle:30,1');

        Route::middleware(['tenant.suspended.guard', 'tenant.context'])->group(function () {
            Route::get('/auth/me', [MobileAuthController::class, 'me'])->middleware('throttle:60,1');
            Route::get('/bootstrap', [MobileBootstrapController::class, 'show'])->middleware('throttle:30,1');
            Route::patch('/store-settings', [MobileStoreSettingsController::class, 'update'])
                ->middleware(['throttle:10,1', 'subscription.access']);
            Route::post('/categories', [MobileCategoryController::class, 'store'])
                ->middleware(['mobile.backoffice:catalog', 'throttle:10,1', 'subscription.access']);
            Route::patch('/categories/{category}', [MobileCategoryController::class, 'update'])
                ->middleware(['mobile.backoffice:catalog', 'throttle:10,1', 'subscription.access']);
            Route::delete('/categories/{category}', [MobileCategoryController::class, 'destroy'])
                ->middleware(['mobile.backoffice:catalog', 'throttle:10,1', 'subscription.access']);
            Route::post('/products', [MobileProductController::class, 'store'])
                ->middleware(['mobile.backoffice:catalog', 'throttle:10,1', 'subscription.access']);
            Route::patch('/products/{product}', [MobileProductController::class, 'update'])
                ->middleware(['mobile.backoffice:catalog', 'throttle:10,1', 'subscription.access']);
            Route::delete('/products/{product}', [MobileProductController::class, 'destroy'])
                ->middleware(['mobile.backoffice:catalog', 'throttle:10,1', 'subscription.access']);
            Route::post('/inventory/adjust', [MobileInventoryController::class, 'adjust'])
                ->middleware(['mobile.backoffice:stock', 'throttle:10,1', 'subscription.access']);
            Route::get('/staff', [MobileStaffController::class, 'index'])
                ->middleware(['mobile.backoffice:staff', 'throttle:30,1']);
            Route::post('/staff', [MobileStaffController::class, 'store'])
                ->middleware(['mobile.backoffice:staff', 'throttle:10,1', 'subscription.access']);
            Route::patch('/staff/{user}', [MobileStaffController::class, 'update'])
                ->middleware(['mobile.backoffice:staff', 'throttle:10,1', 'subscription.access']);
            Route::patch('/staff/{user}/pin', [MobileStaffController::class, 'updatePins'])
                ->middleware(['mobile.backoffice:staff', 'throttle:10,1', 'subscription.access']);
            Route::post('/admin-bridge-token', [MobileAdminBridgeController::class, 'issue'])
                ->middleware(['throttle:10,1', 'subscription.access']);

            Route::post('/pin/verify', [PosPinController::class, 'verify'])
                ->middleware(['throttle:10,1', 'subscription.access']);
            Route::get('/business-day/current', [PosBusinessDayController::class, 'current'])->middleware('throttle:60,1');
            Route::post('/business-day/start', [PosBusinessDayController::class, 'start'])
                ->middleware(['throttle:5,1', 'subscription.access']);
            Route::post('/business-day/reopen', [PosBusinessDayController::class, 'reopen'])
                ->middleware(['throttle:5,1', 'subscription.access']);
            Route::get('/business-day/z-reading-preview', [PosBusinessDayController::class, 'zReadingPreview'])
                ->middleware('throttle:30,1');
            Route::post('/business-day/end', [PosBusinessDayController::class, 'end'])
                ->middleware(['throttle:5,1', 'subscription.access']);

            Route::post('/shifts/start', [PosShiftController::class, 'start'])
                ->middleware(['throttle:10,1', 'subscription.access']);
            Route::get('/shifts/current/x-reading', [PosBusinessDayController::class, 'xReading'])
                ->middleware('throttle:30,1');
            Route::post('/shifts/end', [MobilePosController::class, 'endShift'])
                ->middleware(['throttle:10,1', 'subscription.access']);

            Route::get('/loyalty/customers', [MobilePosController::class, 'loyaltyCustomers'])
                ->middleware('throttle:60,1');
            Route::post('/loyalty/customers', [LoyaltySettingsController::class, 'storeCustomer'])
                ->middleware(['throttle:10,1', 'subscription.access']);

            Route::post('/sales/sync', [MobileSalesController::class, 'sync'])
                ->middleware(['throttle:30,1', 'api.usage', 'plan.entitlement:api_calls_per_day']);
            Route::post('/refunds/sync', [MobileRefundController::class, 'sync'])
                ->middleware(['throttle:30,1', 'api.usage', 'plan.entitlement:api_calls_per_day', 'subscription.access']);
            Route::post('/drawer/petty-cash/sync', [MobilePettyCashController::class, 'sync'])
                ->middleware(['throttle:30,1', 'api.usage', 'plan.entitlement:api_calls_per_day', 'subscription.access']);
            Route::post('/loyalty/points/sync', [MobilePointsLoyaltyController::class, 'sync'])
                ->middleware(['throttle:30,1', 'api.usage', 'plan.entitlement:api_calls_per_day', 'subscription.access']);
            Route::get('/sales/{sale}/receipt', [MobileSalesController::class, 'receipt'])
                ->middleware('throttle:60,1');
        });
    });
});
