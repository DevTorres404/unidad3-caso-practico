<?php

namespace App\Console\Commands;

use App\Enums\EventStatus;
use App\Models\Event;
use App\Services\EventService;
use App\Services\OutboxRelayService;
use Illuminate\Console\Command;

class SyncEventSeatsCommand extends Command
{
    protected $signature = 'events:sync-seats';

    protected $description = 'Enqueue event.seats.initialized in outbox_messages for all published events and dispatch via RabbitMQ';

    public function handle(EventService $eventService, OutboxRelayService $relay): int
    {
        $events = Event::query()
            ->with('sections')
            ->where('status', EventStatus::PUBLISHED->value)
            ->get();

        foreach ($events as $event) {
            if ($event->sections->isEmpty()) {
                continue;
            }
            $eventService->recordSeatsInitializedOutbox($event, $event->sections);
            $this->info("Enqueued outbox event.seats.initialized for {$event->title} ({$event->id})");
        }

        $result = $relay->dispatchPending(500);
        $this->info("Dispatched outbox: published={$result['published']}, failed={$result['failed']}");

        return $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
