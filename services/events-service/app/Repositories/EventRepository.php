<?php

namespace App\Repositories;

use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\Section;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class EventRepository
{
    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Event>
     */
    public function paginatePublished(array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $query = Event::query()
            ->with(['organizer', 'sections'])
            ->where('status', EventStatus::PUBLISHED->value)
            ->orderBy('starts_at');

        if (! empty($filters['category'])) {
            $query->where('category', strtoupper((string) $filters['category']));
        }

        if (! empty($filters['from'])) {
            $query->where('starts_at', '>=', $filters['from']);
        }

        if (! empty($filters['to'])) {
            $query->where('starts_at', '<=', $filters['to']);
        }

        if (! empty($filters['q'])) {
            $term = '%'.strtolower((string) $filters['q']).'%';
            $query->where(function ($sub) use ($term): void {
                $sub->whereRaw('LOWER(title) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(description) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(venue_name) LIKE ?', [$term]);
            });
        }

        return $query->paginate($perPage);
    }

    public function findOrFailWithRelations(string $eventId): Event
    {
        return Event::query()
            ->with(['organizer', 'sections'])
            ->findOrFail($eventId);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createEvent(array $attributes): Event
    {
        return Event::query()->create($attributes)->load(['organizer', 'sections']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateEvent(Event $event, array $attributes): Event
    {
        $event->fill($attributes);
        $event->save();

        return $event->fresh(['organizer', 'sections']);
    }

    public function deleteEvent(Event $event): void
    {
        $event->delete();
    }

    /**
     * @return Collection<int, Section>
     */
    public function listSections(Event $event): Collection
    {
        return $event->sections()->orderBy('price_cents', 'desc')->get();
    }

    public function findSectionOrFail(Event $event, string $sectionId): Section
    {
        return $event->sections()->where('id', $sectionId)->firstOrFail();
    }

    public function sectionNameExists(Event $event, string $name, ?string $ignoreSectionId = null): bool
    {
        return $event->sections()
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->when($ignoreSectionId, fn ($q) => $q->where('id', '!=', $ignoreSectionId))
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createSection(Event $event, array $attributes): Section
    {
        /** @var Section $section */
        $section = $event->sections()->create($attributes);

        return $section->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateSection(Section $section, array $attributes): Section
    {
        $section->fill($attributes);
        $section->save();

        return $section->fresh();
    }

    public function deleteSection(Section $section): void
    {
        $section->delete();
    }
}
