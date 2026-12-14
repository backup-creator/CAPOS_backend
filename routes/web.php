<?php

use App\Http\Controllers\AccountPrivacyController;
use App\Http\Controllers\Api\PosBusinessDayController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\CloudHqWebController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DownloadReleaseController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\LegacyPosDecommissionController;
use App\Http\Controllers\LicensePortalController;
use App\Http\Controllers\LoyaltySettingsController;
use App\Http\Controllers\MarketingController;
use App\Http\Controllers\MobileAdminBridgeController;
use App\Http\Controllers\PlatformAdminController;
use App\Http\Controllers\PosAdminController;
use App\Http\Controllers\PosTerminalController;
use App\Http\Controllers\StoreContextController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Services\EntitlementService;
use App\Services\LoyaltyService;
use App\Services\StoreAccessService;
use App\Services\StoreInventoryService;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/health', HealthController::class)
    ->withoutMiddleware([
        HandleInertiaRequests::class,
        VerifyCsrfToken::class,
        StartSession::class,
        ShareErrorsFromSession::class,
    ])
    ->name('health');
Route::get('/', [MarketingController::class, 'home'])->name('home');
Route::get('/downloads', [DownloadReleaseController::class, 'index'])->name('downloads.index');
Route::get('/downloads/{downloadRelease}/{format}', [DownloadReleaseController::class, 'download'])
    ->where('format', 'apk|zip')
    ->middleware('throttle:30,1')
    ->name('downloads.file');
Route::get('/terms', [MarketingController::class, 'terms'])->name('terms');
Route::get('/privacy', [MarketingController::class, 'privacy'])->name('privacy');
Route::get('/legal/terms', [MarketingController::class, 'terms'])->name('legal.terms');
Route::get('/legal/privacy', [MarketingController::class, 'privacy'])->name('legal.privacy');
Route::get('/robots.txt', [MarketingController::class, 'robots'])->name('robots');
Route::get('/sitemap.xml', [MarketingController::class, 'sitemap'])->name('sitemap');
Route::post('/privacy/consent', [AccountPrivacyController::class, 'consent'])
    ->middleware('throttle:10,1')->name('privacy.consent');
Route::get('/mobile-bridge/login', [MobileAdminBridgeController::class, 'login'])
    ->middleware('throttle:20,1')->name('mobile-bridge.login');

Route::middleware(['auth', 'verified', 'tenant.context', 'tenant.admin'])->group(function () {
    Route::get('/workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');
    Route::post('/workspaces', [WorkspaceController::class, 'store'])
        ->middleware(['plan.entitlement:max_workspaces', 'plan.entitlement:max_stores'])
        ->name('workspaces.store');
    Route::post('/workspaces/switch', [WorkspaceController::class, 'switch'])->name('workspaces.switch');

    Route::get('/billing', [BillingController::class, 'index'])->name('billing');
    Route::post('/billing/plan', [BillingController::class, 'selectPlan'])
        ->middleware('throttle:10,1')->name('billing.plan');
    Route::post('/billing/cancel', [BillingController::class, 'cancel'])->name('billing.cancel');
    Route::get('/account/export', [AccountPrivacyController::class, 'export'])->name('account.export');
    Route::delete('/account', [AccountPrivacyController::class, 'destroy'])
        ->middleware('throttle:5,60')->name('account.destroy');
});

Route::post('active-store', [StoreContextController::class, 'update'])
    ->middleware(['auth', 'verified', 'tenant.context'])->name('store-context.update');

