<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use App\Models\IdempotencyRecord;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class IdempotencyKeyMiddleware
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = $this->tenantContext->idOrFail();
        $key = $request->header('Idempotency-Key');

        if (! is_string($key) || ! preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $key)) {
            throw new DomainException(
                message: 'Missing or invalid Idempotency-Key header.',
                statusCode: 400,
                errorType: 'https://ticketing.local/errors/invalid-idempotency-key',
                title: 'Invalid Idempotency Key',
            );
        }

        $canonical = function (mixed $value) use (&$canonical): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($canonical, $value);
        };

        $hash = hash(
            'sha256',
            $tenantId.'|'.$request->attributes->get('auth_user_id').'|'.$request->method().'|'.$request->path().'|'.json_encode($canonical($request->json()->all()), JSON_THROW_ON_ERROR),
        );

        $cacheKey = 'idempotency:'.config('app.name').':tenant:'.$tenantId.':'.$key;
        $request->attributes->set('idempotency_key', $key);

        try {
            return DB::transaction(function () use ($request, $next, $tenantId, $key, $hash, $cacheKey) {
                // PostgreSQL owns correctness even when Redis is unavailable. Serialize the entire operation and receipt per tenant.
                if (DB::getDriverName() === 'pgsql') {
                    DB::select("SELECT set_config('app.current_tenant_id', ?, true)", [$tenantId]);
                    DB::statement("SET LOCAL lock_timeout = '3s'");
                    DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$tenantId.'|'.$key]);
                }

                try {
                    $cached = Cache::get($cacheKey);
                } catch (Throwable) {
                    $cached = null;
                }

                $record = IdempotencyRecord::query()
                    ->where('tenant_id', $tenantId)
                    ->where('idempotency_key', $key)
                    ->lockForUpdate()
                    ->first();

                if ($record) {
                    if (! hash_equals($record->request_hash, $hash)) {
                        throw new DomainException(
                            message: 'The Idempotency-Key has already been used with a different request payload.',
                            statusCode: 409,
                            errorType: 'https://ticketing.local/errors/idempotency-conflict',
                            title: 'Idempotency Conflict',
                        );
                    }

                    $payload = is_array($cached) && ($cached['request_hash'] ?? null) === $record->request_hash
                        ? $cached['response_body']
                        : $record->response_body;

                    return response()->json($payload, 200);
                }

                /** @var Response $response */
                $response = $next($request);

                if ($response->isSuccessful()) {
                    $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

                    IdempotencyRecord::query()->create([
                        'tenant_id' => $tenantId,
                        'idempotency_key' => $key,
                        'request_hash' => $hash,
                        'response_status' => $response->getStatusCode(),
                        'response_body' => $body,
                        'expires_at' => now()->utc()->addDay(),
                    ]);

                    DB::afterCommit(function () use ($cacheKey, $hash, $body): void {
                        try {
                            Cache::put($cacheKey, ['request_hash' => $hash, 'response_body' => $body], now()->addDay());
                        } catch (Throwable) {
                            // Best-effort cache write; PostgreSQL receipt remains authoritative.
                        }
                    });
                }

                return $response;
            });
        } catch (QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            if (in_array($sqlState, ['55P03', '57014', '40P01'], true)) {
                throw new DomainException(
                    message: 'A concurrent operation with the same Idempotency-Key is currently in progress. Please retry.',
                    statusCode: 503,
                    errorType: 'https://ticketing.local/errors/lock-timeout',
                    title: 'Service Temporarily Unavailable',
                    headers: ['Retry-After' => '2'],
                );
            }

            throw $e;
        }
    }
}
