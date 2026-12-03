<?php

namespace App\DTOs;

use App\Enums\SectionCategory;

readonly class UpsertSectionDto
{
    public function __construct(
        public string $name,
        public SectionCategory $category,
        public int $priceCents,
        public string $currency,
        public int $rowsCount,
        public int $seatsPerRow,
    ) {}
}
