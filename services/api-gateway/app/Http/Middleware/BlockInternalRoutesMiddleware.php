<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class BlockInternalRoutesMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/v1/internal', 'api/v1/internal/*')) {
            throw new DomainException(
                message: 'Internal routes are not publicly accessible.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/internal-route-forbidden',
                title: 'Forbidden',
            );
        }

        return $next($request);
    }
}
