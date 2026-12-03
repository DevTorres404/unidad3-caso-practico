<?php
namespace App\Clients;
use App\Exceptions\DomainException;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;

class HttpBookingClient implements BookingClientInterface {
    public function find(string $bookingId, ?string $correlationId = null): array {
        try {
            $response = Http::acceptJson()->connectTimeout(2)->timeout(5)->withHeaders([
                'X-Internal-Service-Token' => config('payments.internal_token'),
                'X-Correlation-Id' => $correlationId ?? '',
            ])->get(config('payments.bookings_url').'/api/v1/internal/bookings/'.$bookingId);
        } catch (ConnectionException) {
            throw new DomainException('Reservas no está disponible.', 503, headers: ['Retry-After' => '2']);
        }
        if ($response->status() === 404) throw new DomainException('La reserva no existe.', 409);
        if (! $response->successful() || ! is_array($response->json()) || ! isset($response->json()['booking_id'], $response->json()['user_id'], $response->json()['expires_at'], $response->json()['status'], $response->json()['total_amount_cents'], $response->json()['currency'])) {
            throw new DomainException('Respuesta inválida del servicio de reservas.', 503, headers: ['Retry-After' => '2']);
        }
        return $response->json();
    }
}
