<?php

namespace App\Clients;

use App\Exceptions\DomainException;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class HttpBookingClient implements BookingClientInterface
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function find(string $bookingId, ?string $correlationId = null): array
    {
        $headers = [
            'X-Internal-Service-Token' => (string) config('payments.internal_token'),
            'X-Tenant-Id' => $this->tenantContext->idOrFail(),
            'X-Correlation-Id' => $correlationId ?? '',
        ];

        $tenantSlug = $this->tenantContext->slug();
        if ($tenantSlug !== null) {
            $headers['X-Tenant-Slug'] = $tenantSlug;
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(2)
                ->timeout(5)
                ->withHeaders($headers)
                ->get(config('payments.bookings_url').'/api/v1/internal/bookings/'.$bookingId);
        } catch (ConnectionException) {
            throw new DomainException(
                message: 'Bookings service is temporarily unavailable.',
                statusCode: 503,
                errorType: 'https://ticketing.local/errors/service-unavailable',
                title: 'Service Unavailable',
                headers: ['Retry-After' => '2'],
            );
        }

        if ($response->status() === 404) {
            throw new DomainException(
                message: 'The requested booking does not exist.',
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/booking-not-found',
                title: 'Booking Not Found',
            );
        }

        $body = $response->json();
        if (
            ! $response->successful()
            || ! is_array($body)
            || ! isset($body['booking_id'], $body['user_id'], $body['expires_at'], $body['status'], $body['total_amount_cents'], $body['currency'])
        ) {
            throw new DomainException(
                message: 'Invalid response received from bookings service.',
                statusCode: 503,
                errorType: 'https://ticketing.local/errors/service-unavailable',
                title: 'Service Unavailable',
                headers: ['Retry-After' => '2'],
            );
        }

        return $body;
    }
}
