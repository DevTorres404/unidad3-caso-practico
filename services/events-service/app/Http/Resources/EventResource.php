<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Event */
class EventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'organizer_id' => $this->organizer_id,
            'organizer' => OrganizerResource::make($this->whenLoaded('organizer')),
            'title' => $this->title,
            'description' => $this->description,
            'image_url' => $this->image_url,
            'category' => $this->category->value,
            'venue_name' => $this->venue_name,
            'venue_address' => $this->venue_address,
            'starts_at' => $this->starts_at?->utc()->toIso8601String(),
            'ends_at' => $this->ends_at?->utc()->toIso8601String(),
            'status' => $this->status->value,
            'sections' => SectionResource::collection($this->whenLoaded('sections')),
            'total_capacity' => $this->whenLoaded('sections', fn () => $this->sections->sum(
                fn ($section) => $section->capacity ?? ($section->rows_count * $section->seats_per_row)
            )),
            'created_at' => $this->created_at?->utc()->toIso8601String(),
            'updated_at' => $this->updated_at?->utc()->toIso8601String(),
        ];
    }
}
