<?php

namespace App\DTOs;

readonly class CreateBookingDto
{
    /**
     * @param  list<string>  $seatIds
     */
    public function __construct(
        public string $userId,
        public string $eventId,
        public array $seatIds,
        public string $idempotencyKey,
    ) {}
}
