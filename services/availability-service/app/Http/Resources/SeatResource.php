<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Seat */
class SeatResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'event_id' => $this->event_id,
            'section_id' => $this->section_id,
            'section_name' => $this->section_name,
            'section_category' => $this->section_category,
            'price_cents' => $this->price_cents,
            'row_label' => $this->row_label,
            'seat_number' => $this->seat_number,
            'status' => $this->status->value,
            'current_booking_id' => $this->current_booking_id,
            'reserved_until' => $this->reserved_until?->utc()->toIso8601String(),
            'event_cancelled' => $this->event_cancelled,
            'updated_at' => $this->updated_at?->utc()->toIso8601String(),
        ];
    }
}
