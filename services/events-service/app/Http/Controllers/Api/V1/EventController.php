<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateEventRequest;
use App\Http\Requests\UpdateEventRequest;
use App\Http\Resources\EventResource;
use App\Services\EventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

#[OA\Info(
    version: '1.0.0',
    title: 'Events Service API',
    description: 'Event catalog, organizers, and section capacity management'
)]
#[OA\Server(url: 'http://localhost:8001', description: 'Direct events-service')]
#[OA\Server(url: 'http://localhost:8000', description: 'API Gateway')]
class EventController extends Controller
{
    public function __construct(private readonly EventService $eventService) {}

    #[OA\Get(
        path: '/api/v1/events',
        summary: 'List published events',
        tags: ['Events'],
        responses: [new OA\Response(response: 200, description: 'Paginated published events')]
    )]
    public function index(Request $request): JsonResponse
    {
        $result = $this->eventService->listPublishedEvents($request->only([
            'category', 'from', 'to', 'q', 'page', 'per_page',
        ]));

        return response()->json($result);
    }

    #[OA\Post(
        path: '/api/v1/events',
        summary: 'Create a draft event',
        tags: ['Events'],
        responses: [
            new OA\Response(response: 201, description: 'Event created'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function store(CreateEventRequest $request): JsonResponse
    {
        $event = $this->eventService->createEvent($request->toDto());

        return EventResource::make($event)
            ->response()
            ->setStatusCode(201);
    }

    #[OA\Get(
        path: '/api/v1/events/{eventId}',
        summary: 'Get event details with sections',
        tags: ['Events'],
        responses: [
            new OA\Response(response: 200, description: 'Event details'),
            new OA\Response(response: 404, description: 'Event not found'),
        ]
    )]
    public function show(string $eventId): JsonResponse
    {
        $event = $this->eventService->getEvent($eventId);

        return EventResource::make($event)->response();
    }

    #[OA\Put(
        path: '/api/v1/events/{eventId}',
        summary: 'Update event metadata or publish/cancel',
        tags: ['Events'],
        responses: [
            new OA\Response(response: 200, description: 'Event updated'),
            new OA\Response(response: 404, description: 'Event not found'),
            new OA\Response(response: 409, description: 'Invalid state transition'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function update(UpdateEventRequest $request, string $eventId): JsonResponse
    {
        $event = $this->eventService->updateEvent(
            eventId: $eventId,
            dto: $request->toDto(),
            correlationId: $request->attributes->get('correlation_id'),
        );

        return EventResource::make($event)->response();
    }

    #[OA\Delete(
        path: '/api/v1/events/{eventId}',
        summary: 'Delete a draft event or cancel a published event',
        tags: ['Events'],
        responses: [
            new OA\Response(response: 200, description: 'Published event cancelled'),
            new OA\Response(response: 204, description: 'Draft event deleted'),
            new OA\Response(response: 404, description: 'Event not found'),
        ]
    )]
    public function destroy(Request $request, string $eventId): JsonResponse|Response
    {
        $result = $this->eventService->deleteOrCancelEvent(
            eventId: $eventId,
            correlationId: $request->attributes->get('correlation_id'),
        );

        if ($result['deleted']) {
            return response()->noContent();
        }

        return EventResource::make($result['event'])->response();
    }
}
