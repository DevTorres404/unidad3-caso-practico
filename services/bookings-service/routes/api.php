<?php

use App\Http\Controllers\Api\V1\AdminBookingController;
use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\InternalBookingController;
use App\Http\Controllers\Api\V1\InternalMarketplaceController;
use App\Http\Controllers\Api\V1\InternalPlatformMetricsController;
use App\Http\Controllers\Api\V1\TicketController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['service' => 'bookings-service', 'status' => 'ok']));

Route::prefix('v1')->group(function (): void {
    // Platform metrics aggregation (exclusively internal.token, exempt from tenant.context)
    Route::get('/internal/platform/metrics', InternalPlatformMetricsController::class)
        ->middleware(['internal.token']);

    // Unified marketplace internal read endpoints (exclusively internal.token, exempt from tenant.context)
    Route::prefix('internal/marketplace')
        ->middleware(['internal.token'])
        ->group(function (): void {
            Route::get('/users/{userId}/bookings', [InternalMarketplaceController::class, 'userBookings'])->whereUuid('userId');
            Route::get('/bookings/{bookingId}/tenant', [InternalMarketplaceController::class, 'bookingTenant'])->whereUuid('bookingId');
            Route::get('/tickets/{ticketCode}/tenant', [InternalMarketplaceController::class, 'ticketTenant']);
        });

    // Internal tenant-scoped endpoints (internal.token before tenant.context)
    Route::prefix('internal')
        ->middleware(['internal.token', 'tenant.context'])
        ->group(function (): void {
            Route::get('/bookings/{bookingId}', [InternalBookingController::class, 'show'])->whereUuid('bookingId');
        });

    // Tenant-scoped admin sales and sold-tickets endpoints
    Route::prefix('admin')
        ->middleware(['tenant.context', 'user.context', 'role.admin'])
        ->group(function (): void {
            Route::get('/bookings', [AdminBookingController::class, 'index']);
            Route::get('/events/{eventId}/tickets', [AdminBookingController::class, 'eventTickets'])->whereUuid('eventId');
        });

    // Tenant-scoped protected user endpoints (role.customer before idempotency and resource.owner)
    Route::middleware(['tenant.context', 'user.context'])->group(function (): void {
        Route::post('/bookings', [BookingController::class, 'store'])
            ->middleware(['role.customer', 'idempotency']);

        Route::post('/bookings/{bookingId}/cancel', [BookingController::class, 'cancel'])
            ->whereUuid('bookingId')
            ->middleware(['role.customer', 'resource.owner']);

        Route::middleware(['resource.owner'])->group(function (): void {
            Route::get('/bookings/{bookingId}', [BookingController::class, 'show'])->whereUuid('bookingId');
            Route::get('/users/{userId}/bookings', [BookingController::class, 'userBookings'])->whereUuid('userId');
            Route::get('/bookings/{bookingId}/tickets', [TicketController::class, 'byBooking'])->whereUuid('bookingId');
            Route::get('/tickets/{ticketCode}', [TicketController::class, 'show']);
        });
    });
});
