<?php

/*
|--------------------------------------------------------------------------
| VTC module routes (car + driver)
|--------------------------------------------------------------------------
|
| Required from routes/api.php, so everything here is under /api. Kept in its
| own file so the VTC module never edits the LCP route groups. Public and
| client routes sit behind `vtc.enabled` (404 while LCP_VTC_ENABLED is off);
| admin routes do not, so prices and categories can be set up before opening.
|
*/

use App\Http\Controllers\Api\Admin\Vtc\VtcBrandSupplementController;
use App\Http\Controllers\Api\Admin\Vtc\VtcCategoryAdminController;
use App\Http\Controllers\Api\Admin\Vtc\VtcFinanceAdminController;
use App\Http\Controllers\Api\Admin\Vtc\VtcFlatRateAdminController;
use App\Http\Controllers\Api\Admin\Vtc\VtcMadAdminController;
use App\Http\Controllers\Api\Admin\Vtc\VtcProviderAdminController;
use App\Http\Controllers\Api\Admin\Vtc\VtcQuoteAdminController;
use App\Http\Controllers\Api\Admin\Vtc\VtcRideAdminController;
use App\Http\Controllers\Api\Vtc\VtcCategoryController;
use App\Http\Controllers\Api\Vtc\VtcDriverController;
use App\Http\Controllers\Api\Vtc\VtcMadController;
use App\Http\Controllers\Api\Vtc\VtcProviderController;
use App\Http\Controllers\Api\Vtc\VtcQuoteController;
use App\Http\Controllers\Api\Vtc\VtcRideController;
use Illuminate\Support\Facades\Route;

// Always reachable: tells the frontend whether to show VTC entry points.
Route::get('/vtc/status', [VtcCategoryController::class, 'status']);

Route::middleware('vtc.enabled')->group(function () {

    // ---------------------------------------------------------------- Public
    Route::prefix('vtc')->group(function () {
        Route::get('/categories', [VtcCategoryController::class, 'index']);
        Route::get('/drivers/nearby', [VtcCategoryController::class, 'nearbyDrivers'])->middleware('throttle:60,1');

        Route::post('/quotes', [VtcQuoteController::class, 'store'])->middleware('throttle:30,1');
        Route::get('/quotes/mine', [VtcQuoteController::class, 'mine'])->middleware('auth:api');
        Route::get('/quotes/{uuid}', [VtcQuoteController::class, 'show']);
        Route::post('/quotes/{uuid}/select', [VtcQuoteController::class, 'select']);

        // Mise à disposition — request without an account
        Route::post('/mad-requests', [VtcMadController::class, 'store'])->middleware('throttle:10,1');
        Route::get('/mad-requests/mine', [VtcMadController::class, 'mine'])->middleware(['auth:api', 'verified']);
        Route::get('/mad-requests/{uuid}', [VtcMadController::class, 'show']);
        Route::post('/mad-requests/{uuid}/accept', [VtcMadController::class, 'accept'])->middleware(['auth:api', 'verified']);
        Route::post('/mad-requests/{uuid}/cancel', [VtcMadController::class, 'cancel'])->middleware(['auth:api', 'verified']);
    });

    // ---------------------------------------------------------------- Client
    Route::prefix('vtc')->middleware(['auth:api', 'verified'])->group(function () {
        Route::get('/rides', [VtcRideController::class, 'index']);
        Route::post('/rides', [VtcRideController::class, 'store']);
        Route::get('/payments/verify', [VtcRideController::class, 'verifyPayment']);
        Route::get('/rides/{uuid}', [VtcRideController::class, 'show']);
        Route::post('/rides/{uuid}/checkout', [VtcRideController::class, 'checkout']);
        Route::get('/rides/{uuid}/cancellation-quote', [VtcRideController::class, 'cancellationQuote']);
        Route::post('/rides/{uuid}/cancel', [VtcRideController::class, 'cancel']);
        Route::post('/rides/{uuid}/request-cancellation', [VtcRideController::class, 'requestCancellation']);
    });

    // ---------------------------------------------------------------- Driver
    Route::prefix('vtc/driver')->middleware(['auth:api', 'verified'])->group(function () {
        Route::get('/session', [VtcDriverController::class, 'session']);
        Route::patch('/session', [VtcDriverController::class, 'updateSession']);
        Route::patch('/location', [VtcDriverController::class, 'location'])->middleware('throttle:20,1');
        Route::get('/offers', [VtcDriverController::class, 'offers']);
        Route::post('/offers/{uuid}/accept', [VtcDriverController::class, 'acceptOffer']);
        Route::post('/offers/{uuid}/decline', [VtcDriverController::class, 'declineOffer']);
        Route::get('/marketplace', [VtcDriverController::class, 'marketplace']);
        Route::post('/marketplace/{uuid}/claim', [VtcDriverController::class, 'claim']);
        Route::post('/marketplace/{uuid}/request', [VtcDriverController::class, 'requestMad']);
        Route::get('/claims', [VtcDriverController::class, 'claims']);
        Route::get('/earnings', [VtcDriverController::class, 'earnings']);
        Route::post('/rides/{uuid}/claims', [VtcDriverController::class, 'storeClaim']);
        Route::get('/rides', [VtcDriverController::class, 'rides']);
        Route::post('/rides/{uuid}/withdraw', [VtcDriverController::class, 'withdraw']);
        Route::post('/rides/{uuid}/en-route', [VtcDriverController::class, 'enRoute']);
        Route::post('/rides/{uuid}/arrived', [VtcDriverController::class, 'arrived']);
        Route::post('/rides/{uuid}/start', [VtcDriverController::class, 'start']);
        Route::post('/rides/{uuid}/complete', [VtcDriverController::class, 'complete']);
        Route::post('/rides/{uuid}/no-show', [VtcDriverController::class, 'noShow']);
    });
});

