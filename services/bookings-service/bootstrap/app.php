<?php

use App\Exceptions\ProblemDetailsRenderer;
use App\Http\Middleware\CorrelationIdMiddleware;
use App\Http\Middleware\EnsureResourceOwnerMiddleware;
use App\Http\Middleware\ForceJsonResponseMiddleware;
use App\Http\Middleware\IdempotencyKeyMiddleware;
use App\Http\Middleware\RequestLoggingMiddleware;
use App\Http\Middleware\RequireAdminRoleMiddleware;
use App\Http\Middleware\RequireCustomerRoleMiddleware;
use App\Http\Middleware\RequireTenantContextMiddleware;
use App\Http\Middleware\RequireUserContextMiddleware;
use App\Http\Middleware\ValidateInternalServiceTokenMiddleware;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Order per design.md §4.2: CorrelationId -> RequestLogging -> ForceJsonResponse
        $middleware->prepend(ForceJsonResponseMiddleware::class);
        $middleware->prepend(RequestLoggingMiddleware::class);
        $middleware->prepend(CorrelationIdMiddleware::class);

        $middleware->alias([
            'internal.token' => ValidateInternalServiceTokenMiddleware::class,
            'tenant.context' => RequireTenantContextMiddleware::class,
            'user.context' => RequireUserContextMiddleware::class,
            'role.customer' => RequireCustomerRoleMiddleware::class,
            'role.admin' => RequireAdminRoleMiddleware::class,
            'idempotency' => IdempotencyKeyMiddleware::class,
            'resource.owner' => EnsureResourceOwnerMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return ProblemDetailsRenderer::render($e, $request);
            }

            return null;
        });
    })->create();
