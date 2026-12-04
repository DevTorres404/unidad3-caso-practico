<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use App\Services\AuthService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SimulatedBearerAuthMiddleware
{
    private const UUID_PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        private readonly AuthService $auth,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        foreach (['X-User-Id', 'X-User-Role', 'X-Internal-Service-Token'] as $header) {
            $request->headers->remove($header);
        }

        $path = ltrim($request->decodedPath(), '/');
        if ($this->isPublicRoute($request, $path)) {
            return $next($request);
        }

        $user = $this->auth->resolveToken($request->bearerToken());
        $role = strtoupper((string) ($user['role'] ?? ''));

        if ($path === 'api/v1/auth/me' && in_array($request->method(), ['GET', 'HEAD'], true)) {
            $this->attachIdentity($request, $user, $role);

            return $next($request);
        }

        $isPlatformRoute = $path === 'api/v1/platform' || str_starts_with($path, 'api/v1/platform/');
        if ($isPlatformRoute) {
            if ($role !== 'SUPER_ADMIN') {
                throw new DomainException(
                    message: 'The authenticated role is not allowed to access platform administration routes.',
                    statusCode: 403,
                    errorType: 'https://ticketing.local/errors/role-forbidden',
                    title: 'Role Forbidden',
                );
            }

            $this->attachIdentity($request, $user, $role);

            return $next($request);
        }

        $isPurchaseRoute = $this->isPurchaseRoute($request, $path);
        $isTenantAdminRoute = $this->isTenantAdminRoute($request, $path);

        if ($role === 'SUPER_ADMIN') {
            if ($isPurchaseRoute) {
                throw new DomainException(
                    message: 'Accounts with ADMIN or SUPER_ADMIN role are not allowed to book, cancel, or pay for tickets.',
                    statusCode: 403,
                    errorType: 'https://ticketing.local/errors/role-forbidden-purchase',
                    title: 'Role Forbidden Purchase',
                );
            }

            if ($isTenantAdminRoute) {
                throw new DomainException(
                    message: 'Only a tenant ADMIN may access tenant administration or event management routes.',
                    statusCode: 403,
                    errorType: 'https://ticketing.local/errors/role-forbidden',
                    title: 'Role Forbidden',
                );
            }

            throw new DomainException(
                message: 'The authentication token does not belong to the requested tenant.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/tenant-mismatch',
                title: 'Tenant Mismatch',
            );
        }

        if ($isPurchaseRoute && $role !== 'USER') {
            throw new DomainException(
                message: 'Accounts with ADMIN or SUPER_ADMIN role are not allowed to book, cancel, or pay for tickets.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/role-forbidden-purchase',
                title: 'Role Forbidden Purchase',
            );
        }

        if ($isTenantAdminRoute && $role !== 'ADMIN') {
            throw new DomainException(
                message: 'Only a tenant ADMIN may access tenant administration or event management routes.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/role-forbidden',
                title: 'Role Forbidden',
            );
        }

        $resolvedTenantId = (string) ($request->attributes->get('resolved_tenant_id') ?? '');

        if ($role === 'ADMIN') {
            $userTenantId = $user['tenant_id'] ?? null;
            if ($resolvedTenantId !== '' && $userTenantId !== $resolvedTenantId) {
                throw new DomainException(
                    message: 'The authentication token does not belong to the requested tenant.',
                    statusCode: 403,
                    errorType: 'https://ticketing.local/errors/tenant-mismatch',
                    title: 'Tenant Mismatch',
                );
            }
        }

        // USER role is global (tenant_id === null) and permitted across any ACTIVE tenant.
        $this->attachIdentity($request, $user, $role);

        return $next($request);
    }

    private function isPublicRoute(Request $request, string $path): bool
    {
        if ($request->isMethod('OPTIONS')) {
            return true;
        }

        if (in_array($path, ['api/v1/auth/login', 'api/v1/auth/register', 'api/v1/platform/auth/login'], true)) {
            return true;
        }

        if ($path === 'api/v1/internal' || str_starts_with($path, 'api/v1/internal/')) {
            return true;
        }

        $isReadMethod = in_array($request->method(), ['GET', 'HEAD'], true);

        if ($isReadMethod && ($path === 'api/v1/tenants' || (bool) preg_match('#^api/v1/tenants/[^/]+$#D', $path))) {
            return true;
        }

        if (
            $isReadMethod
            && (bool) preg_match('#^api/v1/events(?:/'.self::UUID_PATTERN.'(?:/(?:sections|seats|availability/summary))?)?$#D', $path)
        ) {
            return true;
        }

        return false;
    }

    private function isPurchaseRoute(Request $request, string $path): bool
    {
        return $request->isMethod('POST')
            && (bool) preg_match('#^api/v1/(?:bookings(?:/'.self::UUID_PATTERN.'/cancel)?|payments)$#D', $path);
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

    /**
     * @param  array<string, mixed>  $user
     */
    private function attachIdentity(Request $request, array $user, string $role): void
    {
        $request->attributes->set('auth_user', $user);
        $request->attributes->set('auth_user_id', (string) $user['id']);
        $request->attributes->set('auth_user_role', $role);
        $request->headers->set('X-User-Id', (string) $user['id']);
        $request->headers->set('X-User-Role', $role);
    }
}
