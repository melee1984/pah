<?php

use App\Http\Controllers\Api\V1\Taxi\TaxiController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/taxi')->middleware('isRequest')->group(function () {
    Route::prefix('customer')->middleware(['auth:api', 'throttle:60,1'])->group(function () {
        Route::get('service-areas', [TaxiController::class, 'serviceAreas']);
        Route::post('route-preview', [TaxiController::class, 'routePreview']);
        Route::post('quotes', [TaxiController::class, 'quote']);
        Route::post('trips', [TaxiController::class, 'book']);
        Route::get('trips/current', [TaxiController::class, 'customerCurrent']);
        Route::get('trips/{trip}', [TaxiController::class, 'customerTrip'])->whereUuid('trip');
        Route::post('trips/{trip}/cancel', [TaxiController::class, 'customerCancel'])->whereUuid('trip');
    });
    Route::prefix('driver')->middleware(['auth:sanctum', 'rider.approved', 'throttle:90,1'])->group(function () {
        Route::get('state', [TaxiController::class, 'driverState']);
        Route::patch('availability', [TaxiController::class, 'availability']);
        Route::post('offers/{offer}/accept', [TaxiController::class, 'accept'])->whereUuid('offer');
        Route::post('offers/{offer}/decline', [TaxiController::class, 'decline'])->whereUuid('offer');
        Route::post('trips/{trip}/claim', [TaxiController::class, 'claim'])->whereUuid('trip');
        Route::post('trips/{trip}/actions/{action}', [TaxiController::class, 'action'])
            ->whereUuid('trip')->whereIn('action', ['arrive', 'start', 'complete', 'cancel']);
    });
});