// --------------------------------------------- Provider (driver / société)
// Gated separately (`vtc.onboarding`) so drivers and sociétés can complete
// their dossier before the service opens to clients.
Route::prefix('vtc/provider')->middleware(['auth:api', 'verified', 'vtc.onboarding'])->group(function () {
    Route::get('/', [VtcProviderController::class, 'show']);
    Route::post('/', [VtcProviderController::class, 'enrol']);
    Route::put('/', [VtcProviderController::class, 'update']);
    Route::post('/documents', [VtcProviderController::class, 'uploadDocument']);
    Route::post('/submit', [VtcProviderController::class, 'submit']);

    Route::post('/associates', [VtcProviderController::class, 'storeAssociate']);
    Route::put('/associates/{uuid}', [VtcProviderController::class, 'updateAssociate']);
    Route::delete('/associates/{uuid}', [VtcProviderController::class, 'destroyAssociate']);

    Route::post('/vehicles', [VtcProviderController::class, 'storeVehicle']);
    Route::delete('/vehicles/{uuid}', [VtcProviderController::class, 'destroyVehicle']);

    Route::get('/drivers', [VtcProviderController::class, 'companyDrivers']);
    Route::post('/drivers/{driverProfileId}', [VtcProviderController::class, 'enrolCompanyDriver'])->whereNumber('driverProfileId');
});

