<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class CorrelationIdMiddleware
{
    public const HEADER = 'X-Correlation-Id';

    public function handle(Request $request, Closure $next): Response
    {
        $correlationId = (Str::isUuid((string) $request->header(self::HEADER)) ? $request->header(self::HEADER) : (string) Str::uuid());
        $request->attributes->set('correlation_id', $correlationId);
        $request->headers->set(self::HEADER, $correlationId);

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set(self::HEADER, $correlationId);

        return $response;
    }
}
