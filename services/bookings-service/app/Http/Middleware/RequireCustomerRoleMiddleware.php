<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireCustomerRoleMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $role = strtoupper(trim((string) ($request->attributes->get('auth_user_role') ?? $request->header('X-User-Role', ''))));

        if ($role !== 'USER') {
            throw new DomainException(
                message: 'Accounts with ADMIN or SUPER_ADMIN roles are not permitted to purchase, reserve, cancel, or pay for tickets.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/role-forbidden-purchase',
                title: 'Role Forbidden Purchase',
            );
        }

        return $next($request);
    }
}
