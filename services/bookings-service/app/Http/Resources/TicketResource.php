<?php

namespace App\Http\Resources;

use App\Services\TicketGeneratorService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Ticket */
class TicketResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'booking_id' => $this->booking_id,
            'ticket_code' => $this->ticket_code,
            'event_id' => $this->event_id,
            'section_name' => $this->section_name,
            'row_label' => $this->row_label,
            'seat_number' => $this->seat_number,
            'status' => $this->status->value,
            'qr_payload' => $this->qr_payload,
            'qr_svg_data_uri' => TicketGeneratorService::buildQrSvgDataUri($this->qr_payload),
            'issued_at' => $this->issued_at?->utc()->toIso8601String(),
        ];
    }
}
