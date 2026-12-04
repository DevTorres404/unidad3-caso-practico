<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use App\Services\TenantRegistryService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantMiddleware
{
    public function __construct(
        private readonly TenantRegistryService $tenants,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Unconditionally strip untrusted client-supplied X-Tenant-Id before resolution.
        $request->headers->remove('X-Tenant-Id');

        if ($this->isExempt($request)) {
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

        $slug = $slugFromHeader !== '' ? $slugFromHeader : $slugFromHost;
        if ($slug === '') {
            throw new DomainException(
                message: 'A valid tenant must be specified via X-Tenant-Slug header or host subdomain.',
                statusCode: 400,
                errorType: 'https://ticketing.local/errors/tenant-required',
                title: 'Tenant Required',
            );
        }

        $tenant = $this->tenants->findBySlug($slug);
        if ($tenant === null) {
            throw new DomainException(
                message: 'The requested tenant does not exist.',
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/tenant-not-found',
                title: 'Tenant Not Found',
            );
        }

        if (($tenant['status'] ?? null) !== TenantRegistryService::STATUS_ACTIVE) {
            throw new DomainException(
                message: 'The requested tenant is currently suspended.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/tenant-suspended',
                title: 'Tenant Suspended',
            );
        }

        $request->attributes->set('resolved_tenant', $tenant);
        $request->attributes->set('resolved_tenant_id', (string) $tenant['id']);
        $request->attributes->set('resolved_tenant_slug', (string) $tenant['slug']);
        $request->headers->set('X-Tenant-Id', (string) $tenant['id']);
        $request->headers->set('X-Tenant-Slug', (string) $tenant['slug']);

        return $next($request);
    }

    private function isExempt(Request $request): bool
    {
        if ($request->isMethod('OPTIONS')) {
            return true;
        }

        return $request->is(
            'api/health',
            'up',
            'api/docs',
            'api/docs/*',
            'docs',
            'docs/*',
            'api/v1/tenants',
            'api/v1/tenants/*',
            'api/v1/platform',
            'api/v1/platform/*',
            'api/v1/internal',
            'api/v1/internal/*',
        );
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

        $reserved = config('gateway.reserved_subdomains', ['www', 'api', 'admin', 'localhost']);
        if (! is_array($reserved)) {
            $reserved = ['www', 'api', 'admin', 'localhost'];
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
