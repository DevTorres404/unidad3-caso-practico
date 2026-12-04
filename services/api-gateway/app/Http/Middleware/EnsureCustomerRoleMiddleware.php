<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerRoleMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $role = strtoupper((string) ($request->attributes->get('auth_user_role') ?? $request->header('X-User-Role', '')));

        if ($role !== 'USER') {
            throw new DomainException(
                message: 'Accounts with ADMIN or SUPER_ADMIN role are not allowed to book, cancel, or pay for tickets.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/role-forbidden-purchase',
                title: 'Role Forbidden Purchase',
            );
        }

        return $next($request);
    }
}
