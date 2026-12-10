<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\MobileAuthController;
use App\Http\Controllers\Api\MobileBootstrapController;
use App\Http\Controllers\Api\MobilePettyCashController;
use App\Http\Controllers\Api\MobilePointsLoyaltyController;
use App\Http\Controllers\Api\MobilePosController;
use App\Http\Controllers\Api\MobileRefundController;
use App\Http\Controllers\Api\MobileSalesController;
use App\Http\Controllers\Api\PosBusinessDayController;
use App\Http\Controllers\Api\PosPinController;
use App\Http\Controllers\Api\PosShiftController;
use App\Http\Controllers\Api\ShiftSummaryController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\LoyaltySettingsController;
use App\Http\Controllers\MobileAdminBridgeController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
});

Route::middleware(['auth:sanctum', 'tenant.context'])->prefix('pos')->group(function () {
    Route::post('/pin/verify', [PosPinController::class, 'verify'])->middleware('throttle:10,1');
    Route::post('/shifts/start', [PosShiftController::class, 'start'])->middleware('throttle:10,1');
    Route::post('/shifts/{uuid}/end', [PosShiftController::class, 'end'])
        ->whereUuid('uuid')->middleware('throttle:10,1');
    Route::get('/shifts/current/x-reading', [PosBusinessDayController::class, 'xReading'])->middleware('throttle:30,1');
    Route::get('/business-day/current', [PosBusinessDayController::class, 'current'])->middleware('throttle:60,1');
    Route::post('/business-day/start', [PosBusinessDayController::class, 'start'])->middleware('throttle:5,1');
    Route::post('/business-day/reopen', [PosBusinessDayController::class, 'reopen'])->middleware('throttle:5,1');
    Route::get('/business-day/z-reading-preview', [PosBusinessDayController::class, 'zReadingPreview'])->middleware('throttle:30,1');
    Route::post('/business-day/end', [PosBusinessDayController::class, 'end'])->middleware('throttle:5,1');
});

Route::middleware(['auth:sanctum', 'tenant.context', 'api.usage', 'tenant.quota:api'])->group(function () {
    Route::get('/sync/pull', [SyncController::class, 'pull']);
    Route::post('/sync/push', [SyncController::class, 'push']);
    Route::get('/shifts/{uuid}/summary', [ShiftSummaryController::class, 'show']);
});

Route::prefix('v1/mobile')->group(function () {
    Route::post('/auth/login', [MobileAuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [MobileAuthController::class, 'logout'])->middleware('throttle:30,1');

        Route::middleware('tenant.context')->group(function () {
            Route::get('/auth/me', [MobileAuthController::class, 'me'])->middleware('throttle:60,1');
            Route::get('/bootstrap', [MobileBootstrapController::class, 'show'])->middleware('throttle:30,1');
            Route::post('/admin-bridge-token', [MobileAdminBridgeController::class, 'issue'])
                ->middleware('throttle:10,1');

            Route::post('/pin/verify', [PosPinController::class, 'verify'])->middleware('throttle:10,1');
            Route::get('/business-day/current', [PosBusinessDayController::class, 'current'])->middleware('throttle:60,1');
            Route::post('/business-day/start', [PosBusinessDayController::class, 'start'])->middleware('throttle:5,1');
            Route::post('/business-day/reopen', [PosBusinessDayController::class, 'reopen'])->middleware('throttle:5,1');
            Route::get('/business-day/z-reading-preview', [PosBusinessDayController::class, 'zReadingPreview'])
                ->middleware('throttle:30,1');
            Route::post('/business-day/end', [PosBusinessDayController::class, 'end'])->middleware('throttle:5,1');

            Route::post('/shifts/start', [PosShiftController::class, 'start'])->middleware('throttle:10,1');
            Route::get('/shifts/current/x-reading', [PosBusinessDayController::class, 'xReading'])
                ->middleware('throttle:30,1');
            Route::post('/shifts/end', [MobilePosController::class, 'endShift'])->middleware('throttle:10,1');

            Route::get('/loyalty/customers', [MobilePosController::class, 'loyaltyCustomers'])
                ->middleware('throttle:60,1');
            Route::post('/loyalty/customers', [LoyaltySettingsController::class, 'storeCustomer'])
                ->middleware('throttle:10,1');

            Route::post('/sales/sync', [MobileSalesController::class, 'sync'])
                ->middleware(['throttle:30,1', 'api.usage', 'tenant.quota:api']);
            Route::post('/refunds/sync', [MobileRefundController::class, 'sync'])
                ->middleware(['throttle:30,1', 'api.usage', 'tenant.quota:api']);
            Route::post('/drawer/petty-cash/sync', [MobilePettyCashController::class, 'sync'])
                ->middleware(['throttle:30,1', 'api.usage', 'tenant.quota:api']);
            Route::post('/loyalty/points/sync', [MobilePointsLoyaltyController::class, 'sync'])
                ->middleware(['throttle:30,1', 'api.usage', 'tenant.quota:api']);
            Route::get('/sales/{sale}/receipt', [MobileSalesController::class, 'receipt'])
                ->middleware('throttle:60,1');
        });
    });
});
