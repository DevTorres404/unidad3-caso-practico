<?php

namespace Tests\Feature;

use App\Http\Middleware\CorrelationIdMiddleware;
use App\Http\Middleware\ForceJsonResponseMiddleware;
use App\Http\Middleware\RequestLoggingMiddleware;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class GatewayTest extends TestCase
{
    private const LUNA_TENANT_ID = '10000000-0000-4000-8000-000000000001';

    private const LUNA_SLUG = 'luna-live';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Http::preventStrayRequests();
    }

    private function login(string $email = 'user1@luna-live.test', string $tenantSlug = self::LUNA_SLUG): string
    {
        return (string) $this->withHeaders(['X-Tenant-Slug' => $tenantSlug])
            ->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'password'])
            ->assertOk()
            ->json('token');
    }

    public function test_login_me_expiry_and_invalid_credentials(): void
    {
        $headers = ['X-Tenant-Slug' => self::LUNA_SLUG];

        $this->withHeaders($headers)
            ->postJson('/api/v1/auth/login', ['email' => 'user1@luna-live.test', 'password' => 'wrong'])
            ->assertUnauthorized();

        $this->withHeaders($headers)
            ->postJson('/api/v1/auth/login', [])
            ->assertUnprocessable();

        $token = $this->login();
        $this->withHeaders($headers)
            ->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('email', 'user1@luna-live.test')
            ->assertJsonPath('tenant_id', self::LUNA_TENANT_ID)
            ->assertJsonPath('tenant_slug', self::LUNA_SLUG);

        $this->travel(3601)->seconds();

        $this->withHeaders($headers)
            ->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
    }

    public function test_register_creates_user_auto_logs_in_and_rejects_duplicate_email(): void
    {
        $headers = ['X-Tenant-Slug' => self::LUNA_SLUG];

        $this->withHeaders($headers)->postJson('/api/v1/auth/register', [
            'name' => 'A',
            'email' => 'not-an-email',
            'password' => 'short',
            'password_confirmation' => 'different',
        ])->assertUnprocessable();

        $res = $this->withHeaders($headers)->postJson('/api/v1/auth/register', [
            'name' => 'Maria Gomez',
            'email' => 'Maria.Gomez@Ticketing.Test',
            'password' => 'secreto123',
            'password_confirmation' => 'secreto123',
            'role' => 'ADMIN',
        ])->assertCreated()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.name', 'Maria Gomez')
            ->assertJsonPath('user.email', 'maria.gomez@ticketing.test')
            ->assertJsonPath('user.role', 'USER')
            ->assertJsonPath('user.tenant_id', self::LUNA_TENANT_ID)
            ->assertJsonPath('user.tenant_slug', self::LUNA_SLUG);

        $token = (string) $res->json('token');
        $this->assertNotEmpty($token);

        $this->withHeaders($headers)->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('email', 'maria.gomez@ticketing.test')
            ->assertJsonPath('role', 'USER')
            ->assertJsonPath('tenant_id', self::LUNA_TENANT_ID)
            ->assertJsonPath('tenant_slug', self::LUNA_SLUG);

        $this->withHeaders($headers)->postJson('/api/v1/auth/login', [
            'email' => 'maria.gomez@ticketing.test',
            'password' => 'secreto123',
        ])->assertOk()
            ->assertJsonPath('user.role', 'USER')
            ->assertJsonPath('user.tenant_id', self::LUNA_TENANT_ID);

        $this->withHeaders($headers)->postJson('/api/v1/auth/register', [
            'name' => 'Another Maria',
            'email' => 'maria.gomez@ticketing.test',
            'password' => 'secreto123',
            'password_confirmation' => 'secreto123',
        ])->assertStatus(409);
    }

    public function test_internal_routes_are_never_proxied(): void
    {
        // Internal routes must return 403 even without X-Tenant-Slug because block.internal runs first.
        $this->getJson('/api/v1/internal/bookings/'.Str::uuid())->assertForbidden();
        $this->withHeaders(['X-Tenant-Slug' => self::LUNA_SLUG])
            ->withToken($this->login())
            ->postJson('/api/v1/internal/seats/reserve')
            ->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_proxy_strips_forged_identity_and_propagates_tenant_correlation_and_idempotency(): void
    {
        Http::fake(['*' => Http::response(['data' => ['id' => 'booking']], 201)]);

        $token = $this->login();
        $correlation = (string) Str::uuid();

        $this->withToken($token)
            ->withHeaders([
                'X-Tenant-Slug' => self::LUNA_SLUG,
                'X-Tenant-Id' => '99999999-9999-4999-8999-999999999999',
                'X-User-Id' => 'attacker',
                'X-User-Role' => 'ADMIN',
                'X-Internal-Service-Token' => 'forged',
                'X-Correlation-Id' => $correlation,
                'Idempotency-Key' => 'booking-001',
            ])
            ->postJson('/api/v1/bookings', ['event_id' => (string) Str::uuid(), 'seat_ids' => [(string) Str::uuid()]])
            ->assertCreated()
            ->assertHeader('X-Correlation-Id', $correlation);

        Http::assertSent(fn ($request) => $request->hasHeader('X-User-Id', '10000000-0000-4000-8000-000000000102')
            && $request->hasHeader('X-User-Role', 'USER')
            && $request->hasHeader('X-Tenant-Id', self::LUNA_TENANT_ID)
            && $request->hasHeader('X-Tenant-Slug', self::LUNA_SLUG)
            && ! $request->hasHeader('X-Internal-Service-Token')
            && $request->hasHeader('Idempotency-Key', 'booking-001')
            && $request->hasHeader('X-Correlation-Id', $correlation));
    }

    public function test_public_catalog_does_not_forward_user_headers_and_admin_is_required_for_mutations(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->withHeaders([
            'X-Tenant-Slug' => self::LUNA_SLUG,
            'X-User-Id' => 'forged',
            'X-User-Role' => 'ADMIN',
        ])->getJson('/api/v1/events?q=show')->assertOk();

        Http::assertSent(fn ($request) => ! $request->hasHeader('X-User-Id')
            && $request->hasHeader('X-Tenant-Id', self::LUNA_TENANT_ID)
            && str_contains($request->url(), 'q=show'));

        $this->withHeaders(['X-Tenant-Slug' => self::LUNA_SLUG])
            ->withToken($this->login())
            ->postJson('/api/v1/events', [])
            ->assertForbidden()
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        $this->withHeaders(['X-Tenant-Slug' => self::LUNA_SLUG])
            ->withToken($this->login('admin@luna-live.test'))
            ->postJson('/api/v1/events', [])
            ->assertOk();
    }

    public function test_connection_failure_and_downstream_problem_headers(): void
    {
        $headers = ['X-Tenant-Slug' => self::LUNA_SLUG];

        Http::fake(['*' => Http::response(json_encode(['status' => 503]), 503, ['Retry-After' => '3', 'Content-Type' => 'application/problem+json'])]);
        $this->withHeaders($headers)
            ->getJson('/api/v1/events')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '3')
            ->assertHeader('Content-Type', 'application/problem+json');

        Http::swap(new Factory());
        Http::fake(['*' => Http::failedConnection()]);
        $this->withHeaders($headers)
            ->getJson('/api/v1/events')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '2');
    }

    public function test_aggregated_openapi_exposes_public_contracts_and_excludes_internal_routes(): void
    {
        $spec = $this->getJson('/docs')->assertOk()->assertJsonPath('openapi', '3.1.0')->json();
        $this->assertArrayHasKey('/api/v1/payments', $spec['paths']);
        $this->assertArrayHasKey('/api/v1/bookings', $spec['paths']);
        foreach (array_keys($spec['paths']) as $path) {
            $this->assertStringNotContainsString('/internal/', $path);
        }
    }

    public function test_documentation_ui_and_gateway_middleware_order(): void
    {
        $this->get('/api/docs')->assertOk()->assertSee('SwaggerUIBundle', false);

        $globals = $this->app->make(Kernel::class)->getGlobalMiddleware();
        $this->assertSame([
            CorrelationIdMiddleware::class,
            RequestLoggingMiddleware::class,
            ForceJsonResponseMiddleware::class,
        ], array_slice($globals, 0, 3));

        $bookingRoute = $this->app['router']->getRoutes()->match(Request::create('/api/v1/bookings', 'POST'));
        $this->assertSame(['api', 'block.internal', 'tenant.resolve', 'simulated.auth', 'role.customer'], $bookingRoute->gatherMiddleware());

        $cancelRoute = $this->app['router']->getRoutes()->match(Request::create('/api/v1/bookings/'.Str::uuid().'/cancel', 'POST'));
        $this->assertSame(['api', 'block.internal', 'tenant.resolve', 'simulated.auth', 'role.customer'], $cancelRoute->gatherMiddleware());

        $paymentRoute = $this->app['router']->getRoutes()->match(Request::create('/api/v1/payments', 'POST'));
        $this->assertSame(['api', 'block.internal', 'tenant.resolve', 'simulated.auth', 'role.customer'], $paymentRoute->gatherMiddleware());

        $eventsRoute = $this->app['router']->getRoutes()->match(Request::create('/api/v1/events', 'GET'));
        $this->assertSame(['api', 'block.internal', 'tenant.resolve', 'simulated.auth'], $eventsRoute->gatherMiddleware());
    }
}
