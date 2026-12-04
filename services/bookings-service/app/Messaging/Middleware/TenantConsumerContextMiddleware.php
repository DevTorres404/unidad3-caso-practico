<?php

namespace App\Messaging\Middleware;

use App\Messaging\InvalidEventEnvelopeException;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;

class TenantConsumerContextMiddleware
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * Establish TenantContext and PostgreSQL RLS transaction for the incoming message,
     * guaranteeing context cleanup in finally even if processing fails.
     *
     * @param  array<string, mixed>  $envelope
     * @param  callable(array<string, mixed>): void  $next
     */
    public function handle(array $envelope, callable $next): void
    {
        $tenantId = $envelope['tenant_id'] ?? null;

        if (! is_string($tenantId) || ! Str::isUuid($tenantId)) {
            throw new InvalidEventEnvelopeException('Missing or invalid tenant_id UUID in event envelope.');
        }

        $this->tenantContext->runAs(strtolower(trim($tenantId)), function () use ($envelope, $next): void {
            $next($envelope);
        });
    }
}
