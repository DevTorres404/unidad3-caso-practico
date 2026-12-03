<?php

namespace App\DTOs;

use App\Enums\ReleaseReason;

readonly class ReleaseSeatsDto
{
    /**
     * @param  list<string>  $seatIds
     */
    public function __construct(
        public string $bookingId,
        public array $seatIds,
        public ReleaseReason $reason,
    ) {}
}
