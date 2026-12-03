<?php

namespace App\Messaging\Middleware;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RabbitMqDeduplicationMiddleware
{
    /**
     * Insert message_id in processed_messages inside the same DB transaction as the handler (REQ-COM-05).
     *
     * @param  array<string, mixed>  $envelope
     * @param  callable(array<string, mixed>): void  $next
     */
    public function handle(array $envelope, callable $next): bool
    {
        return DB::transaction(function () use ($envelope, $next): bool {
            $inserted = DB::table('processed_messages')->insertOrIgnore([
                'message_id' => (string) $envelope['message_id'],
                'event_type' => (string) $envelope['event_type'],
                'processed_at' => now()->utc(),
            ]);

            if ($inserted === 0) {
                Log::info('Duplicate RabbitMQ message ignored via processed_messages', [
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
