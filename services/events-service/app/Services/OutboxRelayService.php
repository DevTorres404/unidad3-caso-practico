<?php

namespace App\Services;

use App\Messaging\EventPublisherInterface;
use App\Models\OutboxMessage;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class OutboxRelayService
{
    public function __construct(
        private readonly EventPublisherInterface $publisher,
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * Dispatch pending outbox messages using RabbitMQ publisher confirms.
     * Scopes to the active tenant when TenantContext is set; otherwise discovers
     * pending tenants and processes each in an isolated TenantContext + RLS transaction.
     *
     * @return array{published: int, failed: int}
     */
    public function dispatchPending(int $limit = 100): array
    {
        $activeTenantId = $this->tenantContext->id();
        if ($activeTenantId !== null) {
            return $this->tenantContext->runAs(
                $activeTenantId,
                fn (): array => $this->dispatchForActiveTenant($activeTenantId, $limit),
            );
        }

        $published = 0;
        $failed = 0;

        foreach ($this->discoverPendingTenantIds() as $tenantId) {
            $result = $this->tenantContext->runAs(
                $tenantId,
                fn (): array => $this->dispatchForActiveTenant($tenantId, $limit),
            );

            $published += $result['published'];
            $failed += $result['failed'];
        }

        return [
            'published' => $published,
            'failed' => $failed,
        ];
    }

    /**
     * @return list<string>
     */
    private function discoverPendingTenantIds(): array
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            return array_values(array_map(
                static fn (object $row): string => strtolower((string) $row->tenant_id),
                DB::select('SELECT tenant_id FROM public.list_pending_outbox_tenants()'),
            ));
        }

        return DB::table('outbox_messages')
            ->whereNull('published_at')
            ->distinct()
            ->pluck('tenant_id')
            ->map(static fn ($id): string => strtolower((string) $id))
            ->values()
            ->all();
    }

    /**
     * @return array{published: int, failed: int}
     */
    private function dispatchForActiveTenant(string $tenantId, int $limit): array
    {
        $messages = OutboxMessage::query()
            ->where('tenant_id', $tenantId)
            ->whereNull('published_at')
            ->orderBy('created_at')
            ->limit($limit)
            ->get();

        $published = 0;
        $failed = 0;

        foreach ($messages as $message) {
            $message->attempts = $message->attempts + 1;
            $message->save();

            try {
                $this->publisher->publishEnvelope($message->routing_key, $message->toEnvelope());
                $message->published_at = now()->utc();
                $message->save();
                $published++;
            } catch (Throwable $e) {
                $failed++;
                Log::warning('Outbox dispatch attempt failed; message remains unpublished', [
                    'tenant_id' => $tenantId,
                    'outbox_id' => $message->id,
                    'message_id' => $message->message_id,
                    'attempts' => $message->attempts,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'published' => $published,
            'failed' => $failed,
        ];
    }
}
