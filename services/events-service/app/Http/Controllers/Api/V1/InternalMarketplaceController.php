<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InternalMarketplaceController extends Controller
{
    public function events(Request $request): JsonResponse
    {
        $tenantIds = $this->parseTenantIds($request->query('tenant_ids'));
        $category = $this->normalizeOptionalFilter($request->query('category'));
        $search = $this->normalizeOptionalFilter($request->query('search', $request->query('q')));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(1, (int) $request->query('per_page', 12)));

        // Explicit empty tenant_ids=[] means zero active tenants should match.
        if ($tenantIds !== null && $tenantIds === []) {
            return response()->json([
                'data' => [],
                'meta' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => 0,
                    'last_page' => 1,
                ],
            ]);
        }

        $rows = DB::connection()->getDriverName() === 'pgsql'
            ? $this->queryPublishedEventsPgsql($tenantIds, $category, $search)
            : $this->queryPublishedEventsFallback($tenantIds, $category, $search);

        $total = count($rows);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $slice = array_slice($rows, ($page - 1) * $perPage, $perPage);

        $data = [];
        foreach ($slice as $row) {
            $eventId = (string) $row->id;
            $sections = $this->fetchSectionsForPublishedEvent($eventId);

            $data[] = [
                'id' => $eventId,
                'tenant_id' => (string) $row->tenant_id,
                'organizer_id' => (string) $row->organizer_id,
                'organizer' => [
                    'id' => (string) $row->organizer_id,
                    'tenant_id' => (string) $row->tenant_id,
                    'name' => (string) $row->organizer_name,
                ],
                'title' => (string) $row->title,
                'description' => $row->description !== null ? (string) $row->description : null,
                'image_url' => $row->image_url !== null ? (string) $row->image_url : null,
                'category' => (string) $row->category,
                'venue_name' => (string) $row->venue_name,
                'venue_address' => (string) $row->venue_address,
                'starts_at' => $this->toIso8601($row->starts_at),
                'ends_at' => $this->toIso8601($row->ends_at),
                'status' => (string) $row->status,
                'sections' => $sections,
                'total_capacity' => (int) $row->total_capacity,
                'created_at' => $this->toIso8601($row->created_at),
                'updated_at' => $this->toIso8601($row->updated_at),
            ];
        }

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ]);
    }

    public function eventTenant(string $eventId): JsonResponse
    {
        $row = $this->findEventTenantRow($eventId);

        if ($row === null) {
            throw new DomainException(
                message: 'Event not found.',
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/event-not-found',
                title: 'Event Not Found',
            );
        }

        return response()->json([
            'event_id' => (string) $row->event_id,
            'tenant_id' => (string) $row->tenant_id,
            'status' => (string) $row->status,
        ]);
    }

    public function eventSections(string $eventId): JsonResponse
    {
        $event = $this->findEventTenantRow($eventId);

        if ($event === null || strtoupper((string) $event->status) !== 'PUBLISHED') {
            throw new DomainException(
                message: 'Published event not found.',
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/event-not-found',
                title: 'Event Not Found',
            );
        }

        return response()->json([
            'data' => $this->fetchSectionsForPublishedEvent($eventId),
        ]);
    }

    /**
     * @return list<string>|null
     */
    private function parseTenantIds(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        if (! is_array($raw)) {
            throw new DomainException(
                message: 'The tenant_ids query parameter must be an array of UUIDs.',
                statusCode: 422,
                errorType: 'https://ticketing.local/errors/validation-failed',
                title: 'Validation Failed',
                errors: ['tenant_ids' => ['The tenant_ids field must be an array.']],
            );
        }

        $parsed = [];
        foreach ($raw as $item) {
            if (! is_string($item) || ! Str::isUuid($item)) {
                throw new DomainException(
                    message: 'Each tenant_ids entry must be a valid UUID.',
                    statusCode: 422,
                    errorType: 'https://ticketing.local/errors/validation-failed',
                    title: 'Validation Failed',
                    errors: ['tenant_ids' => ['Each tenant_ids entry must be a valid UUID.']],
                );
            }
            $parsed[] = strtolower($item);
        }

        return array_values(array_unique($parsed));
    }

    private function normalizeOptionalFilter(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  list<string>|null  $tenantIds
     * @return list<object>
     */
    private function queryPublishedEventsPgsql(?array $tenantIds, ?string $category, ?string $search): array
    {
        $pgTenantArray = $tenantIds !== null ? '{'.implode(',', $tenantIds).'}' : null;

        return DB::select(
            'SELECT * FROM public.marketplace_published_events(?::uuid[], ?::text, ?::text)',
            [$pgTenantArray, $category, $search],
        );
    }

    /**
     * @param  list<string>|null  $tenantIds
     * @return list<object>
     */
    private function queryPublishedEventsFallback(?array $tenantIds, ?string $category, ?string $search): array
    {
        $query = DB::table('events AS e')
            ->join('organizers AS o', function ($join): void {
                $join->on('o.tenant_id', '=', 'e.tenant_id')
                    ->on('o.id', '=', 'e.organizer_id');
            })
            ->leftJoin('sections AS s', function ($join): void {
                $join->on('s.tenant_id', '=', 'e.tenant_id')
                    ->on('s.event_id', '=', 'e.id');
            })
            ->selectRaw(
                'e.id, e.tenant_id, e.organizer_id, o.name AS organizer_name, '
                .'e.title, e.description, e.image_url, e.category, e.venue_name, e.venue_address, '
                .'e.starts_at, e.ends_at, e.status, '
                .'COALESCE(SUM(s.rows_count * s.seats_per_row), 0) AS total_capacity, '
                .'e.created_at, e.updated_at'
            )
            ->where('e.status', 'PUBLISHED')
            ->when($tenantIds !== null, fn ($q) => $q->whereIn('e.tenant_id', $tenantIds))
            ->when($category !== null, fn ($q) => $q->whereRaw('LOWER(e.category) = ?', [strtolower($category)]))
            ->when($search !== null, function ($q) use ($search): void {
                $pattern = '%'.strtolower($search).'%';
                $q->where(function ($sub) use ($pattern): void {
                    $sub->whereRaw('LOWER(e.title) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(e.venue_name) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(o.name) LIKE ?', [$pattern]);
                });
            })
            ->groupBy(
                'e.id',
                'e.tenant_id',
                'e.organizer_id',
                'o.name',
                'e.title',
                'e.description',
                'e.image_url',
                'e.category',
                'e.venue_name',
                'e.venue_address',
                'e.starts_at',
                'e.ends_at',
                'e.status',
                'e.created_at',
                'e.updated_at',
            )
            ->orderBy('e.starts_at')
            ->orderBy('e.id');

        return $query->get()->all();
    }

    private function findEventTenantRow(string $eventId): ?object
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $rows = DB::select('SELECT event_id, tenant_id, status FROM public.marketplace_event_tenant(?::uuid)', [
                strtolower($eventId),
            ]);

            return $rows[0] ?? null;
        }

        return DB::table('events')
            ->selectRaw('id AS event_id, tenant_id, status')
            ->where('id', strtolower($eventId))
            ->first();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchSectionsForPublishedEvent(string $eventId): array
    {
        $rows = DB::connection()->getDriverName() === 'pgsql'
            ? DB::select('SELECT * FROM public.marketplace_event_sections(?::uuid)', [strtolower($eventId)])
            : DB::table('sections AS s')
                ->join('events AS e', function ($join): void {
                    $join->on('e.tenant_id', '=', 's.tenant_id')
                        ->on('e.id', '=', 's.event_id');
                })
                ->selectRaw(
                    's.id, s.tenant_id, s.event_id, s.name, s.category, s.price_cents, s.currency, '
                    .'s.rows_count, s.seats_per_row, (s.rows_count * s.seats_per_row) AS capacity, '
                    .'s.created_at, s.updated_at'
                )
                ->where('s.event_id', strtolower($eventId))
                ->where('e.status', 'PUBLISHED')
                ->orderByDesc('s.price_cents')
                ->orderBy('s.name')
                ->get()
                ->all();

        return array_map(fn (object $s): array => [
            'id' => (string) $s->id,
            'tenant_id' => (string) $s->tenant_id,
            'event_id' => (string) $s->event_id,
            'name' => (string) $s->name,
            'category' => (string) $s->category,
            'price_cents' => (int) $s->price_cents,
            'currency' => (string) $s->currency,
            'rows_count' => (int) $s->rows_count,
            'seats_per_row' => (int) $s->seats_per_row,
            'capacity' => (int) $s->capacity,
            'created_at' => $this->toIso8601($s->created_at),
            'updated_at' => $this->toIso8601($s->updated_at),
        ], $rows);
    }

    private function toIso8601(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse((string) $value)->utc()->toIso8601String();
    }
}
