<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\BookingService;
use Illuminate\Http\JsonResponse;

class InternalBookingController extends Controller
{
    public function __construct(private readonly BookingService $bookingService) {}

    public function show(string $bookingId): JsonResponse
    {
        $booking = $this->bookingService->getBooking($bookingId);

        return response()->json([
            'booking_id' => $booking->id,
            'tenant_id' => $booking->tenant_id,
            'user_id' => $booking->user_id,
            'event_id' => $booking->event_id,
            'status' => $booking->status->value,
            'total_amount_cents' => $booking->total_amount_cents,
            'currency' => $booking->currency,
            'expires_at' => $booking->expires_at->utc()->toIso8601String(),
            'seat_ids' => $booking->items->pluck('seat_id')->values()->all(),
        ]);
    }
}
