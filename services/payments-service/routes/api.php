<?php

use App\Http\Controllers\Api\V1\InternalMarketplaceController;
use App\Http\Controllers\Api\V1\InternalPlatformMetricsController;
use App\Http\Controllers\Api\V1\PaymentController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['service' => 'payments-service', 'status' => 'ok']));

Route::prefix('v1')->group(function (): void {
    // Platform metrics aggregation (exclusively internal.token, exempt from tenant.context)
    Route::get('/internal/platform/metrics', InternalPlatformMetricsController::class)
        ->middleware(['internal.token']);

    // Unified marketplace internal read endpoint (exclusively internal.token, exempt from tenant.context)
    Route::get('/internal/marketplace/payments/{paymentId}/tenant', [InternalMarketplaceController::class, 'paymentTenant'])
        ->whereUuid('paymentId')
        ->middleware(['internal.token']);

    // Tenant-scoped protected payment endpoints (role.customer before idempotency)
    Route::middleware(['tenant.context', 'user.context'])->group(function (): void {
        Route::post('/payments', [PaymentController::class, 'store'])
            ->middleware(['role.customer', 'idempotency']);

        Route::middleware(['resource.owner'])->group(function (): void {
            Route::get('/payments/{paymentId}', [PaymentController::class, 'show'])->whereUuid('paymentId');
            Route::get('/bookings/{bookingId}/payments', [PaymentController::class, 'byBooking'])->whereUuid('bookingId');
        });
    });
});
