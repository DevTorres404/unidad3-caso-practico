<?php

namespace App\Services;

use App\Enums\TicketStatus;
use App\Models\Booking;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

class TicketGeneratorService
{
    /**
     * Idempotently issue one Ticket per BookingItem for a CONFIRMED booking (REQ-TKT-01 / REQ-TKT-02).
     *
     * @return Collection<int, Ticket>
     */
    public function issueForConfirmedBooking(Booking $booking): Collection
    {
        if ($booking->status !== \App\Enums\BookingStatus::CONFIRMED) {
            throw new \App\Exceptions\DomainException('Solo se emiten entradas para reservas confirmadas.', 409);
        }
        $booking->loadMissing('items');
        $tenantId = strtolower(trim((string) $booking->tenant_id));
        $issuedAt = now()->utc();
        $secret = (string) config('services_internal.ticket_signing_secret');

        foreach ($booking->items as $item) {
            $existing = Ticket::query()
                ->where('tenant_id', $tenantId)
                ->where('booking_item_id', $item->id)
                ->first();
            if ($existing !== null) {
                continue;
            }

            $code = sprintf('TKT-%s-%s', $issuedAt->format('Y'), strtoupper(Str::random(8)));
            $rawData = implode('|', [$tenantId, $code, $booking->event_id, $item->seat_id, $issuedAt->toIso8601String()]);
            $hmac = hash_hmac('sha256', $rawData, $secret);
            $qrPayload = "{$rawData}|{$hmac}";

            Ticket::query()->create([
                'tenant_id' => $tenantId,
                'booking_id' => $booking->id,
                'booking_item_id' => $item->id,
                'event_id' => $booking->event_id,
                'user_id' => $booking->user_id,
                'seat_id' => $item->seat_id,
                'section_name' => $item->section_name,
                'row_label' => $item->row_label,
                'seat_number' => $item->seat_number,
                'ticket_code' => $code,
                'qr_payload' => $qrPayload,
                'status' => TicketStatus::ISSUED->value,
                'issued_at' => $issuedAt,
            ]);
        }

        return $booking->tickets()->orderBy('row_label')->orderBy('seat_number')->get();
    }

    public static function verifyQrPayloadSignature(string $qrPayload, string $expectedTenantId): bool
    {
        $parts = explode('|', $qrPayload);
        if (count($parts) !== 6) {
            return false;
        }

        $normalizedExpectedTenant = strtolower(trim($expectedTenantId));
        if ($normalizedExpectedTenant === '' || ! Str::isUuid($normalizedExpectedTenant)) {
            return false;
        }

        if (! hash_equals($normalizedExpectedTenant, strtolower($parts[0]))) {
            return false;
        }

        $hmac = array_pop($parts);
        $rawData = implode('|', $parts);
        $expected = hash_hmac('sha256', $rawData, (string) config('services_internal.ticket_signing_secret'));

        return hash_equals($expected, $hmac);
    }

    /** Encode the signed payload as an actual QR symbol with a quiet zone. */
    public static function buildQrSvgDataUri(string $qrPayload): string
    {
        $renderer = new \BaconQrCode\Renderer\ImageRenderer(
            new \BaconQrCode\Renderer\RendererStyle\RendererStyle(320, 4),
            new \BaconQrCode\Renderer\Image\SvgImageBackEnd(),
        );
        $svg = (new \BaconQrCode\Writer($renderer))->writeString($qrPayload);
        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
