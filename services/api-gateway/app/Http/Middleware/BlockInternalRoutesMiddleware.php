<?php
namespace App\Http\Middleware;
use App\Exceptions\DomainException;
use Illuminate\Http\Request;
use Closure;
class BlockInternalRoutesMiddleware {
    public function handle(Request $request, Closure $next) {
        if ($request->is('api/v1/internal', 'api/v1/internal/*')) throw new DomainException('Las rutas internas no son públicas.', 403);
        return $next($request);
    }
}
