<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RequireUserContextMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $userId = trim((string) $request->header('X-User-Id', ''));
        if ($userId === '' || ! Str::isUuid($userId)) {
            throw new DomainException(
                message: 'Missing or invalid authenticated user context (X-User-Id).',
                statusCode: 401,
                errorType: 'https://ticketing.local/errors/unauthorized',
                title: 'Unauthorized',
            );
        }

        $role = strtoupper(trim((string) $request->header('X-User-Role', 'USER')));
        $request->attributes->set('auth_user_id', $userId);
        $request->attributes->set('auth_user_role', $role);

        return $next($request);
    }
}
