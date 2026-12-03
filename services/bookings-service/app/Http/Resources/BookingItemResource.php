<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\BookingItem */
class BookingItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'seat_id' => $this->seat_id,
            'section_id' => $this->section_id,
            'section_name' => $this->section_name,
            'row_label' => $this->row_label,
            'seat_number' => $this->seat_number,
            'unit_price_cents' => $this->unit_price_cents,
        ];
    }
}
