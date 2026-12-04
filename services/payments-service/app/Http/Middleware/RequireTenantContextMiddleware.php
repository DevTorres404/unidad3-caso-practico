<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RequireTenantContextMiddleware
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = trim((string) $request->header('X-Tenant-Id', ''));
        if ($tenantId === '' || ! Str::isUuid($tenantId)) {
            throw new DomainException(
                message: 'Missing or invalid tenant context header (X-Tenant-Id).',
                statusCode: 400,
                errorType: 'https://ticketing.local/errors/tenant-required',
                title: 'Tenant Required',
            );
        }

        $tenantSlugHeader = trim((string) $request->header('X-Tenant-Slug', ''));
        $tenantSlug = $tenantSlugHeader !== '' ? $tenantSlugHeader : null;

        $isPgsql = false;

        try {
            $this->tenantContext->set($tenantId, $tenantSlug);
            $activeTenantId = $this->tenantContext->idOrFail();

            $request->attributes->set('tenant_id', $activeTenantId);
            if ($this->tenantContext->slug() !== null) {
                $request->attributes->set('tenant_slug', $this->tenantContext->slug());
            }

            $isPgsql = DB::connection()->getDriverName() === 'pgsql';
            if ($isPgsql) {
                DB::select("SELECT set_config('app.current_tenant_id', ?, false)", [$activeTenantId]);
            }

            return $next($request);
        } finally {
            if ($isPgsql) {
                try {
                    DB::select("SELECT set_config('app.current_tenant_id', '', false)");
                } catch (Throwable) {
                    // Connection may have been reset or aborted; never mask the response/exception.
                }
            }

            $this->tenantContext->clear();
        }
    }
}
