<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BookingStatus;
use App\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use App\Http\Resources\TicketResource;
use App\Models\Booking;
use App\Models\Ticket;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

class TicketController extends Controller
{
    #[OA\Get(
        path: '/api/v1/bookings/{bookingId}/tickets',
        summary: 'List digital QR tickets for a CONFIRMED booking',
        tags: ['Tickets'],
        responses: [
            new OA\Response(response: 200, description: 'Issued tickets'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Booking not found'),
            new OA\Response(response: 409, description: 'Booking not confirmed'),
        ]
    )]
    public function byBooking(string $bookingId): JsonResponse
    {
        /** @var Booking $booking */
        $booking = Booking::query()->with('tickets')->findOrFail($bookingId);

        if ($booking->status !== BookingStatus::CONFIRMED) {
            throw new DomainException(
                message: "Tickets are only available for CONFIRMED bookings (current status: {$booking->status->value}).",
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/booking-not-confirmed',
                title: 'Booking Not Confirmed',
            );
        }

        return response()->json([
            'booking_id' => $booking->id,
            'tickets' => TicketResource::collection($booking->tickets)->resolve(),
        ]);
    }

    #[OA\Get(
        path: '/api/v1/tickets/{ticketCode}',
        summary: 'Get details and QR code of a digital ticket by code',
        tags: ['Tickets'],
        responses: [
            new OA\Response(response: 200, description: 'Ticket details'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Ticket not found'),
        ]
    )]
    public function show(string $ticketCode): JsonResponse
    {
        $ticket = Ticket::query()->where('ticket_code', $ticketCode)->firstOrFail();

        return TicketResource::make($ticket)->response();
    }
}
