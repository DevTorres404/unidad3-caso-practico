<?php

namespace App\Console\Commands;

use App\Services\OutboxRelayService;
use Illuminate\Console\Command;

class DispatchOutboxCommand extends Command
{
    protected $signature = 'payments:dispatch-outbox {--limit=100}';

    protected $description = 'Dispatch pending payments outbox_messages via RabbitMQ publisher confirms';

    public function handle(OutboxRelayService $relay): int
    {
        $result = $relay->dispatchPending(max(1, (int) $this->option('limit')));
        $this->info("Dispatched payments outbox: published={$result['published']}, failed={$result['failed']}");

        return self::SUCCESS;
    }
}
