<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\{Cache, Http};
use Illuminate\Support\Str;
use Tests\TestCase;

class GatewayTest extends TestCase {
    protected function setUp(): void {
        parent::setUp(); Cache::flush(); $this->seed(); Http::preventStrayRequests();
    }
    private function login(string $email = 'user1@ticketing.test'): string {
        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'password'])->assertOk()->json('token');
    }
    public function test_login_me_expiry_and_invalid_credentials(): void {
        $this->postJson('/api/v1/auth/login', ['email' => 'user1@ticketing.test', 'password' => 'wrong'])->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', [])->assertUnprocessable();
        $token = $this->login();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('email', 'user1@ticketing.test');
        $this->travel(3601)->seconds();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }
    public function test_register_creates_user_auto_logs_in_and_rejects_duplicate_email(): void {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'A',
            'email' => 'not-an-email',
            'password' => 'short',
            'password_confirmation' => 'different',
        ])->assertUnprocessable();

        $res = $this->postJson('/api/v1/auth/register', [
            'name' => 'María Gómez',
            'email' => 'Maria.Gomez@Ticketing.Test',
            'password' => 'secreto123',
            'password_confirmation' => 'secreto123',
            'role' => 'ADMIN',
        ])->assertCreated()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.name', 'María Gómez')
            ->assertJsonPath('user.email', 'maria.gomez@ticketing.test')
            ->assertJsonPath('user.role', 'USER');

        $token = $res->json('token');
        $this->assertNotEmpty($token);

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('email', 'maria.gomez@ticketing.test')
            ->assertJsonPath('role', 'USER');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'maria.gomez@ticketing.test',
            'password' => 'secreto123',
        ])->assertOk()->assertJsonPath('user.role', 'USER');

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Otra María',
            'email' => 'maria.gomez@ticketing.test',
            'password' => 'secreto123',
            'password_confirmation' => 'secreto123',
        ])->assertStatus(409);
    }
    public function test_internal_routes_are_never_proxied(): void {
        $this->getJson('/api/v1/internal/bookings/'.Str::uuid())->assertForbidden();
        $this->withToken($this->login())->postJson('/api/v1/internal/seats/reserve')->assertForbidden();
        Http::assertNothingSent();
    }
    public function test_proxy_strips_forged_identity_and_propagates_correlation_and_idempotency(): void {
        Http::fake(['*' => Http::response(['data' => ['id' => 'booking']], 201)]);
        $token = $this->login(); $correlation = (string) Str::uuid();
        $this->withToken($token)->withHeaders(['X-User-Id' => 'attacker', 'X-User-Role' => 'ADMIN', 'X-Internal-Service-Token' => 'forged', 'X-Correlation-Id' => $correlation, 'Idempotency-Key' => 'booking-001'])
            ->postJson('/api/v1/bookings', ['event_id' => (string) Str::uuid(), 'seat_ids' => [(string) Str::uuid()]])->assertCreated()->assertHeader('X-Correlation-Id', $correlation);
        Http::assertSent(fn ($request) => $request->hasHeader('X-User-Id', '00000000-0000-4000-8000-000000000002')
            && $request->hasHeader('X-User-Role', 'USER') && ! $request->hasHeader('X-Internal-Service-Token')
            && $request->hasHeader('Idempotency-Key', 'booking-001') && $request->hasHeader('X-Correlation-Id', $correlation));
    }
    public function test_public_catalog_does_not_forward_user_headers_and_admin_is_required_for_mutations(): void {
        Http::fake(['*' => Http::response(['data' => []])]);
        $this->withHeaders(['X-User-Id' => 'forged', 'X-User-Role' => 'ADMIN'])->getJson('/api/v1/events?q=show')->assertOk();
        Http::assertSent(fn ($request) => ! $request->hasHeader('X-User-Id') && str_contains($request->url(), 'q=show'));
        $this->withToken($this->login())->postJson('/api/v1/events', [])->assertForbidden();
        $this->withToken($this->login('admin@ticketing.test'))->postJson('/api/v1/events', [])->assertOk();
    }
    public function test_connection_failure_and_downstream_problem_headers(): void {
        Http::fake(['*' => Http::response(json_encode(['status' => 503]), 503, ['Retry-After' => '3', 'Content-Type' => 'application/problem+json'])]);
        $this->getJson('/api/v1/events')->assertStatus(503)->assertHeader('Retry-After', '3')->assertHeader('Content-Type', 'application/problem+json');
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::failedConnection()]);
        $this->getJson('/api/v1/events')->assertStatus(503)->assertHeader('Retry-After', '2');
    }
    public function test_aggregated_openapi_exposes_public_contracts_and_excludes_internal_routes(): void {
        $spec = $this->getJson('/docs')->assertOk()->assertJsonPath('openapi', '3.1.0')->json();
        $this->assertArrayHasKey('/api/v1/payments', $spec['paths']);
        $this->assertArrayHasKey('/api/v1/bookings', $spec['paths']);
        foreach (array_keys($spec['paths']) as $path) $this->assertStringNotContainsString('/internal/', $path);
    }
    public function test_documentation_ui_and_gateway_middleware_order(): void
    {
        $this->get('/api/docs')->assertOk()->assertSee('SwaggerUIBundle', false);
        $globals = $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->getGlobalMiddleware();
        $this->assertSame([
            \App\Http\Middleware\CorrelationIdMiddleware::class,
            \App\Http\Middleware\RequestLoggingMiddleware::class,
            \App\Http\Middleware\ForceJsonResponseMiddleware::class,
        ], array_slice($globals, 0, 3));
        $route = $this->app['router']->getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/bookings', 'POST'));
        $this->assertSame(['api','simulated.auth','block.internal'], $route->gatherMiddleware());
    }
}
