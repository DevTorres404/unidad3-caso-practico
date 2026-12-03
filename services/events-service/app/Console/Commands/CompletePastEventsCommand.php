<?php

namespace App\Console\Commands;

use App\Services\EventService;
use Illuminate\Console\Command;

class CompletePastEventsCommand extends Command
{
    protected $signature = 'events:complete-past';

    protected $description = 'Mark PUBLISHED events with ends_at < NOW() as COMPLETED without publishing seat events';

    public function handle(EventService $eventService): int
    {
        $count = $eventService->completePastEvents();
        $this->info("Completed {$count} past events.");

        return self::SUCCESS;
    }
}
