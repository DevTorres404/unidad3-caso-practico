<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use App\Services\AuthService;
use App\Services\TenantRegistryService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantMiddleware
{
    private const UUID_PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    private const TICKET_CODE_PATTERN = 'TKT-[0-9]{4}-[A-Z0-9]{8}';

    public function __construct(
        private readonly TenantRegistryService $tenants,
        private readonly AuthService $auth,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Unconditionally strip untrusted client-supplied X-Tenant-Id before resolution.
        $request->headers->remove('X-Tenant-Id');

        if ($request->isMethod('OPTIONS')) {
            return $next($request);
        }

        $path = ltrim($request->decodedPath(), '/');

        if ($this->isCompletelyExempt($path)) {
            return $next($request);
        }

        $slugFromHeader = strtolower(trim((string) $request->header('X-Tenant-Slug', '')));
        $slugFromHost = $this->extractSlugFromHost($request);

        if ($slugFromHeader !== '' && $slugFromHost !== '' && $slugFromHeader !== $slugFromHost) {
            throw new DomainException(
                message: 'The host subdomain and X-Tenant-Slug header refer to different tenants.',
                statusCode: 400,
                errorType: 'https://ticketing.local/errors/tenant-header-conflict',
                title: 'Tenant Header Conflict',
            );
        }

        if ($this->isAuthRoute($path)) {
            return $next($request);
        }

        $explicitSlug = $slugFromHeader !== '' ? $slugFromHeader : $slugFromHost;
        if ($explicitSlug !== '') {
            $tenant = $this->findActiveTenantBySlugOrFail($explicitSlug);
            $this->attachResolvedTenant($request, $tenant);

            return $next($request);
        }

        // Auto-resolve tenant from ADMIN Bearer token on /api/v1/admin/* and /api/v1/events*
        if ($this->isAdminTokenAutoResolvableRoute($path)) {
            $user = $this->auth->resolveOptionalToken($request->bearerToken());
            if (is_array($user) && strtoupper((string) ($user['role'] ?? '')) === 'ADMIN' && ! empty($user['tenant_id'])) {
                $tenant = $this->findActiveTenantByIdOrFail((string) $user['tenant_id']);
                $this->attachResolvedTenant($request, $tenant);

                return $next($request);
            }

            // Let SimulatedBearerAuthMiddleware enforce 401/403 for unauthenticated or non-ADMIN calls to admin/mutation routes.
            if ($this->isTenantAdminRoute($request, $path)) {
                return $next($request);
            }
        }

        // Allow marketplace aggregation and resource-ID auto-resolution routes to proceed without X-Tenant-Slug.
        if ($this->isMarketplaceOrResourceAutoResolvable($request, $path)) {
            return $next($request);
        }

        throw new DomainException(
            message: 'A valid tenant must be specified via X-Tenant-Slug header or host subdomain.',
            statusCode: 400,
            errorType: 'https://ticketing.local/errors/tenant-required',
            title: 'Tenant Required',
        );
    }

    private function isCompletelyExempt(string $path): bool
    {
        if (in_array($path, ['api/health', 'up', 'api/docs', 'docs'], true)) {
            return true;
        }

        foreach (['api/docs/', 'docs/', 'api/v1/tenants', 'api/v1/platform', 'api/v1/internal'] as $prefix) {
            if ($path === $prefix || str_starts_with($path, rtrim($prefix, '/').'/')) {
                return true;
            }
        }

        return false;
    }

    private function isAuthRoute(string $path): bool
    {
        return in_array($path, ['api/v1/auth/login', 'api/v1/auth/register', 'api/v1/auth/me'], true);
    }

    private function isAdminTokenAutoResolvableRoute(string $path): bool
    {
        return $path === 'api/v1/admin'
            || str_starts_with($path, 'api/v1/admin/')
            || $path === 'api/v1/organizers'
            || $path === 'api/v1/events'
            || str_starts_with($path, 'api/v1/events/');
    }

    private function isTenantAdminRoute(Request $request, string $path): bool
    {
        if (
            $path === 'api/v1/admin'
            || str_starts_with($path, 'api/v1/admin/')
            || $path === 'api/v1/organizers'
        ) {
            return true;
        }

        return ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
            && ($path === 'api/v1/events' || str_starts_with($path, 'api/v1/events/'));
    }

    private function isMarketplaceOrResourceAutoResolvable(Request $request, string $path): bool
    {
        $isRead = in_array($request->method(), ['GET', 'HEAD'], true);

        if ($isRead) {
            if ((bool) preg_match('#^api/v1/events(?:/'.self::UUID_PATTERN.'(?:/(?:sections|seats|availability/summary))?)?$#D', $path)) {
                return true;
            }

            if ((bool) preg_match('#^api/v1/users/'.self::UUID_PATTERN.'/bookings$#D', $path)) {
                return true;
            }

            if ((bool) preg_match('#^api/v1/bookings/'.self::UUID_PATTERN.'(?:/(?:tickets|payments))?$#D', $path)) {
                return true;
            }

            if ((bool) preg_match('#^api/v1/payments/'.self::UUID_PATTERN.'$#D', $path)) {
                return true;
            }

            if ((bool) preg_match('#^api/v1/tickets/'.self::TICKET_CODE_PATTERN.'$#D', $path)) {
                return true;
            }
        }

        if ($request->isMethod('POST')) {
            if ($path === 'api/v1/bookings' || $path === 'api/v1/payments') {
                return true;
            }

            if ((bool) preg_match('#^api/v1/bookings/'.self::UUID_PATTERN.'/cancel$#D', $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function findActiveTenantBySlugOrFail(string $slug): array
    {
        $tenant = $this->tenants->findBySlug($slug);
        if ($tenant === null) {
            throw new DomainException(
                message: 'The requested tenant does not exist.',
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/tenant-not-found',
                title: 'Tenant Not Found',
            );
        }

        return $this->ensureActiveTenant($tenant);
    }

    /**
     * @return array<string, mixed>
     */
    private function findActiveTenantByIdOrFail(string $tenantId): array
    {
        $tenant = $this->tenants->findById($tenantId);
        if ($tenant === null) {
            throw new DomainException(
                message: 'The requested tenant does not exist.',
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/tenant-not-found',
                title: 'Tenant Not Found',
            );
        }

        return $this->ensureActiveTenant($tenant);
    }

    /**
     * @param  array<string, mixed>  $tenant
     * @return array<string, mixed>
     */
    private function ensureActiveTenant(array $tenant): array
    {
        if (($tenant['status'] ?? null) !== TenantRegistryService::STATUS_ACTIVE) {
            throw new DomainException(
                message: 'The requested tenant is currently suspended.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/tenant-suspended',
                title: 'Tenant Suspended',
            );
        }

        return $tenant;
    }

    /**
     * @param  array<string, mixed>  $tenant
     */
    private function attachResolvedTenant(Request $request, array $tenant): void
    {
        $request->attributes->set('resolved_tenant', $tenant);
        $request->attributes->set('resolved_tenant_id', (string) $tenant['id']);
        $request->attributes->set('resolved_tenant_slug', (string) $tenant['slug']);
        $request->headers->set('X-Tenant-Id', (string) $tenant['id']);
        $request->headers->set('X-Tenant-Slug', (string) $tenant['slug']);
    }

    private function extractSlugFromHost(Request $request): string
    {
        $host = strtolower(trim((string) $request->getHost()));
        if ($host === '') {
            return '';
        }

        $baseDomains = config('gateway.tenant_base_domains', ['localhost', 'ticketing.local']);
        if (! is_array($baseDomains)) {
            return '';
        }

        $reserved = config('gateway.reserved_subdomains', ['www', 'api', 'admin', 'localhost', 'platform']);
        if (! is_array($reserved)) {
            $reserved = ['www', 'api', 'admin', 'localhost', 'platform'];
        }

        foreach ($baseDomains as $baseDomain) {
            $domain = strtolower(trim((string) $baseDomain));
            if ($domain === '') {
                continue;
            }

            $suffix = '.'.$domain;
            if (! str_ends_with($host, $suffix)) {
                continue;
            }

            $candidate = substr($host, 0, -strlen($suffix));
            if ($candidate === '' || str_contains($candidate, '.')) {
                continue;
            }

            if (in_array($candidate, $reserved, true)) {
                return '';
            }

            return $candidate;
        }

        return '';
    }
}
