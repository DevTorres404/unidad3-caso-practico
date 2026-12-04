<?php

namespace App\Console\Commands;

use App\Enums\EventStatus;
use App\Models\Event;
use App\Services\EventService;
use App\Services\OutboxRelayService;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncEventSeatsCommand extends Command
{
    protected $signature = 'events:sync-seats';

    protected $description = 'Enqueue event.seats.initialized in outbox_messages for all published events and dispatch via RabbitMQ';

    public function handle(EventService $eventService, OutboxRelayService $relay, TenantContext $tenantContext): int
    {
        $tenantIds = $tenantContext->id() !== null
            ? [$tenantContext->idOrFail()]
            : (DB::connection()->getDriverName() === 'pgsql'
                ? array_values(array_map(
                    static fn (object $row): string => strtolower((string) $row->tenant_id),
                    DB::select("SELECT DISTINCT tenant_id FROM public.platform_events_metrics(NULL) WHERE status = 'PUBLISHED' AND total > 0"),
                ))
                : DB::table('events')
                    ->where('status', EventStatus::PUBLISHED->value)
                    ->distinct()
                    ->pluck('tenant_id')
                    ->map(static fn ($id): string => strtolower((string) $id))
                    ->values()
                    ->all());

        foreach ($tenantIds as $tenantId) {
            $tenantContext->runAs($tenantId, function () use ($eventService, $tenantId): void {
                $events = Event::query()
                    ->with('sections')
                    ->where('tenant_id', $tenantId)
                    ->where('status', EventStatus::PUBLISHED->value)
                    ->get();

                foreach ($events as $event) {
                    if ($event->sections->isEmpty()) {
                        continue;
                    }
                    $eventService->recordSeatsInitializedOutbox($event, $event->sections);
                    $this->info("Enqueued outbox event.seats.initialized for {$event->title} ({$event->id}) [tenant={$tenantId}]");
                }
            });
        }

        $result = $relay->dispatchPending(500);
        $this->info("Dispatched outbox: published={$result['published']}, failed={$result['failed']}");

        return $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
