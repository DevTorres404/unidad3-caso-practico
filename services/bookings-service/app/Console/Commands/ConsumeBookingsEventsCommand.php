<?php

namespace App\Console\Commands;

use App\Messaging\BookingsMessageHandler;
use App\Services\BookingService;
use App\Services\OutboxRelayService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;

class ConsumeBookingsEventsCommand extends Command
{
    protected $signature = 'rabbitmq:consume-bookings';

    protected $description = 'Consume bookings.payments.q and bookings.events.q, dispatch outbox, and expire overdue bookings';

    public function handle(
        BookingsMessageHandler $handler,
        BookingService $bookingService,
        OutboxRelayService $outboxRelay,
    ): int {
        $connection = new AMQPStreamConnection(
            (string) config('rabbitmq.host'),
            (int) config('rabbitmq.port'),
            (string) config('rabbitmq.user'),
            (string) config('rabbitmq.password'),
            (string) config('rabbitmq.vhost'),
        );

        $channel = $connection->channel();
        $channel->basic_qos(0, 10, false);

        $callback = function (AMQPMessage $msg) use ($handler, $outboxRelay): void {
            $routingKey = (string) $msg->getRoutingKey();
            $decision = $handler->processRawMessage($msg->getBody(), $routingKey);

            if ($decision === 'ack') {
                $msg->ack();
            } else {
                $msg->nack(false, false);
            }

            $outboxRelay->dispatchPending(50);
        };

        foreach ((array) config('rabbitmq.queues') as $queue) {
            $channel->basic_consume((string) $queue, '', false, false, false, false, $callback);
            $this->info("Listening on RabbitMQ queue: {$queue}");
        }

        $lastExpireCheck = 0;
        $schemaWarningLogged = false;

        while ($channel->is_consuming()) {
            try {
                $channel->wait(null, false, 2);
            } catch (AMQPTimeoutException) {
                // Idle tick: dispatch outbox and run periodic booking expiration every 30s
            }

            try {
                $outboxRelay->dispatchPending(50);

                if (time() - $lastExpireCheck >= 30) {
                    $expired = $bookingService->expireOverdueBookingsAcrossTenants(100);
                    if ($expired > 0) {
                        $this->info("Expired {$expired} overdue bookings.");
                        $outboxRelay->dispatchPending(100);
                    }
                    $lastExpireCheck = time();
                }

                $schemaWarningLogged = false;
            } catch (QueryException $exception) {
                $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
                if (in_array($sqlState, ['42883', '42P01'], true)) {
                    if (! $schemaWarningLogged) {
                        Log::warning('Database schema or functions not migrated yet; skipping periodic worker tick.', [
                            'sqlstate' => $sqlState,
                        ]);
                        $schemaWarningLogged = true;
                    }
                    $lastExpireCheck = time();

                    continue;
                }

                throw $exception;
            }
        }

        $channel->close();
        $connection->close();

        return self::SUCCESS;
    }
}
