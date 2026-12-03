<?php

namespace App\Clients;

interface AvailabilityClientInterface
{
    /**
     * Reserve seats atomically in availability-service.
     *
     * @param  list<string>  $seatIds
     * @return list<array<string, mixed>>
     */
    public function reserveSeats(
        string $eventId,
        string $bookingId,
        string $userId,
        array $seatIds,
        string $expiresAt,
        ?string $correlationId = null,
    ): array;

    /**
     * Confirm reserved seats synchronously (RESERVED -> SOLD).
     * Returns HTTP status code (200, 409, or 503).
     *
     * @param  list<string>  $seatIds
     */
    public function confirmSeats(
        string $bookingId,
        array $seatIds,
        string $confirmedAt,
        ?string $correlationId = null,
    ): int;

    /**
     * Release reserved seats (compensation).
     *
     * @param  list<string>  $seatIds
     */
    public function releaseSeats(
        string $bookingId,
        array $seatIds,
        string $reason,
        ?string $correlationId = null,
    ): void;
}
