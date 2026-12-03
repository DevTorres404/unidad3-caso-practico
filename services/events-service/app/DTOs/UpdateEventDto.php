<?php

namespace App\DTOs;

use App\Enums\EventCategory;
use App\Enums\EventStatus;

readonly class UpdateEventDto
{
    public function __construct(
        public ?string $title = null,
        public ?string $description = null,
        public ?EventCategory $category = null,
        public ?string $venueName = null,
        public ?string $venueAddress = null,
        public ?string $startsAt = null,
        public ?string $endsAt = null,
        public ?EventStatus $status = null,
        public ?string $imageUrl = null,
    ) {}
}
