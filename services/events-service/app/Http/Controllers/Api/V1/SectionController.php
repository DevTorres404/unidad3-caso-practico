<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpsertSectionRequest;
use App\Http\Resources\SectionResource;
use App\Services\EventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

class SectionController extends Controller
{
    public function __construct(private readonly EventService $eventService) {}

    #[OA\Get(
        path: '/api/v1/events/{eventId}/sections',
        summary: 'List sections for an event',
        tags: ['Sections'],
        responses: [
            new OA\Response(response: 200, description: 'List of sections'),
            new OA\Response(response: 404, description: 'Event not found'),
        ]
    )]
    public function index(string $eventId): JsonResponse
    {
        $sections = $this->eventService->listSections($eventId);

        return SectionResource::collection($sections)->response();
    }

    #[OA\Post(
        path: '/api/v1/events/{eventId}/sections',
        summary: 'Create a section for an event',
        tags: ['Sections'],
        responses: [
            new OA\Response(response: 201, description: 'Section created'),
            new OA\Response(response: 404, description: 'Event not found'),
            new OA\Response(response: 409, description: 'Duplicate section or immutable event'),
            new OA\Response(response: 422, description: 'Validation error'),
        ]
    )]
    public function store(UpsertSectionRequest $request, string $eventId): JsonResponse
    {
        $section = $this->eventService->createSection(
            eventId: $eventId,
            dto: $request->toDto(),
            correlationId: $request->attributes->get('correlation_id'),
        );

        return SectionResource::make($section)
            ->response()
            ->setStatusCode(201);
    }

    #[OA\Put(
        path: '/api/v1/events/{eventId}/sections/{sectionId}',
        summary: 'Update a section (DRAFT events only)',
        tags: ['Sections'],
        responses: [
            new OA\Response(response: 200, description: 'Section updated'),
            new OA\Response(response: 404, description: 'Event or section not found'),
            new OA\Response(response: 409, description: 'Event already published'),
        ]
    )]
    public function update(UpsertSectionRequest $request, string $eventId, string $sectionId): JsonResponse
    {
        $section = $this->eventService->updateSection($eventId, $sectionId, $request->toDto());

        return SectionResource::make($section)->response();
    }

    #[OA\Delete(
        path: '/api/v1/events/{eventId}/sections/{sectionId}',
        summary: 'Delete a section (DRAFT events only)',
        tags: ['Sections'],
        responses: [
            new OA\Response(response: 204, description: 'Section deleted'),
            new OA\Response(response: 404, description: 'Event or section not found'),
            new OA\Response(response: 409, description: 'Event already published'),
        ]
    )]
    public function destroy(string $eventId, string $sectionId): Response
    {
        $this->eventService->deleteSection($eventId, $sectionId);

        return response()->noContent();
    }
}
