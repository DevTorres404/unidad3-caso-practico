<?php

namespace App\Messaging;

use App\Messaging\Middleware\RabbitMqDeduplicationMiddleware;
use App\Messaging\Middleware\RetryAndDlqMiddleware;
use App\Messaging\Middleware\TenantConsumerContextMiddleware;
use App\Messaging\Middleware\ValidateEventEnvelopeMiddleware;
use App\Services\SeatAvailabilityService;
use Illuminate\Support\Facades\Log;

class AvailabilityMessageHandler
{
    public function __construct(
        private readonly ValidateEventEnvelopeMiddleware $validateMiddleware,
        private readonly TenantConsumerContextMiddleware $tenantContextMiddleware,
        private readonly RabbitMqDeduplicationMiddleware $deduplicationMiddleware,
        private readonly RetryAndDlqMiddleware $retryAndDlqMiddleware,
        private readonly SeatAvailabilityService $availabilityService,
    ) {}

    /**
     * Full consumer pipeline: RetryAndDlq -> ValidateEventEnvelope -> TenantConsumerContext -> RabbitMqDeduplication -> handler.
     *
     * @param  list<int>|null  $backoffSeconds
     */
    public function processRawMessage(string $rawBody, string $routingKey, ?array $backoffSeconds = null): string
    {
        return $this->retryAndDlqMiddleware->handle(function () use ($rawBody, $routingKey): void {
            $this->validateMiddleware->handle($rawBody, $routingKey, function (array $envelope): void {
                $this->tenantContextMiddleware->handle($envelope, function (array $scopedEnvelope): void {
                    $this->deduplicationMiddleware->handle($scopedEnvelope, function (array $validatedEnvelope): void {
                        $this->dispatchDomainEvent($validatedEnvelope);
                    });
                });
            });
        }, $routingKey, $backoffSeconds);
    }

    /**
     * @param  array<string, mixed>  $envelope
     */
    private function dispatchDomainEvent(array $envelope): void
    {
        $eventType = (string) $envelope['event_type'];
        /** @var array<string, mixed> $payload */
        $payload = $envelope['payload'];
        $correlationId = (string) $envelope['correlation_id'];

        switch ($eventType) {
            case 'event.seats.initialized':
                if (empty($payload['event_id']) || ! isset($payload['sections']) || ! is_array($payload['sections'])) {
                    throw new InvalidEventEnvelopeException('event.seats.initialized requires event_id and sections.');
                }
                $inserted = $this->availabilityService->initializeSeatsFromEvent(
                    (string) $payload['event_id'],
                    $payload['sections'],
                );
                Log::info('Initialized seats from event.seats.initialized', [
                    'tenant_id' => $envelope['tenant_id'],
                    'event_id' => $payload['event_id'],
                    'inserted_seats' => $inserted,
                    'correlation_id' => $correlationId,
                ]);
                break;

            case 'event.cancelled':
                if (empty($payload['event_id'])) {
                    throw new InvalidEventEnvelopeException('event.cancelled requires event_id.');
                }
                $affected = $this->availabilityService->markEventCancelled((string) $payload['event_id']);
                Log::info('Marked event cancelled in availability_db', [
                    'tenant_id' => $envelope['tenant_id'],
                    'event_id' => $payload['event_id'],
                    'affected_seats' => $affected,
                    'correlation_id' => $correlationId,
                ]);
                break;

            case 'booking.confirmed':
                if (empty($payload['booking_id']) || ! isset($payload['seat_ids']) || ! is_array($payload['seat_ids'])) {
                    throw new InvalidEventEnvelopeException('booking.confirmed requires booking_id and seat_ids.');
                }
                $this->availabilityService->confirmReservedForBookingAsync(
                    (string) $payload['booking_id'],
                    array_values($payload['seat_ids']),
                );
                break;

            case 'booking.cancelled':
            case 'booking.expired':
                if (empty($payload['booking_id']) || ! isset($payload['seat_ids']) || ! is_array($payload['seat_ids'])) {
                    throw new InvalidEventEnvelopeException("{$eventType} requires booking_id and seat_ids.");
                }
                $this->availabilityService->releaseReservedForBookingAsync(
                    (string) $payload['booking_id'],
                    array_values($payload['seat_ids']),
                );
                break;

            default:
                Log::info('Ignored unhandled routing key in availability consumer', [
                    'tenant_id' => $envelope['tenant_id'],
                    'event_type' => $eventType,
                    'correlation_id' => $correlationId,
                ]);
        }
    }
}
