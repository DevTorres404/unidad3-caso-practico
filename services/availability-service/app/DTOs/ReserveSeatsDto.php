<?php

namespace App\DTOs;

readonly class ReserveSeatsDto
{
    /**
     * @param  list<string>  $seatIds
     */
    public function __construct(
        public string $eventId,
        public string $bookingId,
        public string $userId,
        public array $seatIds,
        public string $expiresAt,
    ) {}
}
