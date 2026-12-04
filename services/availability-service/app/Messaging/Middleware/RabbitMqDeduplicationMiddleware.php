<?php

namespace App\Messaging\Middleware;

use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RabbitMqDeduplicationMiddleware
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * Insert (tenant_id, message_id) in processed_messages inside the same DB transaction as the handler (REQ-COM-05, REQ-TNT-09).
     *
     * @param  array<string, mixed>  $envelope
     * @param  callable(array<string, mixed>): void  $next
     */
    public function handle(array $envelope, callable $next): bool
    {
        $tenantId = $this->tenantContext->idOrFail();

        return DB::transaction(function () use ($tenantId, $envelope, $next): bool {
            $inserted = DB::table('processed_messages')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'message_id' => (string) $envelope['message_id'],
                'event_type' => (string) $envelope['event_type'],
                'processed_at' => now()->utc(),
            ]);

            if ($inserted === 0) {
                Log::info('Duplicate RabbitMQ message ignored via processed_messages', [
                    'tenant_id' => $tenantId,
                    'message_id' => $envelope['message_id'],
                    'event_type' => $envelope['event_type'],
                    'correlation_id' => $envelope['correlation_id'],
                ]);

                return false;
            }

            $next($envelope);

            return true;
        });
    }
}
