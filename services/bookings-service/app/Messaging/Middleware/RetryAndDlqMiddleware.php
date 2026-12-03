<?php

namespace App\Messaging\Middleware;

use App\Messaging\InvalidEventEnvelopeException;
use Illuminate\Support\Facades\Log;
use Throwable;

class RetryAndDlqMiddleware
{
    /** @var list<int> */
    private const BACKOFF_SECONDS = [5, 15, 30];

    /**
     * @param  callable(): void  $callback
     * @param  list<int>|null  $backoffSeconds
     */
    public function handle(callable $callback, string $routingKey, ?array $backoffSeconds = null): string
    {
        $schedule = $backoffSeconds ?? self::BACKOFF_SECONDS;
        $maxAttempts = count($schedule) + 1;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $callback();

                return 'ack';
            } catch (InvalidEventEnvelopeException $e) {
                Log::warning('Malformed event envelope routed immediately to DLQ in bookings-service', [
                    'routing_key' => $routingKey,
                    'error' => $e->getMessage(),
                ]);

                return 'nack_dlq';
            } catch (Throwable $e) {
                Log::warning('Transient failure processing RabbitMQ message in bookings-service', [
                    'routing_key' => $routingKey,
                    'attempt' => $attempt,
                    'max_attempts' => $maxAttempts,
                    'error' => $e->getMessage(),
                ]);

                if ($attempt >= $maxAttempts) {
                    return 'nack_dlq';
                }

                $sleep = $schedule[$attempt - 1] ?? 0;
                if ($sleep > 0) {
                    sleep($sleep);
                }
            }
        }

        return 'nack_dlq';
    }
}
