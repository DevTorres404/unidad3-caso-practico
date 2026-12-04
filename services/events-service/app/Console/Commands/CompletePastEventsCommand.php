<?php

namespace App\Console\Commands;

use App\Enums\EventStatus;
use App\Services\EventService;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CompletePastEventsCommand extends Command
{
    protected $signature = 'events:complete-past';

    protected $description = 'Mark PUBLISHED events with ends_at < NOW() as COMPLETED without publishing seat events';

    public function handle(EventService $eventService, TenantContext $tenantContext): int
    {
        if ($tenantContext->id() !== null) {
            $count = $tenantContext->runAs(
                $tenantContext->idOrFail(),
                static fn (): int => $eventService->completePastEvents(),
            );
            $this->info("Completed {$count} past events.");

            return self::SUCCESS;
        }

        $tenantIds = DB::connection()->getDriverName() === 'pgsql'
            ? array_values(array_map(
                static fn (object $row): string => strtolower((string) $row->tenant_id),
                DB::select('SELECT tenant_id FROM public.list_completable_event_tenants()'),
            ))
            : DB::table('events')
                ->where('status', EventStatus::PUBLISHED->value)
                ->where('ends_at', '<', now()->utc())
                ->distinct()
                ->pluck('tenant_id')
                ->map(static fn ($id): string => strtolower((string) $id))
                ->values()
                ->all();

        $totalCompleted = 0;

        foreach ($tenantIds as $tenantId) {
            $totalCompleted += $tenantContext->runAs(
                $tenantId,
                static fn (): int => $eventService->completePastEvents(),
            );
        }

        $this->info("Completed {$totalCompleted} past events across ".count($tenantIds).' tenant(s).');

        return self::SUCCESS;
    }
}
