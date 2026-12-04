<?php

namespace App\Messaging;

use App\Messaging\Middleware\RabbitMqDeduplicationMiddleware;
use App\Messaging\Middleware\RetryAndDlqMiddleware;
use App\Messaging\Middleware\TenantConsumerContextMiddleware;
use App\Messaging\Middleware\ValidateEventEnvelopeMiddleware;
use App\Services\BookingService;
use Illuminate\Support\Facades\Log;

class BookingsMessageHandler
{
    public function __construct(
        private readonly ValidateEventEnvelopeMiddleware $validateMiddleware,
        private readonly TenantConsumerContextMiddleware $tenantContextMiddleware,
        private readonly RabbitMqDeduplicationMiddleware $deduplicationMiddleware,
        private readonly RetryAndDlqMiddleware $retryAndDlqMiddleware,
        private readonly BookingService $bookingService,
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
            case 'payment.approved':
                if (empty($payload['booking_id'])) {
                    throw new InvalidEventEnvelopeException('payment.approved requires booking_id.');
                }
                $this->bookingService->handlePaymentApproved((string) $payload['booking_id'], $correlationId);
                break;

            case 'payment.rejected':
                if (empty($payload['booking_id'])) {
                    throw new InvalidEventEnvelopeException('payment.rejected requires booking_id.');
                }
                $this->bookingService->handlePaymentRejected((string) $payload['booking_id'], $correlationId);
                break;

            case 'event.cancelled':
                if (empty($payload['event_id'])) {
                    throw new InvalidEventEnvelopeException('event.cancelled requires event_id.');
                }
                $this->bookingService->handleEventCancelled((string) $payload['event_id'], $correlationId);
                break;

            default:
                Log::info('Ignored unhandled routing key in bookings consumer', [
                    'tenant_id' => $envelope['tenant_id'],
                    'event_type' => $eventType,
                    'correlation_id' => $correlationId,
                ]);
        }
    }
}
