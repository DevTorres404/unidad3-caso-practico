<?php

namespace App\DTOs;

use App\Enums\EventCategory;

readonly class CreateEventDto
{
    public function __construct(
        public string $organizerId,
        public string $title,
        public ?string $description,
        public EventCategory $category,
        public string $venueName,
        public string $venueAddress,
        public string $startsAt,
        public string $endsAt,
        public ?string $imageUrl = null,
    ) {}
}
