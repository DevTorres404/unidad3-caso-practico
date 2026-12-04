<?php

use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\InternalMarketplaceController;
use App\Http\Controllers\Api\V1\InternalPlatformMetricsController;
use App\Http\Controllers\Api\V1\InternalTenantBootstrapController;
use App\Http\Controllers\Api\V1\OrganizerController;
use App\Http\Controllers\Api\V1\SectionController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['service' => 'events-service', 'status' => 'ok']));

Route::prefix('v1')->group(function (): void {
    // Platform metrics aggregation (exclusively internal.token, exempt from tenant.context)
    Route::get('/internal/platform/metrics', InternalPlatformMetricsController::class)
        ->middleware(['internal.token']);

    // Internal tenant onboarding bootstrap (internal.token + tenant.context)
    Route::post('/internal/tenants/bootstrap', [InternalTenantBootstrapController::class, 'bootstrap'])
        ->middleware(['internal.token', 'tenant.context']);

    // Unified marketplace internal read endpoints (exclusively internal.token, exempt from tenant.context)
    Route::prefix('internal/marketplace')
        ->middleware(['internal.token'])
        ->group(function (): void {
            Route::get('/events', [InternalMarketplaceController::class, 'events']);
            Route::get('/events/{eventId}/tenant', [InternalMarketplaceController::class, 'eventTenant'])->whereUuid('eventId');
            Route::get('/events/{eventId}/sections', [InternalMarketplaceController::class, 'eventSections'])->whereUuid('eventId');
        });

    // Tenant-scoped public catalog and admin mutations
    Route::middleware(['tenant.context'])->group(function (): void {
        Route::get('/events', [EventController::class, 'index']);
        Route::get('/events/{eventId}', [EventController::class, 'show'])->whereUuid('eventId');
        Route::get('/events/{eventId}/sections', [SectionController::class, 'index'])->whereUuid('eventId');
        Route::get('/organizers', [OrganizerController::class, 'index']);

        Route::middleware(['user.context', 'role.admin'])->group(function (): void {
            Route::post('/events', [EventController::class, 'store']);
            Route::put('/events/{eventId}', [EventController::class, 'update'])->whereUuid('eventId');
            Route::delete('/events/{eventId}', [EventController::class, 'destroy'])->whereUuid('eventId');

            Route::post('/events/{eventId}/sections', [SectionController::class, 'store'])->whereUuid('eventId');
            Route::put('/events/{eventId}/sections/{sectionId}', [SectionController::class, 'update'])
                ->whereUuid(['eventId', 'sectionId']);
            Route::delete('/events/{eventId}/sections/{sectionId}', [SectionController::class, 'destroy'])
                ->whereUuid(['eventId', 'sectionId']);
        });
    });
});
