<?php

namespace App\Services;

use App\DTOs\CreateEventDto;
use App\DTOs\UpdateEventDto;
use App\DTOs\UpsertSectionDto;
use App\Enums\EventStatus;
use App\Exceptions\DomainException;
use App\Http\Resources\EventResource;
use App\Models\Event;
use App\Models\OutboxMessage;
use App\Models\Section;
use App\Repositories\EventRepository;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class EventService
{
    private const CACHE_TTL_SECONDS = 60;

    public function __construct(
        private readonly EventRepository $repository,
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listPublishedEvents(array $filters): array
    {
        $tenantId = $this->tenantContext->idOrFail();
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(50, max(1, (int) ($filters['per_page'] ?? 15)));
        $version = (int) Cache::get($this->catalogVersionKey($tenantId), 1);

        $cacheKey = sprintf(
            'events:tenant:%s:catalog:v%d:%s',
            $tenantId,
            $version,
            sha1(json_encode([
                'category' => $filters['category'] ?? null,
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
                'q' => $filters['q'] ?? null,
                'page' => $page,
                'per_page' => $perPage,
            ], JSON_THROW_ON_ERROR)),
        );

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($filters, $perPage): array {
            $paginator = $this->repository->paginatePublished($filters, $perPage);

            return [
                'data' => EventResource::collection($paginator->items())->resolve(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                ],
            ];
        });
    }

    public function getEvent(string $eventId): Event
    {
        return $this->repository->findOrFailWithRelations($eventId);
    }

    public function createEvent(CreateEventDto $dto): Event
    {
        $event = $this->repository->createEvent([
            'organizer_id' => $dto->organizerId,
            'title' => $dto->title,
            'description' => $dto->description,
            'image_url' => $dto->imageUrl,
            'category' => $dto->category->value,
            'venue_name' => $dto->venueName,
            'venue_address' => $dto->venueAddress,
            'starts_at' => Carbon::parse($dto->startsAt)->utc(),
            'ends_at' => Carbon::parse($dto->endsAt)->utc(),
            'status' => EventStatus::DRAFT->value,
        ]);

        $this->invalidateCatalogCache();

        return $event;
    }

    public function updateEvent(string $eventId, UpdateEventDto $dto, ?string $correlationId = null): Event
    {
        $event = $this->repository->findOrFailWithRelations($eventId);
        $previousStatus = $event->status;

        $startsAt = $dto->startsAt ? Carbon::parse($dto->startsAt)->utc() : $event->starts_at;
        $endsAt = $dto->endsAt ? Carbon::parse($dto->endsAt)->utc() : $event->ends_at;

        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            throw new DomainException(
                message: 'The ends_at timestamp must be strictly after starts_at.',
                statusCode: 422,
                errorType: 'https://ticketing.local/errors/invalid-event-dates',
                title: 'Invalid Event Dates',
                errors: ['ends_at' => ['The ends_at field must be a date after starts_at.']],
            );
        }

        $nextStatus = $dto->status ?? $previousStatus;

        if (! $previousStatus->canTransitionTo($nextStatus)) {
            throw new DomainException(
                message: "Cannot transition event from {$previousStatus->value} to {$nextStatus->value}.",
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/invalid-status-transition',
                title: 'Invalid Event Status Transition',
            );
        }

        if ($nextStatus === EventStatus::PUBLISHED && $event->sections->isEmpty()) {
            throw new DomainException(
                message: 'An event must have at least one section before being published.',
                statusCode: 422,
                errorType: 'https://ticketing.local/errors/event-missing-sections',
                title: 'Event Cannot Be Published Without Sections',
            );
        }

        $attributes = array_filter([
            'title' => $dto->title,
            'category' => $dto->category?->value,
            'venue_name' => $dto->venueName,
            'venue_address' => $dto->venueAddress,
            'starts_at' => $dto->startsAt ? $startsAt : null,
            'ends_at' => $dto->endsAt ? $endsAt : null,
            'status' => $nextStatus->value,
        ], static fn ($value) => $value !== null);

        if ($dto->description !== null) {
            $attributes['description'] = $dto->description;
        }
        if ($dto->imageUrl !== null) {
            $attributes['image_url'] = $dto->imageUrl;
        }

        $shouldDispatchOutbox = false;

        $updated = DB::transaction(function () use ($event, $attributes, $previousStatus, $nextStatus, $correlationId, &$shouldDispatchOutbox): Event {
            $updatedEvent = $this->repository->updateEvent($event, $attributes);

            if ($previousStatus !== EventStatus::PUBLISHED && $nextStatus === EventStatus::PUBLISHED) {
                $this->recordSeatsInitializedOutbox($updatedEvent, $updatedEvent->sections, $correlationId);
                $shouldDispatchOutbox = true;
            } elseif ($previousStatus !== EventStatus::CANCELLED && $nextStatus === EventStatus::CANCELLED) {
                $this->recordEventCancelledOutbox($updatedEvent, 'Cancelled via update', $correlationId);
                $shouldDispatchOutbox = true;
            }

            return $updatedEvent;
        });

        $this->invalidateCatalogCache();
        if ($shouldDispatchOutbox) {
            $this->dispatchOutboxEagerly();
        }

        return $updated;
    }

    /**
     * Logical delete for DRAFT (204, status=CANCELLED, no outbox event) or cancel for PUBLISHED (200, status=CANCELLED + outbox event).
     *
     * @return array{deleted: bool, event: ?Event}
     */
    public function deleteOrCancelEvent(string $eventId, ?string $correlationId = null): array
    {
        $event = $this->repository->findOrFailWithRelations($eventId);

        if ($event->status === EventStatus::DRAFT) {
            DB::transaction(fn () => $this->repository->updateEvent($event, [
                'status' => EventStatus::CANCELLED->value,
            ]));
            $this->invalidateCatalogCache();

            return ['deleted' => true, 'event' => null];
        }

        if ($event->status === EventStatus::COMPLETED) {
            throw new DomainException(
                message: 'Completed events cannot be deleted or cancelled.',
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/invalid-status-transition',
                title: 'Event Already Completed',
            );
        }

        if ($event->status !== EventStatus::CANCELLED) {
            $event = DB::transaction(function () use ($event, $correlationId): Event {
                $cancelledEvent = $this->repository->updateEvent($event, [
                    'status' => EventStatus::CANCELLED->value,
                ]);
                $this->recordEventCancelledOutbox($cancelledEvent, 'Cancelled by organizer', $correlationId);

                return $cancelledEvent;
            });

            $this->invalidateCatalogCache();
            $this->dispatchOutboxEagerly();
        }

        return ['deleted' => false, 'event' => $event];
    }

    /**
     * Transition PUBLISHED events whose ends_at < NOW() to COMPLETED without emitting seat events (REQ-EVT-09).
     */
    public function completePastEvents(): int
    {
        $tenantId = $this->tenantContext->idOrFail();

        $updatedCount = Event::query()
            ->where('tenant_id', $tenantId)
            ->where('status', EventStatus::PUBLISHED->value)
            ->where('ends_at', '<', now()->utc())
            ->update([
                'status' => EventStatus::COMPLETED->value,
                'updated_at' => now()->utc(),
            ]);

        if ($updatedCount > 0) {
            $this->invalidateCatalogCache($tenantId);
        }

        return $updatedCount;
    }

    /**
     * @return Collection<int, Section>
     */
    public function listSections(string $eventId): Collection
    {
        $event = $this->repository->findOrFailWithRelations($eventId);

        return $this->repository->listSections($event);
    }

    public function createSection(string $eventId, UpsertSectionDto $dto, ?string $correlationId = null): Section
    {
        $event = $this->repository->findOrFailWithRelations($eventId);

        if (in_array($event->status, [EventStatus::CANCELLED, EventStatus::COMPLETED], true)) {
            throw new DomainException(
                message: 'Cannot add sections to a cancelled or completed event.',
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/event-immutable',
                title: 'Event Cannot Be Modified',
            );
        }

        if ($this->repository->sectionNameExists($event, $dto->name)) {
            throw new DomainException(
                message: "A section named '{$dto->name}' already exists for this event.",
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/duplicate-section',
                title: 'Duplicate Section Name',
            );
        }

        $section = DB::transaction(function () use ($event, $dto, $correlationId): Section {
            $created = $this->repository->createSection($event, [
                'name' => $dto->name,
                'category' => $dto->category->value,
                'price_cents' => $dto->priceCents,
                'currency' => $dto->currency,
                'rows_count' => $dto->rowsCount,
                'seats_per_row' => $dto->seatsPerRow,
            ]);

            if ($event->status === EventStatus::PUBLISHED) {
                $this->recordSeatsInitializedOutbox($event, new Collection([$created]), $correlationId);
            }

            return $created;
        });

        $this->invalidateCatalogCache();

        return $section;
    }

    public function updateSection(string $eventId, string $sectionId, UpsertSectionDto $dto): Section
    {
        $event = $this->repository->findOrFailWithRelations($eventId);

        if ($event->status !== EventStatus::DRAFT) {
            throw new DomainException(
                message: 'Sections can only be modified while the event is in DRAFT status.',
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/event-published-immutable-sections',
                title: 'Cannot Modify Sections Of Published Event',
            );
        }

        $section = $this->repository->findSectionOrFail($event, $sectionId);

        if ($this->repository->sectionNameExists($event, $dto->name, $section->id)) {
            throw new DomainException(
                message: "A section named '{$dto->name}' already exists for this event.",
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/duplicate-section',
                title: 'Duplicate Section Name',
            );
        }

        $updated = $this->repository->updateSection($section, [
            'name' => $dto->name,
            'category' => $dto->category->value,
            'price_cents' => $dto->priceCents,
            'currency' => $dto->currency,
            'rows_count' => $dto->rowsCount,
            'seats_per_row' => $dto->seatsPerRow,
        ]);

        $this->invalidateCatalogCache();

        return $updated;
    }

    public function deleteSection(string $eventId, string $sectionId): void
    {
        $event = $this->repository->findOrFailWithRelations($eventId);

        if ($event->status !== EventStatus::DRAFT) {
            throw new DomainException(
                message: 'Sections can only be deleted while the event is in DRAFT status.',
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/event-published-immutable-sections',
                title: 'Cannot Delete Sections Of Published Event',
            );
        }

        $section = $this->repository->findSectionOrFail($event, $sectionId);
        $this->repository->deleteSection($section);
        $this->invalidateCatalogCache();
    }

    /**
     * @param  Collection<int, Section>  $sections
     */
    public function recordSeatsInitializedOutbox(Event $event, Collection $sections, ?string $correlationId = null): OutboxMessage
    {
        $tenantId = $event->tenant_id ?: $this->tenantContext->idOrFail();

        return OutboxMessage::query()->create([
            'tenant_id' => $tenantId,
            'message_id' => (string) Str::uuid(),
            'event_type' => 'event.seats.initialized',
            'routing_key' => 'event.seats.initialized',
            'correlation_id' => $correlationId ?: (string) Str::uuid(),
            'payload' => [
                'event_id' => $event->id,
                'sections' => $sections->map(fn (Section $section): array => [
                    'section_id' => $section->id,
                    'name' => $section->name,
                    'category' => $section->category->value,
                    'price_cents' => $section->price_cents,
                    'rows_count' => $section->rows_count,
                    'seats_per_row' => $section->seats_per_row,
                ])->values()->all(),
            ],
            'created_at' => now()->utc(),
            'published_at' => null,
            'attempts' => 0,
        ]);
    }

    private function recordEventCancelledOutbox(Event $event, string $reason, ?string $correlationId = null): OutboxMessage
    {
        $tenantId = $event->tenant_id ?: $this->tenantContext->idOrFail();

        return OutboxMessage::query()->create([
            'tenant_id' => $tenantId,
            'message_id' => (string) Str::uuid(),
            'event_type' => 'event.cancelled',
            'routing_key' => 'event.cancelled',
            'correlation_id' => $correlationId ?: (string) Str::uuid(),
            'payload' => [
                'event_id' => $event->id,
                'reason' => $reason,
            ],
            'created_at' => now()->utc(),
            'published_at' => null,
            'attempts' => 0,
        ]);
    }

    private function dispatchOutboxEagerly(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        try {
            app(OutboxRelayService::class)->dispatchPending(10);
        } catch (Throwable $e) {
            Log::warning('Eager outbox dispatch failed; scheduler will retry', ['error' => $e->getMessage()]);
        }
    }

    private function catalogVersionKey(string $tenantId): string
    {
        return "events:tenant:{$tenantId}:catalog:version";
    }

    private function invalidateCatalogCache(?string $tenantId = null): void
    {
        $resolvedTenantId = $tenantId ?? $this->tenantContext->idOrFail();
        $versionKey = $this->catalogVersionKey($resolvedTenantId);

        if (! Cache::has($versionKey)) {
            Cache::put($versionKey, 2);

            return;
        }

        Cache::increment($versionKey);
    }
}
