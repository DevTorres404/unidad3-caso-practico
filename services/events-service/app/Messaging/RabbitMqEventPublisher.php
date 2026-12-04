<?php

namespace App\Messaging;

use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;

class RabbitMqEventPublisher implements EventPublisherInterface
{
    /**
     * @param  array<string, mixed>  $envelope
     */
    public function publishEnvelope(string $routingKey, array $envelope): void
    {
        $connection = null;
        $channel = null;

        try {
            $connection = new AMQPStreamConnection(
                (string) config('rabbitmq.host'),
                (int) config('rabbitmq.port'),
                (string) config('rabbitmq.user'),
                (string) config('rabbitmq.password'),
                (string) config('rabbitmq.vhost'),
                false,
                'AMQPLAIN',
                null,
                'en_US',
                3.0,
                3.0,
            );

            $channel = $connection->channel();
            $channel->confirm_select();
            $channel->set_nack_handler(static function (): void { throw new \RuntimeException('RabbitMQ rechazó la publicación.'); });

            $message = new AMQPMessage(
                json_encode($envelope, JSON_THROW_ON_ERROR),
                [
                    'content_type' => 'application/json',
                    'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                    'message_id' => (string) ($envelope['message_id'] ?? ''),
                    'type' => (string) ($envelope['event_type'] ?? $routingKey),
                ],
            );

            $channel->basic_publish($message, (string) config('rabbitmq.exchange'), $routingKey);
            $channel->wait_for_pending_acks(5.0);

            Log::info('Published outbox event to RabbitMQ with confirm', [
                'tenant_id' => $envelope['tenant_id'] ?? null,
                'routing_key' => $routingKey,
                'message_id' => $envelope['message_id'] ?? null,
                'correlation_id' => $envelope['correlation_id'] ?? null,
            ]);
        } catch (Throwable $e) {
            Log::error('Failed to publish outbox event to RabbitMQ', [
                'tenant_id' => $envelope['tenant_id'] ?? null,
                'routing_key' => $routingKey,
                'message_id' => $envelope['message_id'] ?? null,
                'correlation_id' => $envelope['correlation_id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        } finally {
            $channel?->close();
            $connection?->close();
        }
    }
}
