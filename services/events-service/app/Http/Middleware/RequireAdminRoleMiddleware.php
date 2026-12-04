<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireAdminRoleMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $role = strtoupper(trim((string) ($request->attributes->get('auth_user_role') ?? $request->header('X-User-Role', ''))));

        if ($role !== 'ADMIN') {
            throw new DomainException(
                message: 'Only tenant ADMIN accounts are permitted to access this resource.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/role-forbidden',
                title: 'Role Forbidden',
            );
        }

        return $next($request);
    }
}
