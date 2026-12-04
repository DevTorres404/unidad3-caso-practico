<?php

namespace App\Services;

use App\Concurrency\RedisSeatLockManager;
use App\DTOs\ConfirmSeatsDto;
use App\DTOs\ReleaseSeatsDto;
use App\DTOs\ReserveSeatsDto;
use App\Enums\SeatStatus;
use App\Exceptions\DomainException;
use App\Models\Seat;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SeatAvailabilityService
{
    public function __construct(
        private readonly RedisSeatLockManager $lockManager,
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * @return Collection<int, Seat>
     */
    public function listSeats(string $eventId, ?string $status = null, ?string $sectionId = null): Collection
    {
        $tenantId = $this->tenantContext->idOrFail();

        $exists = Seat::query()
            ->where('tenant_id', $tenantId)
            ->where('event_id', $eventId)
            ->exists();
        if (! $exists) {
            throw new DomainException(
                message: 'No seat inventory found for this event.',
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/event-seats-not-found',
                title: 'Event Seats Not Found',
            );
        }

        return Seat::query()
            ->where('tenant_id', $tenantId)
            ->where('event_id', $eventId)
            ->when($status, fn ($q) => $q->where('status', strtoupper($status)))
            ->when($sectionId, fn ($q) => $q->where('section_id', $sectionId))
            ->orderBy('section_name')
            ->orderBy('row_label')
            ->orderBy('seat_number')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    public function getSummary(string $eventId): array
    {
        $tenantId = $this->tenantContext->idOrFail();

        $rows = Seat::query()
            ->selectRaw("
                section_id,
                section_name,
                section_category,
                price_cents,
                COUNT(*) AS total,
                SUM(CASE WHEN status = 'AVAILABLE' THEN 1 ELSE 0 END) AS available,
                SUM(CASE WHEN status = 'RESERVED' THEN 1 ELSE 0 END) AS reserved,
                SUM(CASE WHEN status = 'SOLD' THEN 1 ELSE 0 END) AS sold,
                MAX(CASE WHEN event_cancelled THEN 1 ELSE 0 END) AS event_cancelled
            ")
            ->where('tenant_id', $tenantId)
            ->where('event_id', $eventId)
            ->groupBy('section_id', 'section_name', 'section_category', 'price_cents')
            ->orderByDesc('price_cents')
            ->get();

        if ($rows->isEmpty()) {
            throw new DomainException(
                message: 'No seat inventory found for this event.',
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/event-seats-not-found',
                title: 'Event Seats Not Found',
            );
        }

        return [
            'tenant_id' => $tenantId,
            'event_id' => $eventId,
            'event_cancelled' => (bool) $rows->contains(fn ($row) => (bool) $row->event_cancelled),
            'totals' => [
                'total' => (int) $rows->sum('total'),
                'available' => (int) $rows->sum('available'),
                'reserved' => (int) $rows->sum('reserved'),
                'sold' => (int) $rows->sum('sold'),
            ],
            'sections' => $rows->map(fn ($row): array => [
                'section_id' => $row->section_id,
                'section_name' => $row->section_name,
                'section_category' => $row->section_category,
                'price_cents' => (int) $row->price_cents,
                'total' => (int) $row->total,
                'available' => (int) $row->available,
                'reserved' => (int) $row->reserved,
                'sold' => (int) $row->sold,
            ])->values()->all(),
        ];
    }

    /**
     * Atomic all-or-nothing seat reservation with Redis lock + ordered SELECT FOR UPDATE + conditional expired claim.
     *
     * @return Collection<int, Seat>
     */
    public function reserve(ReserveSeatsDto $dto, ?string $correlationId = null): Collection
    {
        $tenantId = $this->tenantContext->idOrFail();
        $sortedSeatIds = $dto->seatIds;
        sort($sortedSeatIds, SORT_STRING);

        $lock = $this->lockManager->acquire($tenantId, $sortedSeatIds);
        if (! $lock['acquired']) {
            Log::info('Seat contention detected at Redis distributed lock', [
                'tenant_id' => $tenantId,
                'seat_id' => $lock['conflicted_seat_id'],
                'booking_id' => $dto->bookingId,
                'correlation_id' => $correlationId,
            ]);

            throw new DomainException(
                message: 'One or more requested seats are currently being reserved.',
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/seat-conflict',
                title: 'Seat Already Reserved',
                errors: ['unavailable_seat_ids' => [$lock['conflicted_seat_id']]],
            );
        }

        try {
            return $this->runWithLockTimeout(function () use ($dto, $sortedSeatIds, $tenantId, $correlationId): Collection {
                $now = now()->utc();
                $expiresAt = Carbon::parse($dto->expiresAt)->utc();

                /** @var Collection<int, Seat> $seats */
                $seats = Seat::query()
                    ->where('tenant_id', $tenantId)
                    ->where('event_id', $dto->eventId)
                    ->whereIn('id', $sortedSeatIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($seats->count() !== count($sortedSeatIds)) {
                    throw new DomainException(
                        message: 'One or more requested seats were not found for this event.',
                        statusCode: 404,
                        errorType: 'https://ticketing.local/errors/seat-not-found',
                        title: 'Seat Not Found',
                    );
                }

                if ($seats->contains(fn (Seat $seat) => $seat->event_cancelled)) {
                    throw new DomainException(
                        message: 'Cannot reserve seats for a cancelled event.',
                        statusCode: 409,
                        errorType: 'https://ticketing.local/errors/event-cancelled',
                        title: 'Event Cancelled',
                    );
                }

                $unavailableSeatIds = [];
                $expiredClaimTargets = [];

                foreach ($seats as $seat) {
                    if ($seat->status === SeatStatus::AVAILABLE) {
                        continue;
                    }

                    if ($seat->status === SeatStatus::RESERVED && $seat->current_booking_id === $dto->bookingId) {
                        continue;
                    }

                    if (
                        $seat->status === SeatStatus::RESERVED
                        && $seat->current_booking_id !== null
                        && $seat->reserved_until !== null
                        && $seat->reserved_until->lessThan($now)
                    ) {
                        $expiredClaimTargets[$seat->id] = $seat->current_booking_id;

                        continue;
                    }

                    $unavailableSeatIds[] = $seat->id;
                }

                if ($unavailableSeatIds !== []) {
                    Log::info('Seat contention conflict in PostgreSQL', [
                        'booking_id' => $dto->bookingId,
                        'unavailable_seat_ids' => $unavailableSeatIds,
                        'correlation_id' => $correlationId,
                    ]);

                    throw new DomainException(
                        message: 'One or more requested seats are no longer available.',
                        statusCode: 409,
                        errorType: 'https://ticketing.local/errors/seat-conflict',
                        title: 'Seat Already Reserved',
                        errors: ['unavailable_seat_ids' => $unavailableSeatIds],
                    );
                }

                foreach ($seats as $seat) {
                    if ($seat->status === SeatStatus::RESERVED && $seat->current_booking_id === $dto->bookingId) {
                        continue;
                    }

                    if (isset($expiredClaimTargets[$seat->id])) {
                        $expectedExpiredBookingId = $expiredClaimTargets[$seat->id];
                        $affected = Seat::query()
                            ->where('tenant_id', $tenantId)
                            ->where('id', $seat->id)
                            ->where('status', SeatStatus::RESERVED->value)
                            ->where('current_booking_id', $expectedExpiredBookingId)
                            ->where('reserved_until', '<', $now)
                            ->update([
                                'status' => SeatStatus::RESERVED->value,
                                'current_booking_id' => $dto->bookingId,
                                'reserved_by_user_id' => $dto->userId,
                                'reserved_until' => $expiresAt,
                                'updated_at' => $now,
                            ]);

                        if ($affected !== 1) {
                            throw new DomainException(
                                message: 'Expired seat could not be claimed because its state changed.',
                                statusCode: 409,
                                errorType: 'https://ticketing.local/errors/seat-conflict',
                                title: 'Seat Already Reserved',
                                errors: ['unavailable_seat_ids' => [$seat->id]],
                            );
                        }
                    } else {
                        $seat->status = SeatStatus::RESERVED;
                        $seat->current_booking_id = $dto->bookingId;
                        $seat->reserved_by_user_id = $dto->userId;
                        $seat->reserved_until = $expiresAt;
                        $seat->save();
                    }
                }

                return Seat::query()
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $sortedSeatIds)
                    ->orderBy('id')
                    ->get();
            }, $correlationId);
        } finally {
            $this->lockManager->release($lock['tokens']);
        }
    }

    /**
     * Confirm reserved seats (RESERVED -> SOLD). Idempotent for same booking_id; 409 on owner mismatch.
     *
     * @return Collection<int, Seat>
     */
    public function confirm(ConfirmSeatsDto $dto, ?string $correlationId = null): Collection
    {
        $tenantId = $this->tenantContext->idOrFail();
        $sortedSeatIds = $dto->seatIds;
        sort($sortedSeatIds, SORT_STRING);

        return $this->runWithLockTimeout(function () use ($dto, $sortedSeatIds, $tenantId): Collection {
            /** @var Collection<int, Seat> $seats */
            $seats = Seat::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $sortedSeatIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($seats->count() !== count($sortedSeatIds)) {
                throw new DomainException(
                    message: 'One or more seats to confirm were not found.',
                    statusCode: 404,
                    errorType: 'https://ticketing.local/errors/seat-not-found',
                    title: 'Seat Not Found',
                );
            }

            $mismatchedIds = [];
            foreach ($seats as $seat) {
                $isOwnReserved = $seat->status === SeatStatus::RESERVED && $seat->current_booking_id === $dto->bookingId;
                $isOwnSold = $seat->status === SeatStatus::SOLD && $seat->current_booking_id === $dto->bookingId;

                if (! $isOwnReserved && ! $isOwnSold) {
                    $mismatchedIds[] = $seat->id;
                }
            }

            if ($mismatchedIds !== []) {
                throw new DomainException(
                    message: 'Cannot confirm seats because booking ownership does not match.',
                    statusCode: 409,
                    errorType: 'https://ticketing.local/errors/seat-ownership-mismatch',
                    title: 'Seat Ownership Mismatch',
                    errors: ['mismatched_seat_ids' => $mismatchedIds],
                );
            }

            foreach ($seats as $seat) {
                if ($seat->status === SeatStatus::RESERVED) {
                    $seat->status = SeatStatus::SOLD;
                    $seat->reserved_until = null;
                    $seat->save();
                }
            }

            return $seats;
        }, $correlationId);
    }

    /**
     * Release reserved seats (RESERVED -> AVAILABLE). Idempotent for AVAILABLE; 409 on owner mismatch.
     *
     * @return Collection<int, Seat>
     */
    public function release(ReleaseSeatsDto $dto, ?string $correlationId = null): Collection
    {
        $tenantId = $this->tenantContext->idOrFail();
        $sortedSeatIds = $dto->seatIds;
        sort($sortedSeatIds, SORT_STRING);

        return $this->runWithLockTimeout(function () use ($dto, $sortedSeatIds, $tenantId): Collection {
            /** @var Collection<int, Seat> $seats */
            $seats = Seat::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $sortedSeatIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($seats->count() !== count($sortedSeatIds)) {
                throw new DomainException(
                    message: 'One or more seats to release were not found.',
                    statusCode: 404,
                    errorType: 'https://ticketing.local/errors/seat-not-found',
                    title: 'Seat Not Found',
                );
            }

            $mismatchedIds = [];
            foreach ($seats as $seat) {
                if ($seat->status === SeatStatus::AVAILABLE) {
                    continue;
                }

                if ($seat->status === SeatStatus::RESERVED && $seat->current_booking_id === $dto->bookingId) {
                    continue;
                }

                $mismatchedIds[] = $seat->id;
            }

            if ($mismatchedIds !== []) {
                throw new DomainException(
                    message: 'Cannot release seats owned by a different booking or already sold.',
                    statusCode: 409,
                    errorType: 'https://ticketing.local/errors/seat-ownership-mismatch',
                    title: 'Seat Ownership Mismatch',
                    errors: ['mismatched_seat_ids' => $mismatchedIds],
                );
            }

            foreach ($seats as $seat) {
                if ($seat->status === SeatStatus::RESERVED) {
                    $seat->status = SeatStatus::AVAILABLE;
                    $seat->current_booking_id = null;
                    $seat->reserved_by_user_id = null;
                    $seat->reserved_until = null;
                    $seat->save();
                }
            }

            return $seats;
        }, $correlationId);
    }

    /**
     * Idempotently materialize seats from event.seats.initialized payload.
     *
     * @param  list<array<string, mixed>>  $sections
     */
    public function initializeSeatsFromEvent(string $eventId, array $sections): int
    {
        $tenantId = $this->tenantContext->idOrFail();
        $now = now()->utc();
        $rowsToInsert = [];

        foreach ($sections as $section) {
            $rowsCount = (int) ($section['rows_count'] ?? 0);
            $seatsPerRow = (int) ($section['seats_per_row'] ?? 0);

            for ($r = 0; $r < $rowsCount; $r++) {
                $rowLabel = $this->rowIndexToLabel($r);

                for ($num = 1; $num <= $seatsPerRow; $num++) {
                    $rowsToInsert[] = [
                        'id' => (string) Str::uuid(),
                        'tenant_id' => $tenantId,
                        'event_id' => $eventId,
                        'section_id' => (string) $section['section_id'],
                        'section_name' => (string) $section['name'],
                        'section_category' => (string) $section['category'],
                        'price_cents' => (int) $section['price_cents'],
                        'row_label' => $rowLabel,
                        'seat_number' => $num,
                        'status' => SeatStatus::AVAILABLE->value,
                        'current_booking_id' => null,
                        'reserved_by_user_id' => null,
                        'reserved_until' => null,
                        'event_cancelled' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
        }

        if ($rowsToInsert === []) {
            return 0;
        }

        $inserted = 0;
        foreach (array_chunk($rowsToInsert, 200) as $chunk) {
            $inserted += DB::table('seats')->insertOrIgnore($chunk);
        }

        return $inserted;
    }

    /**
     * Mark event as cancelled: blocks future reservations without releasing RESERVED or altering SOLD (REQ-AVL-08).
     */
    public function markEventCancelled(string $eventId): int
    {
        $tenantId = $this->tenantContext->idOrFail();

        return Seat::query()
            ->where('tenant_id', $tenantId)
            ->where('event_id', $eventId)
            ->update([
                'event_cancelled' => true,
                'updated_at' => now()->utc(),
            ]);
    }

    /**
     * Release RESERVED seats for a booking from async event (booking.cancelled / booking.expired).
     * Never modifies SOLD seats or seats belonging to another booking.
     *
     * @param  list<string>  $seatIds
     */
    public function releaseReservedForBookingAsync(string $bookingId, array $seatIds): int
    {
        if ($seatIds === []) {
            return 0;
        }

        $tenantId = $this->tenantContext->idOrFail();

        return Seat::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $seatIds)
            ->where('status', SeatStatus::RESERVED->value)
            ->where('current_booking_id', $bookingId)
            ->update([
                'status' => SeatStatus::AVAILABLE->value,
                'current_booking_id' => null,
                'reserved_by_user_id' => null,
                'reserved_until' => null,
                'updated_at' => now()->utc(),
            ]);
    }

    /**
     * Idempotent async backup confirmation (booking.confirmed).
     *
     * @param  list<string>  $seatIds
     */
    public function confirmReservedForBookingAsync(string $bookingId, array $seatIds): int
    {
        if ($seatIds === []) {
            return 0;
        }

        $tenantId = $this->tenantContext->idOrFail();

        return Seat::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $seatIds)
            ->where('status', SeatStatus::RESERVED->value)
            ->where('current_booking_id', $bookingId)
            ->update([
                'status' => SeatStatus::SOLD->value,
                'reserved_until' => null,
                'updated_at' => now()->utc(),
            ]);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function runWithLockTimeout(callable $callback, ?string $correlationId = null): mixed
    {
        $tenantId = $this->tenantContext->idOrFail();

        try {
            return DB::transaction(function () use ($callback, $tenantId) {
                if (DB::connection()->getDriverName() === 'pgsql') {
                    DB::select("SELECT set_config('app.current_tenant_id', ?, true)", [$tenantId]);
                    DB::statement("SET LOCAL lock_timeout = '3s'");
                }

                return $callback();
            });
        } catch (QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            if ($sqlState === '55P03') {
                Log::warning('PostgreSQL lock timeout during seat operation', [
                    'tenant_id' => $tenantId,
                    'sqlstate' => $sqlState,
                    'correlation_id' => $correlationId,
                ]);

                throw new DomainException(
                    message: 'Seat reservation timed out due to high contention. Please retry.',
                    statusCode: 503,
                    errorType: 'https://ticketing.local/errors/lock-timeout',
                    title: 'Service Temporarily Unavailable',
                    headers: ['Retry-After' => '2'],
                );
            }

            throw $e;
        }
    }

    private function rowIndexToLabel(int $index): string
    {
        $label = '';
        $n = $index;
        do {
            $label = chr(65 + ($n % 26)).$label;
            $n = intdiv($n, 26) - 1;
        } while ($n >= 0);

        return $label;
    }
}
