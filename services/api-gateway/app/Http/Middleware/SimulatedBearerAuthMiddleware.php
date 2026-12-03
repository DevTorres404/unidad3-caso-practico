<?php
namespace App\Http\Middleware;
use App\Services\AuthService;
use App\Exceptions\DomainException;
use Illuminate\Http\Request;
use Closure;
class SimulatedBearerAuthMiddleware {
    public function __construct(private readonly AuthService $auth) {}
    public function handle(Request $request, Closure $next) {
        foreach (['X-User-Id','X-User-Role','X-Internal-Service-Token'] as $header) $request->headers->remove($header);
        $path = $request->path();
        $public = $request->method() === 'OPTIONS' || $path === 'api/v1/auth/login' || $path === 'api/v1/auth/register' || str_starts_with($path, 'api/v1/internal')
            || ($request->method() === 'GET' && preg_match('#^api/v1/events(?:/[0-9a-fA-F-]{36}(?:/(?:sections|seats|availability/summary))?)?$#D', $path));
        if (! $public) {
            $user = $this->auth->user($request->bearerToken());
            $request->attributes->set('auth_user', $user);
            $request->attributes->set('auth_user_id', $user['id']);
            $request->headers->set('X-User-Id', $user['id']);
            $request->headers->set('X-User-Role', $user['role']);
            if (! in_array($request->method(), ['GET','OPTIONS'], true) && str_starts_with($path, 'api/v1/events') && $user['role'] !== 'ADMIN') {
                throw new DomainException('Solo ADMIN puede administrar eventos y localidades.', 403);
            }
        }
        return $next($request);
    }
}
