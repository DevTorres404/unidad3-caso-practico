<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Booking */
class BookingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'user_id' => $this->user_id,
            'event_id' => $this->event_id,
            'status' => $this->status->value,
            'total_amount_cents' => $this->total_amount_cents,
            'currency' => $this->currency,
            'expires_at' => $this->expires_at?->utc()->toIso8601String(),
            'confirmed_at' => $this->confirmed_at?->utc()->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->utc()->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason?->value,
            'items' => BookingItemResource::collection($this->whenLoaded('items')),
            'created_at' => $this->created_at?->utc()->toIso8601String(),
            'updated_at' => $this->updated_at?->utc()->toIso8601String(),
        ];
    }
}
