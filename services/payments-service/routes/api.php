<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\PaymentController;
Route::get('/health', fn () => response()->json(['service' => 'payments-service', 'status' => 'ok']));
Route::prefix('v1')->middleware('user.context')->group(function () {
    Route::post('/payments', [PaymentController::class, 'store'])->middleware('idempotency');
    Route::get('/payments/{paymentId}', [PaymentController::class, 'show'])->whereUuid('paymentId')->middleware('resource.owner');
    Route::get('/bookings/{bookingId}/payments', [PaymentController::class, 'byBooking'])->whereUuid('bookingId')->middleware('resource.owner');
});
