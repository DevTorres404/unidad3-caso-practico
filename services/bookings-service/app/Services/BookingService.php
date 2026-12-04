<?php

namespace App\Services;

use App\Clients\AvailabilityClientInterface;
use App\DTOs\CreateBookingDto;
use App\Enums\BookingStatus;
use App\Enums\CancellationReason;
use App\Enums\TicketStatus;
use App\Exceptions\DomainException;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\CompensationRecord;
use App\Models\OutboxMessage;
use App\Models\Ticket;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class BookingService
{
    public function __construct(
        private readonly AvailabilityClientInterface $availabilityClient,
        private readonly TicketGeneratorService $ticketGenerator,
        private readonly TenantContext $tenantContext,
    ) {}

    public function createBooking(CreateBookingDto $dto, ?string $correlationId = null): Booking
    {
        $tenantId = $this->tenantContext->idOrFail();
        $bookingId = (string) Str::uuid();
        $ttlSeconds = max(30, (int) config('services_internal.booking_ttl_seconds', 600));
        $expiresAt = now()->utc()->addSeconds($ttlSeconds);

        // Step 1: Synchronously lock seats in availability-service (REQ-BKG-02)
        $reservedSeats = $this->availabilityClient->reserveSeats(
            eventId: $dto->eventId,
            bookingId: $bookingId,
            userId: $dto->userId,
            seatIds: $dto->seatIds,
            expiresAt: $expiresAt->toIso8601String(),
            correlationId: $correlationId,
        );

        // Step 2: Persist booking + items + outbox in a single DB transaction; compensate on failure (REQ-BKG-04)
        try {
            return DB::transaction(function () use ($tenantId, $bookingId, $dto, $reservedSeats, $expiresAt, $correlationId): Booking {
                $totalAmountCents = 0;
                foreach ($reservedSeats as $seat) {
                    $totalAmountCents += (int) ($seat['price_cents'] ?? 0);
                }

                $booking = Booking::query()->create([
                    'id' => $bookingId,
                    'tenant_id' => $tenantId,
                    'user_id' => $dto->userId,
                    'event_id' => $dto->eventId,
                    'status' => BookingStatus::PENDING->value,
                    'total_amount_cents' => $totalAmountCents,
                    'currency' => 'USD',
                    'expires_at' => $expiresAt,
                    'idempotency_key' => $dto->idempotencyKey,
                ]);

                $seatIds = [];
                foreach ($reservedSeats as $seat) {
                    $seatId = (string) $seat['id'];
                    $seatIds[] = $seatId;

                    BookingItem::query()->create([
                        'tenant_id' => $tenantId,
                        'booking_id' => $booking->id,
                        'seat_id' => $seatId,
                        'section_id' => (string) $seat['section_id'],
                        'section_name' => (string) $seat['section_name'],
                        'row_label' => (string) $seat['row_label'],
                        'seat_number' => (int) $seat['seat_number'],
                        'unit_price_cents' => (int) $seat['price_cents'],
                        'is_active' => true,
                    ]);
                }

                $this->recordOutbox('booking.created', [
                    'booking_id' => $booking->id,
                    'event_id' => $booking->event_id,
                    'user_id' => $booking->user_id,
                    'seat_ids' => $seatIds,
                    'total_amount_cents' => $totalAmountCents,
                    'expires_at' => $expiresAt->toIso8601String(),
                ], $correlationId, $tenantId);

                return $booking->load('items');
            });
        } catch (Throwable $e) {
            // Immediate compensation: release seats in availability-service, do NOT publish booking.created
            $this->availabilityClient->releaseSeats(
                bookingId: $bookingId,
                seatIds: $dto->seatIds,
                reason: 'COMPENSATION',
                correlationId: $correlationId,
            );

            throw $e;
        }
    }

    public function getBooking(string $bookingId): Booking
    {
        $tenantId = $this->tenantContext->idOrFail();

        return Booking::query()
            ->with('items')
            ->where('tenant_id', $tenantId)
            ->findOrFail($bookingId);
    }

    /**
     * @return Collection<int, Booking>
     */
    public function listUserBookings(string $userId): Collection
    {
        $tenantId = $this->tenantContext->idOrFail();

        return Booking::query()
            ->with('items')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->orderByDesc('created_at')
            ->get();
    }

    public function cancelBookingManually(string $bookingId, ?string $correlationId = null): Booking
    {
        $tenantId = $this->tenantContext->idOrFail();

        return DB::transaction(function () use ($tenantId, $bookingId, $correlationId): Booking {
            /** @var Booking $booking */
            $booking = Booking::query()
                ->with('items')
                ->where('tenant_id', $tenantId)
                ->where('id', $bookingId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($booking->status !== BookingStatus::PENDING) {
                throw new DomainException(
                    message: "Only PENDING bookings can be cancelled manually (current status: {$booking->status->value}).",
                    statusCode: 409,
                    errorType: 'https://ticketing.local/errors/invalid-booking-state',
                    title: 'Invalid Booking State',
                );
            }

            $now = now()->utc();
            $booking->status = BookingStatus::CANCELLED;
            $booking->cancelled_at = $now;
            $booking->cancellation_reason = CancellationReason::USER_CANCELLED;
            $booking->save();

            $booking->items()->update(['is_active' => false]);

            $this->recordOutbox('booking.cancelled', [
                'booking_id' => $booking->id,
                'event_id' => $booking->event_id,
                'seat_ids' => $booking->items->pluck('seat_id')->values()->all(),
                'reason' => CancellationReason::USER_CANCELLED->value,
                'cancelled_at' => $now->toIso8601String(),
            ], $correlationId, $tenantId);

            return $booking->fresh('items');
        });
    }

    /**
     * Handle payment.approved with synchronous seat confirmation (REQ-BKG-06 & REQ-BKG-07).
     * Throws RuntimeException on 503 so RetryAndDlqMiddleware retries without mutating state.
     */
    public function handlePaymentApproved(string $bookingId, ?string $correlationId = null): void
    {
        $tenantId = $this->tenantContext->idOrFail();

        /** @var Booking|null $booking */
        $booking = Booking::query()
            ->with('items')
            ->where('tenant_id', $tenantId)
            ->where('id', $bookingId)
            ->lockForUpdate()
            ->first();
        if ($booking === null) {
            return;
        }

        if ($booking->status === BookingStatus::CONFIRMED) {
            // Idempotent: ensure tickets exist without duplicating
            $this->ticketGenerator->issueForConfirmedBooking($booking);

            return;
        }

        $now = now()->utc();

        if ($booking->status !== BookingStatus::PENDING || $booking->expires_at->lessThanOrEqualTo($now)) {
            // REQ-BKG-07: Expired or cancelled booking cannot be confirmed -> record simulated compensation
            CompensationRecord::query()->create([
                'tenant_id' => $tenantId,
                'booking_id' => $booking->id,
                'reason' => $booking->status === BookingStatus::EXPIRED ? 'LATE_PAYMENT_EXPIRED' : 'LATE_PAYMENT_CANCELLED',
                'amount_cents' => $booking->total_amount_cents,
                'created_at' => $now,
            ]);

            return;
        }

        $seatIds = $booking->items->pluck('seat_id')->values()->all();
        $confirmStatus = $this->availabilityClient->confirmSeats(
            bookingId: $booking->id,
            seatIds: $seatIds,
            confirmedAt: $now->toIso8601String(),
            correlationId: $correlationId,
        );

        if ($confirmStatus === 503) {
            throw new RuntimeException('Availability service returned 503 during synchronous seat confirmation; retrying.');
        }

        if ($confirmStatus === 409) {
            // REQ-BKG-06: Compensation on seat ownership mismatch -> CANCELLED + SEAT_CONFIRMATION_FAILED, no tickets
            $booking->status = BookingStatus::CANCELLED;
            $booking->cancelled_at = $now;
            $booking->cancellation_reason = CancellationReason::SEAT_CONFIRMATION_FAILED;
            $booking->save();
            $booking->items()->update(['is_active' => false]);

            CompensationRecord::query()->create([
                'tenant_id' => $tenantId,
                'booking_id' => $booking->id,
                'reason' => CancellationReason::SEAT_CONFIRMATION_FAILED->value,
                'amount_cents' => $booking->total_amount_cents,
                'created_at' => $now,
            ]);

            $this->recordOutbox('booking.cancelled', [
                'booking_id' => $booking->id,
                'event_id' => $booking->event_id,
                'seat_ids' => $seatIds,
                'reason' => CancellationReason::SEAT_CONFIRMATION_FAILED->value,
                'cancelled_at' => $now->toIso8601String(),
            ], $correlationId, $tenantId);

            return;
        }

        // 200 OK -> Confirm booking, issue tickets, enqueue booking.confirmed + ticket.issued in same transaction
        $booking->status = BookingStatus::CONFIRMED;
        $booking->confirmed_at = $now;
        $booking->save();

        $tickets = $this->ticketGenerator->issueForConfirmedBooking($booking);

        $this->recordOutbox('booking.confirmed', [
            'booking_id' => $booking->id,
            'event_id' => $booking->event_id,
            'user_id' => $booking->user_id,
            'seat_ids' => $seatIds,
            'confirmed_at' => $now->toIso8601String(),
        ], $correlationId, $tenantId);

        $this->recordOutbox('ticket.issued', [
            'booking_id' => $booking->id,
            'event_id' => $booking->event_id,
            'user_id' => $booking->user_id,
            'ticket_codes' => $tickets->pluck('ticket_code')->values()->all(),
            'issued_at' => $now->toIso8601String(),
        ], $correlationId, $tenantId);
    }

    /**
     * Handle payment.rejected (REQ-BKG-08).
     */
    public function handlePaymentRejected(string $bookingId, ?string $correlationId = null): void
    {
        $tenantId = $this->tenantContext->idOrFail();

        /** @var Booking|null $booking */
        $booking = Booking::query()
            ->with('items')
            ->where('tenant_id', $tenantId)
            ->where('id', $bookingId)
            ->lockForUpdate()
            ->first();
        if ($booking === null || $booking->status !== BookingStatus::PENDING) {
            return;
        }

        $now = now()->utc();
        $booking->status = BookingStatus::CANCELLED;
        $booking->cancelled_at = $now;
        $booking->cancellation_reason = CancellationReason::PAYMENT_REJECTED;
        $booking->save();
        $booking->items()->update(['is_active' => false]);

        $this->recordOutbox('booking.cancelled', [
            'booking_id' => $booking->id,
            'event_id' => $booking->event_id,
            'seat_ids' => $booking->items->pluck('seat_id')->values()->all(),
            'reason' => CancellationReason::PAYMENT_REJECTED->value,
            'cancelled_at' => $now->toIso8601String(),
        ], $correlationId, $tenantId);
    }

    /**
     * Handle event.cancelled: cancel PENDING and CONFIRMED bookings, void ISSUED tickets, record simulated refund (REQ-BKG-11 & REQ-TKT-06).
     */
    public function handleEventCancelled(string $eventId, ?string $correlationId = null): void
    {
        $tenantId = $this->tenantContext->idOrFail();
        $now = now()->utc();

        /** @var Collection<int, Booking> $bookings */
        $bookings = Booking::query()
            ->with('items')
            ->where('tenant_id', $tenantId)
            ->where('event_id', $eventId)
            ->whereIn('status', [BookingStatus::PENDING->value, BookingStatus::CONFIRMED->value])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($bookings as $booking) {
            $wasConfirmed = $booking->status === BookingStatus::CONFIRMED;

            $booking->status = BookingStatus::CANCELLED;
            $booking->cancelled_at = $now;
            $booking->cancellation_reason = CancellationReason::EVENT_CANCELLED;
            $booking->save();
            $booking->items()->update(['is_active' => false]);

            if ($wasConfirmed) {
                CompensationRecord::query()->create([
                    'tenant_id' => $tenantId,
                    'booking_id' => $booking->id,
                    'reason' => CancellationReason::EVENT_CANCELLED->value,
                    'amount_cents' => $booking->total_amount_cents,
                    'created_at' => $now,
                ]);
            }

            $this->recordOutbox('booking.cancelled', [
                'booking_id' => $booking->id,
                'event_id' => $booking->event_id,
                'seat_ids' => $booking->items->pluck('seat_id')->values()->all(),
                'reason' => CancellationReason::EVENT_CANCELLED->value,
                'cancelled_at' => $now->toIso8601String(),
            ], $correlationId, $tenantId);
        }

        // Void all ISSUED tickets for the cancelled event
        Ticket::query()
            ->where('tenant_id', $tenantId)
            ->where('event_id', $eventId)
            ->where('status', TicketStatus::ISSUED->value)
            ->update(['status' => TicketStatus::VOIDED->value]);
    }

    /**
     * Expire overdue PENDING bookings for the active tenant using FOR UPDATE SKIP LOCKED LIMIT 100 (REQ-BKG-05).
     */
    public function expireOverdueBookings(int $limit = 100): int
    {
        $tenantId = $this->tenantContext->idOrFail();

        return DB::transaction(function () use ($tenantId, $limit): int {
            $now = now()->utc();

            $query = Booking::query()
                ->with('items')
                ->where('tenant_id', $tenantId)
                ->where('status', BookingStatus::PENDING->value)
                ->where('expires_at', '<=', $now)
                ->orderBy('expires_at')
                ->limit($limit);

            if (DB::connection()->getDriverName() === 'pgsql') {
                $query->lock('for update skip locked');
            } else {
                $query->lockForUpdate();
            }

            /** @var Collection<int, Booking> $bookings */
            $bookings = $query->get();

            foreach ($bookings as $booking) {
                $booking->status = BookingStatus::EXPIRED;
                $booking->cancelled_at = $now;
                $booking->cancellation_reason = CancellationReason::EXPIRED;
                $booking->save();
                $booking->items()->update(['is_active' => false]);

                $this->recordOutbox('booking.expired', [
                    'booking_id' => $booking->id,
                    'event_id' => $booking->event_id,
                    'seat_ids' => $booking->items->pluck('seat_id')->values()->all(),
                    'expired_at' => $now->toIso8601String(),
                ], null, $tenantId);
            }

            return $bookings->count();
        });
    }

    /**
     * Discover tenants with overdue PENDING bookings and expire each inside its own TenantContext/RLS transaction.
     */
    public function expireOverdueBookingsAcrossTenants(int $limit = 100): int
    {
        $tenantIds = DB::connection()->getDriverName() === 'pgsql'
            ? array_map(
                static fn (object $row): string => strtolower((string) $row->tenant_id),
                DB::select('SELECT tenant_id FROM public.list_expirable_booking_tenants()'),
            )
            : DB::table('bookings')
                ->where('status', BookingStatus::PENDING->value)
                ->where('expires_at', '<=', now()->utc())
                ->distinct()
                ->pluck('tenant_id')
                ->map(static fn ($id): string => strtolower((string) $id))
                ->all();

        $totalExpired = 0;

        foreach ($tenantIds as $tenantId) {
            $totalExpired += $this->tenantContext->runAs(
                $tenantId,
                fn (): int => $this->expireOverdueBookings($limit),
            );
        }

        return $totalExpired;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordOutbox(
        string $routingKey,
        array $payload,
        ?string $correlationId = null,
        ?string $tenantId = null,
    ): OutboxMessage {
        return OutboxMessage::query()->create([
            'tenant_id' => $tenantId ?? $this->tenantContext->idOrFail(),
            'message_id' => (string) Str::uuid(),
            'event_type' => $routingKey,
            'routing_key' => $routingKey,
            'correlation_id' => $correlationId ?: (string) Str::uuid(),
            'payload' => $payload,
            'created_at' => now()->utc(),
            'published_at' => null,
            'attempts' => 0,
        ]);
    }
}
