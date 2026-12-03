<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateBookingRequest;
use App\Http\Resources\BookingResource;
use App\Services\BookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

#[OA\Info(
    version: '1.0.0',
    title: 'Bookings & Tickets Service API',
    description: 'Temporary seat reservations with TTL, expiration, and digital QR ticket issuance'
)]
#[OA\Server(url: 'http://localhost:8003', description: 'Direct bookings-service')]
#[OA\Server(url: 'http://localhost:8000', description: 'API Gateway')]
class BookingController extends Controller
{
    public function __construct(private readonly BookingService $bookingService) {}

    #[OA\Post(
        path: '/api/v1/bookings',
        summary: 'Create a temporary seat reservation (requires Idempotency-Key)',
        tags: ['Bookings'],
        responses: [
            new OA\Response(response: 201, description: 'Booking created'),
            new OA\Response(response: 200, description: 'Idempotent replay'),
            new OA\Response(response: 400, description: 'Missing or invalid Idempotency-Key'),
            new OA\Response(response: 409, description: 'Seat conflict or idempotency payload mismatch'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function store(CreateBookingRequest $request): JsonResponse
    {
        $booking = $this->bookingService->createBooking(
            dto: $request->toDto(),
            correlationId: $request->attributes->get('correlation_id'),
        );

        return BookingResource::make($booking)
            ->response()
            ->setStatusCode(201);
    }

    #[OA\Get(
        path: '/api/v1/bookings/{bookingId}',
        summary: 'Get booking details',
        tags: ['Bookings'],
        responses: [
            new OA\Response(response: 200, description: 'Booking details'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
        ]
    )]
    public function show(string $bookingId): JsonResponse
    {
        $booking = $this->bookingService->getBooking($bookingId);

        return BookingResource::make($booking)->response();
    }

    #[OA\Get(
        path: '/api/v1/users/{userId}/bookings',
        summary: 'List bookings for a user',
        tags: ['Bookings'],
        responses: [
            new OA\Response(response: 200, description: 'User bookings'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
        ]
    )]
    public function userBookings(string $userId): JsonResponse
    {
        $bookings = $this->bookingService->listUserBookings($userId);

        return BookingResource::collection($bookings)->response();
    }

    #[OA\Post(
        path: '/api/v1/bookings/{bookingId}/cancel',
        summary: 'Manually cancel a PENDING booking',
        tags: ['Bookings'],
        responses: [
            new OA\Response(response: 200, description: 'Booking cancelled'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Not found'),
            new OA\Response(response: 409, description: 'Booking not PENDING'),
        ]
    )]
    public function cancel(Request $request, string $bookingId): JsonResponse
    {
        $booking = $this->bookingService->cancelBookingManually(
            bookingId: $bookingId,
            correlationId: $request->attributes->get('correlation_id'),
        );

        return BookingResource::make($booking)->response();
    }
}
