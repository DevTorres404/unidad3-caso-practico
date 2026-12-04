<?php

use App\Exceptions\ProblemDetailsRenderer;
use App\Http\Middleware\BlockInternalRoutesMiddleware;
use App\Http\Middleware\CorrelationIdMiddleware;
use App\Http\Middleware\EnsureCustomerRoleMiddleware;
use App\Http\Middleware\ForceJsonResponseMiddleware;
use App\Http\Middleware\RequestLoggingMiddleware;
use App\Http\Middleware\ResolveTenantMiddleware;
use App\Http\Middleware\SimulatedBearerAuthMiddleware;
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
        $middleware->prepend(ForceJsonResponseMiddleware::class);
        $middleware->prepend(RequestLoggingMiddleware::class);
        $middleware->prepend(CorrelationIdMiddleware::class);
        $middleware->alias([
            'block.internal' => BlockInternalRoutesMiddleware::class,
            'tenant.resolve' => ResolveTenantMiddleware::class,
            'simulated.auth' => SimulatedBearerAuthMiddleware::class,
            'role.customer' => EnsureCustomerRoleMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(fn (Throwable $e, Request $request) => ProblemDetailsRenderer::render($e, $request));
    })
    ->create();
