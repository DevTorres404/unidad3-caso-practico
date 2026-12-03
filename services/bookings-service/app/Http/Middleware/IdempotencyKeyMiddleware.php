<?php
namespace App\Http\Middleware;
use App\Exceptions\DomainException;
use App\Models\IdempotencyRecord;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Cache};
use Illuminate\Database\QueryException;
use Throwable;

class IdempotencyKeyMiddleware {
    public function handle(Request $request, Closure $next) {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || ! preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $key)) throw new DomainException('Idempotency-Key ausente o inválida.', 400);
        $canonical = function (mixed $value) use (&$canonical): mixed {
            if (! is_array($value)) return $value;
            if (! array_is_list($value)) ksort($value);
            return array_map($canonical, $value);
        };
        $hash = hash('sha256', $request->attributes->get('auth_user_id').'|'.$request->method().'|'.$request->path().'|'.json_encode($canonical($request->json()->all()), JSON_THROW_ON_ERROR));
        $request->attributes->set('idempotency_key', $key);
        try {
            return DB::transaction(function () use ($request, $next, $key, $hash) {
                // PostgreSQL owns correctness even when Redis is unavailable. Serialize the entire operation and receipt.
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement("SET LOCAL lock_timeout = '3s'");
                    DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
                }
                try { $cached = Cache::get('idempotency:'.config('app.name').':'.$key); } catch (Throwable) { $cached = null; }
                $record = IdempotencyRecord::query()->where('idempotency_key', $key)->lockForUpdate()->first();
                if ($record) {
                    if (! hash_equals($record->request_hash, $hash)) throw new DomainException('La clave ya se utilizó con otra solicitud.', 409);
                    return response()->json(is_array($cached) && ($cached['request_hash'] ?? null) === $record->request_hash ? $cached['response_body'] : $record->response_body, 200);
                }
                $response = $next($request);
                if ($response->isSuccessful()) {
                    $body = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
                    IdempotencyRecord::query()->create(['idempotency_key' => $key, 'request_hash' => $hash,
                        'response_status' => $response->getStatusCode(), 'response_body' => $body, 'expires_at' => now()->addDay()]);
                    DB::afterCommit(function () use ($key, $hash, $body) {
                        try { Cache::put('idempotency:'.config('app.name').':'.$key, ['request_hash' => $hash, 'response_body' => $body], now()->addDay()); } catch (Throwable) {}
                    });
                }
                return $response;
            });
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03','57014','40P01'], true)) throw new DomainException('Operación concurrente en curso.', 503, headers: ['Retry-After' => '2']);
            throw $e;
        }
    }
}
