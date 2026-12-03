<?php
namespace App\Clients;
interface BookingClientInterface {
    /** @return array<string, mixed> */
    public function find(string $bookingId, ?string $correlationId = null): array;
}
