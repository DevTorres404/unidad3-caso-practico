<?php

use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\InternalBookingController;
use App\Http\Controllers\Api\V1\TicketController;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['service' => 'bookings-service', 'status' => 'ok']));

Route::prefix('v1')->group(function (): void {
    // Internal endpoints (protected by constant-time X-Internal-Service-Token, no user context)
    Route::prefix('internal')
        ->middleware(['internal.token'])
        ->group(function (): void {
            Route::get('/bookings/{bookingId}', [InternalBookingController::class, 'show'])->whereUuid('bookingId');
        });

    // Protected user endpoints (order per design.md §6.5: RequireUserContext -> IdempotencyKey -> EnsureResourceOwner)
    Route::middleware(['user.context'])->group(function (): void {
        Route::post('/bookings', [BookingController::class, 'store'])->middleware(['idempotency']);

        Route::middleware(['resource.owner'])->group(function (): void {
            Route::get('/bookings/{bookingId}', [BookingController::class, 'show'])->whereUuid('bookingId');
            Route::post('/bookings/{bookingId}/cancel', [BookingController::class, 'cancel'])->whereUuid('bookingId');
            Route::get('/users/{userId}/bookings', [BookingController::class, 'userBookings'])->whereUuid('userId');
            Route::get('/bookings/{bookingId}/tickets', [TicketController::class, 'byBooking'])->whereUuid('bookingId');
            Route::get('/tickets/{ticketCode}', [TicketController::class, 'show']);
        });
    });
});
