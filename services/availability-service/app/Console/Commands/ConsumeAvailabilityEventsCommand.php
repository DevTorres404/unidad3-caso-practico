<?php

namespace App\Console\Commands;

use App\Messaging\AvailabilityMessageHandler;
use Illuminate\Console\Command;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;

class ConsumeAvailabilityEventsCommand extends Command
{
    protected $signature = 'rabbitmq:consume-availability {--max-messages=0 : Stop after consuming N messages (0 = run forever)}';

    protected $description = 'Consume availability.events.q and availability.bookings.q from RabbitMQ';

    public function handle(AvailabilityMessageHandler $handler): int
    {
        $maxMessages = max(0, (int) $this->option('max-messages'));
        $processed = 0;

        $connection = new AMQPStreamConnection(
            (string) config('rabbitmq.host'),
            (int) config('rabbitmq.port'),
            (string) config('rabbitmq.user'),
            (string) config('rabbitmq.password'),
            (string) config('rabbitmq.vhost'),
        );

        $channel = $connection->channel();
        $channel->basic_qos(0, 10, false);

        $callback = function (AMQPMessage $msg) use ($handler, &$processed): void {
            $routingKey = (string) $msg->getRoutingKey();
            $decision = $handler->processRawMessage($msg->getBody(), $routingKey);

            if ($decision === 'ack') {
                $msg->ack();
            } else {
                $msg->nack(false, false);
            }

            $processed++;
        };

        foreach ((array) config('rabbitmq.queues') as $queue) {
            $channel->basic_consume((string) $queue, '', false, false, false, false, $callback);
            $this->info("Listening on RabbitMQ queue: {$queue}");
        }

        while ($channel->is_consuming()) {
            try {
                $channel->wait(null, false, 5);
            } catch (AMQPTimeoutException) {
                // Idle poll timeout; keep listening
            }

            if ($maxMessages > 0 && $processed >= $maxMessages) {
                break;
            }
        }

        $channel->close();
        $connection->close();

        return self::SUCCESS;
    }
}
