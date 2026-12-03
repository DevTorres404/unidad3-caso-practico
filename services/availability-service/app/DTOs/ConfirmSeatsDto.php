<?php

namespace App\DTOs;

readonly class ConfirmSeatsDto
{
    /**
     * @param  list<string>  $seatIds
     */
    public function __construct(
        public string $bookingId,
        public array $seatIds,
        public string $confirmedAt,
    ) {}
}
