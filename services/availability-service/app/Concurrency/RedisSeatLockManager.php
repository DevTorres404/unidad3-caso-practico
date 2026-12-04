<?php

namespace App\Concurrency;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

class RedisSeatLockManager
{
    private const LOCK_TTL_SECONDS = 5;

    private const RELEASE_LUA = <<<'LUA'
if redis.call("GET", KEYS[1]) == ARGV[1] then
    return redis.call("DEL", KEYS[1])
else
    return 0
end
LUA;

    /**
     * Acquire tenant-scoped distributed locks for sorted seat IDs.
     * Degrades gracefully to PostgreSQL if Redis is unreachable.
     *
     * @param  list<string>  $sortedSeatIds
     * @return array{acquired: bool, degraded: bool, tokens: array<string, string>, conflicted_seat_id: ?string}
     */
    public function acquire(string $tenantId, array $sortedSeatIds): array
    {
        $tokens = [];

        try {
            $connection = Redis::connection();

            foreach ($sortedSeatIds as $seatId) {
                $key = "seat:lock:{$tenantId}:{$seatId}";
                $token = (string) Str::uuid();
                $result = $connection->set($key, $token, 'EX', self::LOCK_TTL_SECONDS, 'NX');

                if (! $result) {
                    $this->release($tokens);

                    return [
                        'acquired' => false,
                        'degraded' => false,
                        'tokens' => [],
                        'conflicted_seat_id' => $seatId,
                    ];
                }

                $tokens[$key] = $token;
            }

            return [
                'acquired' => true,
                'degraded' => false,
                'tokens' => $tokens,
                'conflicted_seat_id' => null,
            ];
        } catch (Throwable $e) {
            Log::warning('Redis distributed lock unavailable; degrading safely to PostgreSQL row locks', [
                'error' => $e->getMessage(),
            ]);

            if ($tokens !== []) {
                $this->release($tokens);
            }

            return [
                'acquired' => true,
                'degraded' => true,
                'tokens' => [],
                'conflicted_seat_id' => null,
            ];
        }
    }

    /**
     * Release acquired locks atomically using Lua token verification.
     *
     * @param  array<string, string>  $tokens
     */
    public function release(array $tokens): void
    {
        if ($tokens === []) {
            return;
        }

        try {
            $connection = Redis::connection();
            foreach ($tokens as $key => $token) {
                $connection->eval(self::RELEASE_LUA, 1, $key, $token);
            }
        } catch (Throwable $e) {
            Log::warning('Failed to release Redis distributed lock; TTL will expire automatically', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
