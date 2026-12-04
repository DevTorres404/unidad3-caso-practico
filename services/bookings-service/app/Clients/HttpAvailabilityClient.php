<?php

namespace App\Clients;

use App\Exceptions\DomainException;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class HttpAvailabilityClient implements AvailabilityClientInterface
{
    private const CONNECT_TIMEOUT_SECONDS = 2;

    private const READ_TIMEOUT_SECONDS = 5;

    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * @param  list<string>  $seatIds
     * @return list<array<string, mixed>>
     */
    public function reserveSeats(
        string $eventId,
        string $bookingId,
        string $userId,
        array $seatIds,
        string $expiresAt,
        ?string $correlationId = null,
    ): array {
        $url = config('services_internal.availability_url').'/api/v1/internal/seats/reserve';

        try {
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::READ_TIMEOUT_SECONDS)
                ->withHeaders($this->internalHeaders($correlationId))
                ->post($url, [
                    'event_id' => $eventId,
                    'booking_id' => $bookingId,
                    'user_id' => $userId,
                    'seat_ids' => $seatIds,
                    'expires_at' => $expiresAt,
                ]);
        } catch (ConnectionException $e) {
            Log::error('Availability service connection failed during reserve', [
                'booking_id' => $bookingId,
                'correlation_id' => $correlationId,
                'error' => $e->getMessage(),
            ]);

            throw new DomainException(
                message: 'Seat availability service is temporarily unavailable.',
                statusCode: 503,
                errorType: 'https://ticketing.local/errors/service-unavailable',
                title: 'Service Unavailable',
                headers: ['Retry-After' => '2'],
            );
        }

        if ($response->status() === 200) {
            return (array) $response->json('data', []);
        }

        if ($response->status() === 409) {
            throw new DomainException(
                message: (string) ($response->json('detail') ?: 'One or more requested seats are no longer available.'),
                statusCode: 409,
                errorType: (string) ($response->json('type') ?: 'https://ticketing.local/errors/seat-conflict'),
                title: (string) ($response->json('title') ?: 'Seat Already Reserved'),
                errors: (array) $response->json('errors', []),
            );
        }

        if ($response->status() === 404) {
            throw new DomainException(
                message: (string) ($response->json('detail') ?: 'One or more requested seats were not found.'),
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/seat-not-found',
                title: 'Seat Not Found',
            );
        }

        $retryAfter = $response->header('Retry-After') ?: '2';
        throw new DomainException(
            message: 'Seat availability service failed to reserve seats.',
            statusCode: 503,
            errorType: 'https://ticketing.local/errors/service-unavailable',
            title: 'Service Unavailable',
            headers: ['Retry-After' => $retryAfter],
        );
    }

    /**
     * @param  list<string>  $seatIds
     */
    public function confirmSeats(
        string $bookingId,
        array $seatIds,
        string $confirmedAt,
        ?string $correlationId = null,
    ): int {
        $url = config('services_internal.availability_url').'/api/v1/internal/seats/confirm';

        try {
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::READ_TIMEOUT_SECONDS)
                ->withHeaders($this->internalHeaders($correlationId))
                ->post($url, [
                    'booking_id' => $bookingId,
                    'seat_ids' => $seatIds,
                    'confirmed_at' => $confirmedAt,
                ]);

            if ($response->status() === 200 || $response->status() === 409) {
                return $response->status();
            }

            return 503;
        } catch (Throwable $e) {
            Log::warning('Availability service unreachable during synchronous confirm', [
                'booking_id' => $bookingId,
                'correlation_id' => $correlationId,
                'error' => $e->getMessage(),
            ]);

            return 503;
        }
    }

    /**
     * @param  list<string>  $seatIds
     */
    public function releaseSeats(
        string $bookingId,
        array $seatIds,
        string $reason,
        ?string $correlationId = null,
    ): void {
        $url = config('services_internal.availability_url').'/api/v1/internal/seats/release';

        try {
            Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::READ_TIMEOUT_SECONDS)
                ->withHeaders($this->internalHeaders($correlationId))
                ->post($url, [
                    'booking_id' => $bookingId,
                    'seat_ids' => $seatIds,
                    'reason' => $reason,
                ]);
        } catch (Throwable $e) {
            Log::error('Compensating releaseSeats call failed', [
                'booking_id' => $bookingId,
                'reason' => $reason,
                'correlation_id' => $correlationId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function internalHeaders(?string $correlationId): array
    {
        $headers = [
            'X-Internal-Service-Token' => (string) config('services_internal.internal_token'),
            'X-Tenant-Id' => $this->tenantContext->idOrFail(),
            'Accept' => 'application/json',
        ];

        $tenantSlug = $this->tenantContext->slug();
        if ($tenantSlug !== null) {
            $headers['X-Tenant-Slug'] = $tenantSlug;
        }

        if ($correlationId !== null && $correlationId !== '') {
            $headers['X-Correlation-Id'] = $correlationId;
        }

        return $headers;
    }
}
