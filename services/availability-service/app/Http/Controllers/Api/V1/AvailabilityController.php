<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\SeatResource;
use App\Services\SeatAvailabilityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

#[OA\Info(
    version: '1.0.0',
    title: 'Availability Service API',
    description: 'Seat availability queries and atomic seat state transitions'
)]
#[OA\Server(url: 'http://localhost:8002', description: 'Direct availability-service')]
#[OA\Server(url: 'http://localhost:8000', description: 'API Gateway')]
class AvailabilityController extends Controller
{
    public function __construct(private readonly SeatAvailabilityService $availabilityService) {}

    #[OA\Get(
        path: '/api/v1/events/{eventId}/seats',
        summary: 'List seats for an event filterable by status and section_id',
        tags: ['Availability'],
        responses: [
            new OA\Response(response: 200, description: 'Seat list'),
            new OA\Response(response: 404, description: 'Event seats not found'),
        ]
    )]
    public function seats(Request $request, string $eventId): JsonResponse
    {
        $seats = $this->availabilityService->listSeats(
            eventId: $eventId,
            status: $request->query('status'),
            sectionId: $request->query('section_id'),
        );

        return SeatResource::collection($seats)->response();
    }

    #[OA\Get(
        path: '/api/v1/events/{eventId}/availability/summary',
        summary: 'Get aggregated seat availability counts per section',
        tags: ['Availability'],
        responses: [
            new OA\Response(response: 200, description: 'Availability summary'),
            new OA\Response(response: 404, description: 'Event seats not found'),
        ]
    )]
    public function summary(string $eventId): JsonResponse
    {
        return response()->json([
            'data' => $this->availabilityService->getSummary($eventId),
        ]);
    }
}
