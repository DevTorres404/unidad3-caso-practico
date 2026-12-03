<?php

namespace App\Console\Commands;

use App\Services\OutboxRelayService;
use Illuminate\Console\Command;

class DispatchOutboxCommand extends Command
{
    protected $signature = 'events:dispatch-outbox {--limit=100}';

    protected $description = 'Publish pending outbox_messages to RabbitMQ using publisher confirms';

    public function handle(OutboxRelayService $relay): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $result = $relay->dispatchPending($limit);

        $this->info("Outbox relay completed: published={$result['published']}, failed={$result['failed']}");

        return self::SUCCESS;
    }
}
