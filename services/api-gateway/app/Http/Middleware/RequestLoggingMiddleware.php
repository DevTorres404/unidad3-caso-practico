<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class RequestLoggingMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = microtime(true);

        /** @var Response $response */
        $response = $next($request);

        $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);

        $context = [
            'method' => $request->getMethod(),
            'path' => '/'.ltrim($request->path(), '/'),
            'status' => $response->getStatusCode(),
            'latency' => $latencyMs,
            'latency_ms' => $latencyMs,
            'correlation_id' => $request->attributes->get('correlation_id') ?? $request->header('X-Correlation-Id'),
        ];

        $tenantId = $request->attributes->get('resolved_tenant_id');
        if (is_string($tenantId) && $tenantId !== '') {
            $context['tenant_id'] = $tenantId;
        }

        $tenantSlug = $request->attributes->get('resolved_tenant_slug');
        if (is_string($tenantSlug) && $tenantSlug !== '') {
            $context['tenant_slug'] = $tenantSlug;
        }

        $userId = $request->attributes->get('auth_user_id');
        if (is_string($userId) && $userId !== '') {
            $context['user_id'] = $userId;
        }

        Log::info('HTTP request completed', $context);

        return $response;
    }
}
