<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Section */
class SectionResource extends JsonResource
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
            'name' => $this->name,
            'category' => $this->category->value,
            'price_cents' => $this->price_cents,
            'currency' => $this->currency,
            'rows_count' => $this->rows_count,
            'seats_per_row' => $this->seats_per_row,
            'capacity' => $this->capacity ?? ($this->rows_count * $this->seats_per_row),
            'created_at' => $this->created_at?->utc()->toIso8601String(),
            'updated_at' => $this->updated_at?->utc()->toIso8601String(),
        ];
    }
}
