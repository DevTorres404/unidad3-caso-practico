<?php
use App\Exceptions\ProblemDetailsRenderer;
use App\Http\Middleware\{CorrelationIdMiddleware, RequestLoggingMiddleware, ForceJsonResponseMiddleware, SimulatedBearerAuthMiddleware, BlockInternalRoutesMiddleware};
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\{Exceptions, Middleware};
use Illuminate\Http\Request;
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(ForceJsonResponseMiddleware::class);
        $middleware->prepend(RequestLoggingMiddleware::class);
        $middleware->prepend(CorrelationIdMiddleware::class);
        $middleware->alias(['simulated.auth' => SimulatedBearerAuthMiddleware::class, 'block.internal' => BlockInternalRoutesMiddleware::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(fn (Throwable $e, Request $request) => ProblemDetailsRenderer::render($e, $request));
    })->create();
