<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateInternalServiceTokenMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) (config('payments.internal_token') ?: config('services_internal.internal_token', ''));
        $provided = (string) $request->header('X-Internal-Service-Token', '');

        if ($expected === '' || $provided === '' || ! hash_equals($expected, $provided)) {
            throw new DomainException(
                message: 'Missing or invalid internal service token.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/forbidden-internal-access',
                title: 'Forbidden',
            );
        }

        return $next($request);
    }
}
