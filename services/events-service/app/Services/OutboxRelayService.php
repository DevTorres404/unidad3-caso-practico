<?php

namespace App\Services;

use App\Messaging\EventPublisherInterface;
use App\Models\OutboxMessage;
use Illuminate\Support\Facades\Log;
use Throwable;

class OutboxRelayService
{
    public function __construct(private readonly EventPublisherInterface $publisher) {}

    /**
     * Dispatch pending outbox messages using RabbitMQ publisher confirms.
     *
     * @return array{published: int, failed: int}
     */
    public function dispatchPending(int $limit = 100): array
    {
        $messages = OutboxMessage::query()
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
