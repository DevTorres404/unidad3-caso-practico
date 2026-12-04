<?php

use App\Http\Controllers\Api\V1\AvailabilityController;
use App\Http\Controllers\Api\V1\InternalPlatformMetricsController;
use App\Http\Controllers\Api\V1\InternalSeatController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['service' => 'availability-service', 'status' => 'ok']));

Route::prefix('v1')->group(function (): void {
    // Platform metrics aggregation (exclusively internal.token, exempt from tenant.context)
    Route::get('/internal/platform/metrics', InternalPlatformMetricsController::class)
        ->middleware(['internal.token']);

    // Public tenant-scoped availability endpoints
    Route::middleware(['tenant.context'])->group(function (): void {
        Route::get('/events/{eventId}/seats', [AvailabilityController::class, 'seats'])->whereUuid('eventId');
        Route::get('/events/{eventId}/availability/summary', [AvailabilityController::class, 'summary'])->whereUuid('eventId');
    });

    // Internal tenant-scoped seat mutations (internal.token before tenant.context)
    Route::prefix('internal/seats')
        ->middleware(['internal.token', 'tenant.context'])
        ->group(function (): void {
            Route::post('/reserve', [InternalSeatController::class, 'reserve']);
            Route::post('/confirm', [InternalSeatController::class, 'confirm']);
            Route::post('/release', [InternalSeatController::class, 'release']);
        });
});
