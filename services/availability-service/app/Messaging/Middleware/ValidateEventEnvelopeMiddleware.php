<?php

namespace App\Messaging\Middleware;

use App\Messaging\InvalidEventEnvelopeException;
use Illuminate\Support\Str;

class ValidateEventEnvelopeMiddleware
{
    /**
     * Validate required fields of the standard RabbitMQ envelope (REQ-COM-04).
     *
     * @param  callable(array<string, mixed>): void  $next
     */
    public function handle(string $rawBody, string $routingKey, callable $next): void
    {
        $decoded = json_decode($rawBody, true);

        if (! is_array($decoded)) {
            throw new InvalidEventEnvelopeException('Event body is not valid JSON.');
        }

        foreach (['message_id', 'event_type', 'occurred_at', 'correlation_id', 'producer', 'payload'] as $field) {
            if (! array_key_exists($field, $decoded)) {
                throw new InvalidEventEnvelopeException("Missing required envelope field: {$field}");
            }
        }

        if (! is_string($decoded['message_id']) || ! Str::isUuid($decoded['message_id'])) {
            throw new InvalidEventEnvelopeException('Invalid message_id UUID in event envelope.');
        }

        if (! is_string($decoded['correlation_id']) || ! Str::isUuid($decoded['correlation_id'])) {
            throw new InvalidEventEnvelopeException('Invalid correlation_id UUID in event envelope.');
        }

        if (! is_string($decoded['event_type']) || $decoded['event_type'] !== $routingKey) {
            throw new InvalidEventEnvelopeException("Envelope event_type must match routing key '{$routingKey}'.");
        }

        if (! is_array($decoded['payload'])) {
            throw new InvalidEventEnvelopeException('Envelope payload must be a JSON object.');
        }

        $next($decoded);
    }
}