Route::middleware(['auth', 'verified', 'tenant.context', 'subscription.access'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('reports', [CloudHqWebController::class, 'reports'])->name('cloudhq.reports');
    Route::redirect('settings', '/store-settings')->name('cloudhq.settings');
    Route::get('pos', fn () => redirect()->route('dashboard'))->name('pos.redirect');
    Route::get('pos/terminal', function (
        PosTerminalController $terminal,
        EntitlementService $entitlements,
        LoyaltyService $loyalty,
        StoreAccessService $storeAccess,
        StoreInventoryService $inventory,
    ) {
        if (config('capos.legacy_pos_compatibility', false)) {
            return $terminal->index(
                request(),
                $entitlements,
                $loyalty,
                $storeAccess,
                $inventory,
            );
        }

        return redirect()->route('dashboard');
    })->name('pos.terminal');
    Route::get('pos/terminal/sync/pull', [SyncController::class, 'pull'])
        ->middleware('throttle:60,1')->name('pos.terminal.sync.pull');
    Route::post('pos/terminal/sync/push', [LegacyPosDecommissionController::class, 'gone'])
        ->middleware('throttle:30,1')->name('pos.terminal.sync.push');
    Route::post('pos/terminal/cart-void', [LegacyPosDecommissionController::class, 'gone'])
        ->middleware('throttle:30,1')->name('pos.terminal.cart-void');
    Route::post('pos/terminal/inventory/quick-stock-in', [LegacyPosDecommissionController::class, 'gone'])
        ->middleware('throttle:10,1')->name('pos.terminal.inventory.quick-stock-in');
    Route::post('pos/terminal/customers', [LegacyPosDecommissionController::class, 'gone'])
        ->middleware('throttle:30,1')->name('pos.terminal.customers.store');
    Route::post('pos/terminal/pin/verify', [LegacyPosDecommissionController::class, 'gone'])
        ->middleware('throttle:10,1')->name('pos.terminal.pin.verify');
    Route::post('pos/terminal/shifts/start', [LegacyPosDecommissionController::class, 'gone'])
        ->middleware('throttle:10,1')->name('pos.terminal.shifts.start');
    Route::post('pos/terminal/shifts/{uuid}/end', [LegacyPosDecommissionController::class, 'gone'])
        ->whereUuid('uuid')->middleware('throttle:10,1')->name('pos.terminal.shifts.end');
    Route::get('pos/terminal/business-day/current', [PosBusinessDayController::class, 'current'])
        ->middleware('throttle:60,1')->name('pos.terminal.business-day.current');
    Route::post('pos/terminal/business-day/start', [LegacyPosDecommissionController::class, 'gone'])
        ->middleware('throttle:5,1')->name('pos.terminal.business-day.start');
    Route::post('pos/terminal/business-day/reopen', [LegacyPosDecommissionController::class, 'gone'])
        ->middleware('throttle:5,1')->name('pos.terminal.business-day.reopen');
    Route::get('pos/terminal/business-day/z-reading-preview', [PosBusinessDayController::class, 'zReadingPreview'])
        ->middleware('throttle:30,1')->name('pos.terminal.business-day.z-reading-preview');
    Route::post('pos/terminal/business-day/end', [LegacyPosDecommissionController::class, 'gone'])
        ->middleware('throttle:5,1')->name('pos.terminal.business-day.end');
    Route::get('pos/terminal/shifts/current/x-reading', [PosBusinessDayController::class, 'xReading'])
        ->middleware('throttle:30,1')->name('pos.terminal.shifts.x-reading');
    Route::get('eod-reports', [PosBusinessDayController::class, 'history'])->name('pos.business-days.history');

    Route::middleware('tenant.admin')->group(function () {
        Route::get('loyalty', [LoyaltySettingsController::class, 'index'])->name('pos.loyalty');
        Route::post('loyalty', [LoyaltySettingsController::class, 'update'])->name('pos.loyalty.update');
        Route::get('products', [PosAdminController::class, 'products'])->name('pos.products');
        Route::post('products', [PosAdminController::class, 'saveProduct'])
            ->middleware('plan.entitlement:max_skus')->name('pos.products.store');
        Route::put('products/{product}', [PosAdminController::class, 'saveProduct'])->name('pos.products.update');
        Route::delete('products/{product}', [PosAdminController::class, 'deleteProduct'])->name('pos.products.delete');
        Route::get('categories', fn () => redirect()->route('pos.products'))->name('pos.categories.index');
        Route::get('categories/{category}', fn (string $category) => redirect()
            ->route('pos.products')
            ->with('category_notice', 'Category details are managed from Products. Use the Edit action to make changes.'))
            ->whereNumber('category')
            ->name('pos.categories.show.redirect');
        Route::post('categories', [PosAdminController::class, 'saveCategory'])->name('pos.categories.store');
        Route::put('categories/{category}', [PosAdminController::class, 'saveCategory'])->name('pos.categories.update');
        Route::delete('categories/{category}', [PosAdminController::class, 'deleteCategory'])->name('pos.categories.delete');
        Route::post('variants', [PosAdminController::class, 'saveVariant'])->name('pos.variants.store');
        Route::put('variants/{variant}', [PosAdminController::class, 'saveVariant'])->name('pos.variants.update');
        Route::delete('variants/{variant}', [PosAdminController::class, 'deleteVariant'])->name('pos.variants.delete');
        Route::post('modifiers', [PosAdminController::class, 'saveModifier'])->name('pos.modifiers.store');
        Route::put('modifiers/{modifier}', [PosAdminController::class, 'saveModifier'])->name('pos.modifiers.update');
        Route::delete('modifiers/{modifier}', [PosAdminController::class, 'deleteModifier'])->name('pos.modifiers.delete');

        Route::get('inventory', [PosAdminController::class, 'inventory'])->name('pos.inventory');
        Route::post('inventory/stock-in', [PosAdminController::class, 'stockIn'])->name('pos.inventory.stock-in');
        Route::post('inventory/adjust', [PosAdminController::class, 'stockAdjust'])->name('pos.inventory.adjust');
    });

    Route::get('shifts', [PosAdminController::class, 'shifts'])->name('pos.shifts');
    Route::post('shifts/{shift}/close', [LegacyPosDecommissionController::class, 'gone'])
        ->middleware('throttle:10,1')->name('pos.shifts.close');
    Route::get('sales', [PosAdminController::class, 'sales'])->name('pos.sales');
    Route::post('sales/{sale}/receipt/reprint', [PosAdminController::class, 'logReceiptReprint'])
        ->middleware('throttle:20,1')->name('pos.sales.receipt.reprint');
    Route::post('sales/{sale}/void', [LegacyPosDecommissionController::class, 'gone'])->name('pos.sales.void');
    Route::post('pos/terminal/sales/{saleUuid}/void', [LegacyPosDecommissionController::class, 'gone'])
        ->whereUuid('saleUuid')->middleware('throttle:10,1')->name('pos.terminal.sales.void');
    Route::put('sale-items/{saleItem}/service-status', [PosAdminController::class, 'updateServiceStatus'])
        ->name('pos.sale-items.service-status');

    Route::get('store-settings', [PosAdminController::class, 'settings'])->name('pos.settings');
    Route::post('store-settings', [PosAdminController::class, 'updateSettings'])->name('pos.settings.update');

    Route::middleware('tenant.admin')->group(function () {
        Route::get('users', [PosAdminController::class, 'users'])->name('pos.users');
        Route::post('users', [PosAdminController::class, 'saveUser'])
            ->middleware('plan.entitlement:max_users')->name('pos.users.store');
        Route::put('users/{user}', [PosAdminController::class, 'saveUser'])->name('pos.users.update');
    });
});

