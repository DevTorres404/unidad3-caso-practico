<?php

namespace App\Console\Commands;

use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeProcessedMessagesCommand extends Command
{
    protected $signature = 'availability:purge-processed-messages {--days=7}';

    protected $description = 'Purge processed_messages older than 7 days (REQ-COM-05, REQ-TNT-10)';

    public function handle(TenantContext $tenantContext): int
    {
        $days = max(7, (int) $this->option('days'));
        $cutoff = now()->utc()->subDays($days);

        if ($tenantContext->id() !== null) {
            $activeTenantId = $tenantContext->idOrFail();
            $deleted = $tenantContext->runAs($activeTenantId, static fn (): int => DB::table('processed_messages')
                ->where('tenant_id', $activeTenantId)
                ->where('processed_at', '<', $cutoff)
                ->delete());
            $this->info("Purged {$deleted} processed_messages older than {$days} days.");

            return self::SUCCESS;
        }

        $tenantIds = DB::connection()->getDriverName() === 'pgsql'
            ? array_values(array_map(
                static fn (object $row): string => strtolower((string) $row->tenant_id),
                DB::select('SELECT tenant_id FROM public.list_purgeable_message_tenants(?::timestamptz)', [$cutoff->toIso8601String()]),
            ))
            : DB::table('processed_messages')
                ->where('processed_at', '<', $cutoff)
                ->distinct()
                ->pluck('tenant_id')
                ->map(static fn ($id): string => strtolower((string) $id))
                ->values()
                ->all();

        $totalDeleted = 0;

        foreach ($tenantIds as $tenantId) {
            $totalDeleted += $tenantContext->runAs($tenantId, static fn (): int => DB::table('processed_messages')
                ->where('tenant_id', $tenantId)
                ->where('processed_at', '<', $cutoff)
                ->delete());
        }

        $this->info("Purged {$totalDeleted} processed_messages older than {$days} days across ".count($tenantIds).' tenant(s).');

        return self::SUCCESS;
    }
}