// --------------------------------------------------------------------- Admin
Route::prefix('admin/vtc')->middleware(['auth:api', 'admin', 'staff.area'])->group(function () {
    Route::get('/categories', [VtcCategoryAdminController::class, 'index']);
    Route::post('/categories', [VtcCategoryAdminController::class, 'store']);
    Route::put('/categories/{uuid}', [VtcCategoryAdminController::class, 'update']);
    Route::put('/categories/{uuid}/pricing', [VtcCategoryAdminController::class, 'updatePricing']);

    Route::post('/brand-supplements', [VtcBrandSupplementController::class, 'store']);
    Route::put('/brand-supplements/{id}', [VtcBrandSupplementController::class, 'update']);
    Route::delete('/brand-supplements/{id}', [VtcBrandSupplementController::class, 'destroy']);

    // Forfaits (zones à prix fixe), globe %, tester
    Route::get('/flat-rates', [VtcFlatRateAdminController::class, 'index']);
    Route::post('/flat-rates', [VtcFlatRateAdminController::class, 'storeFlatRate']);
    Route::post('/flat-rates/test', [VtcFlatRateAdminController::class, 'test']);
    Route::put('/flat-rates/{uuid}', [VtcFlatRateAdminController::class, 'updateFlatRate']);
    Route::delete('/flat-rates/{uuid}', [VtcFlatRateAdminController::class, 'destroyFlatRate']);
    Route::post('/zones', [VtcFlatRateAdminController::class, 'storeZone']);
    Route::put('/zones/{uuid}', [VtcFlatRateAdminController::class, 'updateZone']);
    Route::delete('/zones/{uuid}', [VtcFlatRateAdminController::class, 'destroyZone']);
    Route::post('/price-adjustments', [VtcFlatRateAdminController::class, 'storeAdjustment']);
    Route::put('/price-adjustments/{uuid}', [VtcFlatRateAdminController::class, 'updateAdjustment']);
    Route::delete('/price-adjustments/{uuid}', [VtcFlatRateAdminController::class, 'destroyAdjustment']);

    Route::get('/quotes', [VtcQuoteAdminController::class, 'index']);
    Route::get('/quotes/{uuid}', [VtcQuoteAdminController::class, 'show']);

    Route::get('/rides', [VtcRideAdminController::class, 'index']);
    Route::get('/rides/{uuid}', [VtcRideAdminController::class, 'show']);
    Route::post('/rides/{uuid}/hold', [VtcRideAdminController::class, 'hold']);
    Route::post('/rides/{uuid}/release', [VtcRideAdminController::class, 'release']);
    Route::post('/rides/{uuid}/block', [VtcRideAdminController::class, 'setBlocked']);
    Route::post('/rides/{uuid}/cancel', [VtcRideAdminController::class, 'cancel']);
    Route::put('/rides/{uuid}/notes', [VtcRideAdminController::class, 'updateNotes']);
    Route::get('/rides/{uuid}/eligible-drivers', [VtcRideAdminController::class, 'eligibleDrivers']);
    Route::post('/rides/{uuid}/assign', [VtcRideAdminController::class, 'assign']);
    Route::post('/rides/{uuid}/withdraw', [VtcRideAdminController::class, 'withdraw']);

    Route::get('/providers', [VtcProviderAdminController::class, 'index']);
    Route::get('/providers/{uuid}', [VtcProviderAdminController::class, 'show']);
    Route::post('/providers/{uuid}/activate', [VtcProviderAdminController::class, 'activate']);
    Route::post('/providers/{uuid}/reject', [VtcProviderAdminController::class, 'reject']);
    Route::post('/providers/{uuid}/block', [VtcProviderAdminController::class, 'block']);
    Route::put('/providers/{uuid}/categories', [VtcProviderAdminController::class, 'updateCategories']);
    Route::post('/documents/{uuid}/review', [VtcProviderAdminController::class, 'reviewDocument']);
    Route::post('/vehicles/{uuid}/validate', [VtcProviderAdminController::class, 'validateVehicle']);
    Route::post('/vehicles/{uuid}/reject', [VtcProviderAdminController::class, 'rejectVehicle']);

    Route::get('/mad-requests', [VtcMadAdminController::class, 'index']);
    Route::get('/mad-requests/{uuid}', [VtcMadAdminController::class, 'show']);
    Route::post('/mad-requests/{uuid}/quote', [VtcMadAdminController::class, 'quote']);
    Route::post('/mad-requests/{uuid}/decline', [VtcMadAdminController::class, 'decline']);
    Route::put('/mad-requests/{uuid}/notes', [VtcMadAdminController::class, 'notes']);

    Route::get('/claims', [VtcFinanceAdminController::class, 'claims']);
    Route::post('/claims/{uuid}/decide', [VtcFinanceAdminController::class, 'decideClaim']);
    Route::get('/client-charges', [VtcFinanceAdminController::class, 'charges']);
    Route::post('/client-charges/{uuid}/charge', [VtcFinanceAdminController::class, 'charge']);
    Route::post('/client-charges/{uuid}/settle', [VtcFinanceAdminController::class, 'settle']);
});