Route::middleware(['auth', 'platform.admin'])->prefix('platform')->name('platform.')->group(function () {
    Route::get('/', [PlatformAdminController::class, 'index'])->name('dashboard');
    Route::get('/tenants', [PlatformAdminController::class, 'tenants'])->name('tenants.index');
    Route::put('/plans/{plan}', [PlatformAdminController::class, 'updatePlan'])->name('plans.update');
    Route::post('/tenants/{tenant}/toggle-status', [PlatformAdminController::class, 'toggleTenant'])
        ->name('tenants.toggle');
    Route::post('/licenses/public-keys', [LicensePortalController::class, 'registerKey'])->name('licenses.keys.store');
    Route::post('/licenses/requests', [LicensePortalController::class, 'createRequest'])->name('licenses.requests.store');
    Route::post('/licenses/requests/{licenseSigningRequest}/submit', [LicensePortalController::class, 'submitToken'])
        ->name('licenses.requests.submit');
    Route::post('/licenses/requests/{licenseSigningRequest}/cancel', [LicensePortalController::class, 'cancel'])
        ->name('licenses.requests.cancel');
    Route::post('/licenses/requests/{licenseSigningRequest}/supersede', [LicensePortalController::class, 'supersede'])
        ->name('licenses.requests.supersede');
    Route::post('/licenses/public-keys/{keyId}/status', [LicensePortalController::class, 'updateKeyStatus'])
        ->name('licenses.keys.status');
    Route::get('/licensing', [CloudHqWebController::class, 'licensing'])->name('licenses.index');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
