<?php

namespace Tests\Feature;

use App\Services\TenantRegistryService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantGatewayTest extends TestCase
{
    private const LUNA_ID = '10000000-0000-4000-8000-000000000001';

    private const ARENA_ID = '20000000-0000-4000-8000-000000000002';

    private const SUSPENDED_ID = '30000000-0000-4000-8000-000000000003';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Http::preventStrayRequests();
    }

    private function loginTenant(string $slug, string $email, string $password = 'password'): string
    {
        return (string) $this->withHeaders(['X-Tenant-Slug' => $slug])
            ->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password])
            ->assertOk()
            ->json('token');
    }

    private function loginPlatform(string $email = 'superadmin@platform.local', string $password = 'password'): string
    {
        return (string) $this->postJson('/api/v1/platform/auth/login', [
            'email' => $email,
            'password' => $password,
        ])->assertOk()->json('token');
    }

    public function test_resolves_tenant_by_header_and_strips_forged_tenant_id(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->withHeaders([
            'X-Tenant-Slug' => 'luna-live',
            'X-Tenant-Id' => self::ARENA_ID,
        ])->getJson('/api/v1/events')->assertOk();

        Http::assertSent(fn ($request) => $request->hasHeader('X-Tenant-Id', self::LUNA_ID)
            && $request->hasHeader('X-Tenant-Slug', 'luna-live'));
    }

    public function test_resolves_tenant_by_host_subdomain_and_ignores_reserved_subdomains(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->getJson('http://luna-live.localhost/api/v1/events')->assertOk();
        Http::assertSent(fn ($request) => $request->hasHeader('X-Tenant-Id', self::LUNA_ID)
            && $request->hasHeader('X-Tenant-Slug', 'luna-live'));

        Http::swap(new Factory());
        Http::fake(['*' => Http::response(['data' => []])]);

        $this->getJson('http://arena-pro.ticketing.local/api/v1/events')->assertOk();
        Http::assertSent(fn ($request) => $request->hasHeader('X-Tenant-Id', self::ARENA_ID)
            && $request->hasHeader('X-Tenant-Slug', 'arena-pro'));

        // Reserved subdomains without X-Tenant-Slug enter marketplace for GET /events,
        // while non-marketplace tenant-scoped routes without deducible context fail with tenant-required.
        $this->getJson('http://www.localhost/api/v1/bookings')
            ->assertStatus(400)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-required')
            ->assertJsonPath('title', 'Tenant Required');

        $this->getJson('http://api.ticketing.local/api/v1/bookings')
            ->assertStatus(400)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-required');

        $this->getJson('http://platform.ticketing.local/api/v1/bookings')
            ->assertStatus(400)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-required');

        // Reserved subdomain WITH valid X-Tenant-Slug resolves cleanly.
        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->getJson('http://api.localhost/api/v1/events')
            ->assertOk();
    }

    public function test_rejects_missing_conflicting_unknown_and_suspended_tenants_with_rfc7807(): void
    {
        app(TenantRegistryService::class)->create([
            'id' => self::SUSPENDED_ID,
            'slug' => 'suspended-demo',
            'name' => 'Suspended Demo Org',
            'status' => TenantRegistryService::STATUS_SUSPENDED,
        ]);

        // Missing tenant context on non-marketplace route without resource ID -> 400 tenant-required
        $this->getJson('/api/v1/bookings')
            ->assertStatus(400)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-required')
            ->assertJsonPath('title', 'Tenant Required')
            ->assertJsonStructure(['type', 'title', 'status', 'detail', 'instance', 'correlation_id']);

        // Conflicting subdomain and header -> 400 tenant-header-conflict
        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->getJson('http://arena-pro.localhost/api/v1/events')
            ->assertStatus(400)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-header-conflict')
            ->assertJsonPath('title', 'Tenant Header Conflict');

        // Matching subdomain and header -> allowed
        Http::fake(['*' => Http::response(['data' => []])]);
        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->getJson('http://luna-live.localhost/api/v1/events')
            ->assertOk();

        // Unknown tenant -> 404 tenant-not-found
        $this->withHeaders(['X-Tenant-Slug' => 'unknown-org'])
            ->getJson('http://localhost/api/v1/events')
            ->assertStatus(404)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-not-found')
            ->assertJsonPath('title', 'Tenant Not Found');

        // Suspended tenant -> 403 tenant-suspended
        $this->withHeaders(['X-Tenant-Slug' => 'suspended-demo'])
            ->getJson('http://localhost/api/v1/events')
            ->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-suspended')
            ->assertJsonPath('title', 'Tenant Suspended');
    }

    public function test_unified_registration_uses_global_email_namespace_and_rejects_duplicates(): void
    {
        $reg = $this->postJson('/api/v1/auth/register', [
            'name' => 'Global Buyer',
            'email' => 'shared@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
            ->assertCreated()
            ->assertJsonPath('user.role', 'USER')
            ->assertJsonPath('user.tenant_id', null)
            ->assertJsonPath('user.tenant_slug', null);

        $token = (string) $reg->json('token');
        $this->assertNotNull(Cache::get('gateway:user:shared@example.test'));
        $this->assertNotNull(Cache::get('gateway:token:'.hash('sha256', $token)));

        // Duplicate registration returns 409 email-already-registered regardless of X-Tenant-Slug
        $this->withHeaders(['X-Tenant-Slug' => 'arena-pro'])
            ->postJson('/api/v1/auth/register', [
                'name' => 'Duplicate Buyer',
                'email' => 'shared@example.test',
                'password' => 'different456',
                'password_confirmation' => 'different456',
            ])
            ->assertStatus(409)
            ->assertJsonPath('type', 'https://ticketing.local/errors/email-already-registered');

        $this->postJson('/api/v1/auth/login', ['email' => 'shared@example.test', 'password' => 'different456'])
            ->assertUnauthorized();

        $this->postJson('/api/v1/auth/login', ['email' => 'shared@example.test', 'password' => 'password123'])
            ->assertOk()
            ->assertJsonPath('user.role', 'USER')
            ->assertJsonPath('user.tenant_id', null);
    }

    public function test_rejects_cross_tenant_admin_and_super_admin_token_reuse_while_allowing_global_user(): void
    {
        $lunaUserToken = $this->loginTenant('luna-live', 'user1@luna-live.test');
        $lunaAdminToken = $this->loginTenant('luna-live', 'admin@luna-live.test');
        $superAdminToken = $this->loginPlatform();

        // ADMIN of luna-live cannot operate on arena-pro
        $this->withHeaders(['X-Tenant-Slug' => 'arena-pro'])
            ->withToken($lunaAdminToken)
            ->postJson('/api/v1/events', ['title' => 'Injected'])
            ->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-mismatch')
            ->assertJsonPath('title', 'Tenant Mismatch');

        $this->withHeaders(['X-Tenant-Slug' => 'arena-pro'])
            ->withToken($lunaAdminToken)
            ->getJson('/api/v1/admin/bookings')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-mismatch');

        // SUPER_ADMIN cannot operate tenant-scoped operational routes
        $this->withHeaders(['X-Tenant-Slug' => 'arena-pro'])
            ->withToken($superAdminToken)
            ->getJson('/api/v1/bookings/'.Str::uuid())
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-mismatch');

        Http::assertNothingSent();

        // Global USER CAN operate on arena-pro without tenant-mismatch
        Http::fake(['*' => Http::response(['data' => ['id' => 'booking-arena']], 201)]);
        $this->withHeaders(['X-Tenant-Slug' => 'arena-pro'])
            ->withToken($lunaUserToken)
            ->postJson('/api/v1/bookings', ['event_id' => (string) Str::uuid(), 'seat_ids' => [(string) Str::uuid()]])
            ->assertCreated();
    }

    public function test_blocks_purchase_mutations_for_admin_and_super_admin_with_role_forbidden_purchase(): void
    {
        $lunaAdminToken = $this->loginTenant('luna-live', 'admin@luna-live.test');
        $superAdminToken = $this->loginPlatform();
        $bookingId = (string) Str::uuid();

        foreach ([$lunaAdminToken, $superAdminToken] as $token) {
            $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
                ->withToken($token)
                ->postJson('/api/v1/bookings', ['event_id' => (string) Str::uuid(), 'seat_ids' => [(string) Str::uuid()]])
                ->assertStatus(403)
                ->assertHeader('Content-Type', 'application/problem+json')
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden-purchase')
                ->assertJsonPath('title', 'Role Forbidden Purchase');

            $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
                ->withToken($token)
                ->postJson("/api/v1/bookings/{$bookingId}/cancel")
                ->assertStatus(403)
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden-purchase');

            $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
                ->withToken($token)
                ->postJson('/api/v1/payments', ['booking_id' => $bookingId])
                ->assertStatus(403)
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden-purchase');
        }

        Http::assertNothingSent();
    }

    public function test_enforces_strict_role_separation_for_admin_and_platform_routes(): void
    {
        $lunaUserToken = $this->loginTenant('luna-live', 'user1@luna-live.test');
        $lunaAdminToken = $this->loginTenant('luna-live', 'admin@luna-live.test');
        $superAdminToken = $this->loginPlatform();
        $eventId = (string) Str::uuid();

        // USER cannot access tenant admin or platform routes
        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->withToken($lunaUserToken)
            ->getJson('/api/v1/admin/bookings')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->withToken($lunaUserToken)
            ->getJson("/api/v1/admin/events/{$eventId}/tickets")
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        $this->withToken($lunaUserToken)
            ->getJson('/api/v1/platform/tenants')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        // ADMIN cannot access platform routes
        $this->withToken($lunaAdminToken)
            ->getJson('/api/v1/platform/tenants')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        $this->withToken($lunaAdminToken)
            ->getJson('/api/v1/platform/metrics/overview')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        // SUPER_ADMIN cannot operate tenant admin or event mutation routes
        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->withToken($superAdminToken)
            ->getJson('/api/v1/admin/bookings')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->withToken($superAdminToken)
            ->postJson('/api/v1/events', ['title' => 'Not Allowed'])
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        Http::assertNothingSent();

        // Tenant ADMIN CAN access /api/v1/admin/bookings and /api/v1/admin/events/{eventId}/tickets routed to bookings-service
        Http::fake([
            'http://bookings-service:8000/api/v1/admin/bookings*' => Http::response(['data' => [], 'meta' => ['total' => 0]]),
            "http://bookings-service:8000/api/v1/admin/events/{$eventId}/tickets*" => Http::response(['event_id' => $eventId, 'data' => []]),
        ]);

        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->withToken($lunaAdminToken)
            ->getJson('/api/v1/admin/bookings?status=CONFIRMED')
            ->assertOk();

        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->withToken($lunaAdminToken)
            ->getJson("/api/v1/admin/events/{$eventId}/tickets")
            ->assertOk();

        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'http://bookings-service:8000/api/v1/admin/bookings')
            && $request->hasHeader('X-Tenant-Id', self::LUNA_ID)
            && $request->hasHeader('X-Tenant-Slug', 'luna-live')
            && $request->hasHeader('X-User-Role', 'ADMIN'));

        Http::assertSent(fn ($request) => str_starts_with($request->url(), "http://bookings-service:8000/api/v1/admin/events/{$eventId}/tickets")
            && $request->hasHeader('X-Tenant-Id', self::LUNA_ID)
            && $request->hasHeader('X-User-Role', 'ADMIN'));
    }

    public function test_public_tenant_discovery_and_platform_tenant_management_lifecycle(): void
    {
        // Public list requires no X-Tenant-Slug and returns only ACTIVE tenants
        $this->getJson('/api/v1/tenants')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.slug', 'luna-live')
            ->assertJsonPath('data.1.slug', 'arena-pro');

        $this->getJson('/api/v1/tenants/luna-live')
            ->assertOk()
            ->assertJsonPath('data.id', self::LUNA_ID)
            ->assertJsonPath('data.slug', 'luna-live');

        $this->getJson('/api/v1/tenants/does-not-exist')
            ->assertStatus(404)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-not-found');

        // Platform login returns SUPER_ADMIN with null tenant_id / tenant_slug
        $loginRes = $this->postJson('/api/v1/platform/auth/login', [
            'email' => 'superadmin@platform.local',
            'password' => 'password',
        ])->assertOk()
            ->assertJsonPath('user.role', 'SUPER_ADMIN')
            ->assertJsonPath('user.tenant_id', null)
            ->assertJsonPath('user.tenant_slug', null);

        $superToken = (string) $loginRes->json('token');

        // Validation error (422) on invalid/reserved slug
        $this->withToken($superToken)
            ->postJson('/api/v1/platform/tenants', ['slug' => 'admin', 'name' => 'Reserved'])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/problem+json');

        // Create new tenant (201)
        $created = $this->withToken($superToken)
            ->postJson('/api/v1/platform/tenants', [
                'slug' => 'teatro-sol',
                'name' => 'Teatro del Sol',
                'branding' => [
                    'primary_color' => '#ec4899',
                    'tagline' => 'Theater & performing arts',
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'teatro-sol')
            ->assertJsonPath('data.status', 'ACTIVE')
            ->assertJsonPath('data.branding.primary_color', '#ec4899');

        $newTenantId = (string) $created->json('data.id');

        // Duplicate slug -> 409
        $this->withToken($superToken)
            ->postJson('/api/v1/platform/tenants', ['slug' => 'teatro-sol', 'name' => 'Duplicate'])
            ->assertStatus(409)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-already-exists');

        // Suspend tenant via PATCH
        $this->withToken($superToken)
            ->patchJson("/api/v1/platform/tenants/{$newTenantId}", [
                'status' => 'SUSPENDED',
                'name' => 'Teatro del Sol (Paused)',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'SUSPENDED')
            ->assertJsonPath('data.name', 'Teatro del Sol (Paused)');

        // Public list excludes suspended tenant; platform list includes all 3; public show returns 403
        $this->getJson('/api/v1/tenants')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/tenants/teatro-sol')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-suspended');
        $this->withToken($superToken)->getJson('/api/v1/platform/tenants')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        // Traffic to suspended tenant is blocked
        $this->withHeaders(['X-Tenant-Slug' => 'teatro-sol'])
            ->getJson('/api/v1/events')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-suspended');

        // Reactivate tenant and verify traffic resumes
        $this->withToken($superToken)
            ->patchJson("/api/v1/platform/tenants/{$newTenantId}", ['status' => 'ACTIVE'])
            ->assertOk()
            ->assertJsonPath('data.status', 'ACTIVE');

        Http::fake(['*' => Http::response(['data' => []])]);
        $this->withHeaders(['X-Tenant-Slug' => 'teatro-sol'])
            ->getJson('/api/v1/events')
            ->assertOk();

        // PATCH unknown tenant -> 404 tenant-not-found
        $this->withToken($superToken)
            ->patchJson('/api/v1/platform/tenants/'.Str::uuid(), ['status' => 'SUSPENDED'])
            ->assertStatus(404)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-not-found');
    }

    public function test_platform_metrics_overview_and_tenant_detail_fan_out_and_zero_initialize_inactive_tenants(): void
    {
        $superToken = $this->loginPlatform();

        // Create a third tenant with zero activity across all downstream services
        $emptyTenantId = (string) $this->withToken($superToken)
            ->postJson('/api/v1/platform/tenants', [
                'slug' => 'quiet-venue',
                'name' => 'Quiet Venue',
                'status' => 'SUSPENDED',
            ])
            ->assertCreated()
            ->json('data.id');

        Http::fake([
            'http://events-service:8000/api/v1/internal/platform/metrics*' => Http::response([
                'service' => 'events-service',
                'tenants' => [
                    self::LUNA_ID => ['events' => ['DRAFT' => 1, 'PUBLISHED' => 2, 'COMPLETED' => 0, 'CANCELLED' => 0]],
                    self::ARENA_ID => ['events' => ['DRAFT' => 0, 'PUBLISHED' => 2, 'COMPLETED' => 1, 'CANCELLED' => 0]],
                ],
            ]),
            'http://availability-service:8000/api/v1/internal/platform/metrics*' => Http::response([
                'service' => 'availability-service',
                'tenants' => [
                    self::LUNA_ID => ['seats' => ['AVAILABLE' => 160, 'RESERVED' => 6, 'SOLD' => 34]],
                    self::ARENA_ID => ['seats' => ['AVAILABLE' => 150, 'RESERVED' => 4, 'SOLD' => 46]],
                ],
            ]),
            'http://bookings-service:8000/api/v1/internal/platform/metrics*' => Http::response([
                'service' => 'bookings-service',
                'tenants' => [
                    self::LUNA_ID => [
                        'bookings' => ['PENDING' => 2, 'CONFIRMED' => 15, 'CANCELLED' => 1, 'EXPIRED' => 2],
                        'tickets' => ['ISSUED' => 33, 'VOIDED' => 1],
                    ],
                    self::ARENA_ID => [
                        'bookings' => ['PENDING' => 1, 'CONFIRMED' => 10, 'CANCELLED' => 0, 'EXPIRED' => 1],
                        'tickets' => ['ISSUED' => 45, 'VOIDED' => 1],
                    ],
                ],
            ]),
            'http://payments-service:8000/api/v1/internal/platform/metrics*' => Http::response([
                'service' => 'payments-service',
                'tenants' => [
                    self::LUNA_ID => [
                        'payments' => ['APPROVED' => 15, 'REJECTED' => 2, 'revenue_by_currency' => ['USD' => 275000]],
                    ],
                    self::ARENA_ID => [
                        'payments' => ['APPROVED' => 10, 'REJECTED' => 1, 'revenue_by_currency' => ['USD' => 180000, 'EUR' => 50000]],
                    ],
                ],
            ]),
        ]);

        $overview = $this->withToken($superToken)
            ->getJson('/api/v1/platform/metrics/overview')
            ->assertOk()
            ->assertJsonPath('summary.tenants.total', 3)
            ->assertJsonPath('summary.tenants.active', 2)
            ->assertJsonPath('summary.tenants.suspended', 1)
            ->assertJsonPath('summary.events.total', 6)
            ->assertJsonPath('summary.events.PUBLISHED', 4)
            ->assertJsonPath('summary.seats.total', 400)
            ->assertJsonPath('summary.bookings.CONFIRMED', 25)
            ->assertJsonPath('summary.tickets.ISSUED', 78)
            ->assertJsonPath('summary.payments.APPROVED', 25)
            ->assertJsonPath('summary.payments.revenue_by_currency.USD', 455000)
            ->assertJsonPath('summary.payments.revenue_by_currency.EUR', 50000)
            ->assertJsonCount(3, 'tenants');

        // Inactive tenant is zero-initialized
        $tenantsList = $overview->json('tenants');
        $quietEntry = collect($tenantsList)->firstWhere('tenant.id', $emptyTenantId);
        $this->assertNotNull($quietEntry);
        $this->assertSame(0, $quietEntry['events']['total']);
        $this->assertSame(0, $quietEntry['seats']['total']);
        $this->assertSame(0, $quietEntry['bookings']['total']);
        $this->assertSame(0, $quietEntry['tickets']['total']);
        $this->assertSame(0, $quietEntry['payments']['total']);
        $this->assertSame([], $quietEntry['payments']['revenue_by_currency']);

        // Verify internal token and absence of X-Tenant-Id on all 4 internal calls
        Http::assertSentCount(4);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/internal/platform/metrics')
            && $request->hasHeader('X-Internal-Service-Token', 'change-me-internal-service-token-2026')
            && $request->hasHeader('X-Correlation-Id')
            && ! $request->hasHeader('X-Tenant-Id'));

        // Per-tenant metrics detail passes ?tenant_id= and returns consolidated metrics
        $this->withToken($superToken)
            ->getJson('/api/v1/platform/tenants/'.self::LUNA_ID.'/metrics')
            ->assertOk()
            ->assertJsonPath('tenant.id', self::LUNA_ID)
            ->assertJsonPath('events.PUBLISHED', 2)
            ->assertJsonPath('seats.SOLD', 34)
            ->assertJsonPath('bookings.CONFIRMED', 15)
            ->assertJsonPath('tickets.ISSUED', 33)
            ->assertJsonPath('payments.revenue_by_currency.USD', 275000);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'tenant_id='.self::LUNA_ID));

        // Unknown tenant ID returns 404 without calling downstream
        Http::swap(new Factory());
        Http::preventStrayRequests();
        $this->withToken($superToken)
            ->getJson('/api/v1/platform/tenants/'.Str::uuid().'/metrics')
            ->assertStatus(404)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-not-found');
        Http::assertNothingSent();
    }

    public function test_platform_metrics_returns_503_rfc7807_when_any_internal_service_fails(): void
    {
        $superToken = $this->loginPlatform();

        Http::fake([
            'http://events-service:8000/api/v1/internal/platform/metrics*' => Http::response(['tenants' => []]),
            'http://availability-service:8000/api/v1/internal/platform/metrics*' => Http::response(['tenants' => []]),
            'http://bookings-service:8000/api/v1/internal/platform/metrics*' => Http::response(['error' => 'db down'], 500),
            'http://payments-service:8000/api/v1/internal/platform/metrics*' => Http::response(['tenants' => []]),
        ]);

        $this->withToken($superToken)
            ->getJson('/api/v1/platform/metrics/overview')
            ->assertStatus(503)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertHeader('Retry-After', '2')
            ->assertJsonPath('type', 'https://ticketing.local/errors/service-unavailable')
            ->assertJsonPath('title', 'Service Unavailable');

        Http::swap(new Factory());
        Http::fake([
            'http://events-service:8000/api/v1/internal/platform/metrics*' => Http::failedConnection(),
            'http://availability-service:8000/api/v1/internal/platform/metrics*' => Http::response(['tenants' => []]),
            'http://bookings-service:8000/api/v1/internal/platform/metrics*' => Http::response(['tenants' => []]),
            'http://payments-service:8000/api/v1/internal/platform/metrics*' => Http::response(['tenants' => []]),
        ]);

        $this->withToken($superToken)
            ->getJson('/api/v1/platform/tenants/'.self::LUNA_ID.'/metrics')
            ->assertStatus(503)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/service-unavailable');
    }

    public function test_request_logging_middleware_records_tenant_id_and_tenant_slug(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);
        Log::spy();

        $this->withHeaders([
            'X-Tenant-Slug' => 'luna-live',
            'X-User-Id' => 'forged-user-id',
        ])->getJson('/api/v1/events')
            ->assertOk();

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
            return $message === 'HTTP request completed'
                && ($context['tenant_id'] ?? null) === self::LUNA_ID
                && ($context['tenant_slug'] ?? null) === 'luna-live'
                && ! array_key_exists('user_id', $context);
        })->once();
    }

    public function test_percent_encoded_admin_and_events_paths_cannot_bypass_role_checks(): void
    {
        $lunaUserToken = $this->loginTenant('luna-live', 'user1@luna-live.test');

        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->withToken($lunaUserToken)
            ->getJson('/api/v1/%61dmin/bookings')
            ->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->withToken($lunaUserToken)
            ->postJson('/api/v1/%65vents', ['title' => 'Bypass Attempt'])
            ->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        Http::assertNothingSent();
    }

    public function test_admin_cancel_with_non_rfc4122_uuid_is_rejected_with_role_forbidden_purchase(): void
    {
        $lunaAdminToken = $this->loginTenant('luna-live', 'admin@luna-live.test');

        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->withToken($lunaAdminToken)
            ->postJson('/api/v1/bookings/11111111-1111-1111-1111-111111111111/cancel')
            ->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden-purchase')
            ->assertJsonPath('title', 'Role Forbidden Purchase');

        Http::assertNothingSent();
    }

    public function test_branding_logo_url_rejects_non_http_schemes_with_422(): void
    {
        $superToken = $this->loginPlatform();

        $this->withToken($superToken)
            ->postJson('/api/v1/platform/tenants', [
                'slug' => 'xss-venue',
                'name' => 'XSS Venue',
                'branding' => [
                    'logo_url' => 'javascript://alert(1)',
                ],
            ])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/problem+json');

        $this->withToken($superToken)
            ->patchJson('/api/v1/platform/tenants/'.self::LUNA_ID, [
                'branding' => [
                    'logo_url' => 'javascript://alert(1)',
                ],
            ])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_platform_metrics_returns_503_on_malformed_or_non_json_downstream_payload(): void
    {
        $superToken = $this->loginPlatform();

        // Missing 'tenants' key
        Http::fake([
            'http://events-service:8000/api/v1/internal/platform/metrics*' => Http::response(['unexpected' => true]),
            'http://availability-service:8000/api/v1/internal/platform/metrics*' => Http::response(['tenants' => []]),
            'http://bookings-service:8000/api/v1/internal/platform/metrics*' => Http::response(['tenants' => []]),
            'http://payments-service:8000/api/v1/internal/platform/metrics*' => Http::response(['tenants' => []]),
        ]);

        $this->withToken($superToken)
            ->getJson('/api/v1/platform/metrics/overview')
            ->assertStatus(503)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/service-unavailable');

        // Malformed non-JSON body
        Http::swap(new Factory());
        Http::fake([
            'http://events-service:8000/api/v1/internal/platform/metrics*' => Http::response('<html>502 Bad Gateway</html>', 200, ['Content-Type' => 'text/html']),
            'http://availability-service:8000/api/v1/internal/platform/metrics*' => Http::response(['tenants' => []]),
            'http://bookings-service:8000/api/v1/internal/platform/metrics*' => Http::response(['tenants' => []]),
            'http://payments-service:8000/api/v1/internal/platform/metrics*' => Http::response(['tenants' => []]),
        ]);

        $this->withToken($superToken)
            ->getJson('/api/v1/platform/metrics/overview')
            ->assertStatus(503)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/service-unavailable');
    }

    public function test_public_catalog_supports_head_without_authentication(): void
    {
        Http::fake(['*' => Http::response('', 200)]);

        $this->withHeaders(['X-Tenant-Slug' => 'luna-live'])
            ->head('/api/v1/events')
            ->assertOk();
    }

    public function test_tenant_onboarding_with_admin_provisions_credentials_bootstraps_organizer_and_rejects_duplicate_email_without_orphan(): void
    {
        $superToken = $this->loginPlatform();

        // Seeded admins are indexed and visible without password_hash
        $seededAdmins = $this->withToken($superToken)
            ->getJson('/api/v1/platform/tenants/'.self::LUNA_ID.'/admins')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'admin@luna-live.test')
            ->assertJsonPath('data.0.role', 'ADMIN');
        $this->assertArrayNotHasKey('password_hash', $seededAdmins->json('data.0'));

        // Duplicate email must fail with 409 BEFORE creating the tenant (no orphan tenant)
        $this->withToken($superToken)
            ->postJson('/api/v1/platform/tenants', [
                'slug' => 'nova-fest',
                'name' => 'Nova Fest',
                'admin' => [
                    'name' => 'Nova Admin',
                    'email' => 'admin@luna-live.test',
                    'password' => 'password123',
                ],
            ])
            ->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/email-already-registered');

        $this->assertNull(app(TenantRegistryService::class)->findBySlug('nova-fest'));

        // Valid onboarding creates tenant + ADMIN + bootstraps initial organizer in events-service
        Http::fake([
            'http://events-service:8000/api/v1/internal/tenants/bootstrap' => Http::response([
                'data' => [
                    'id' => (string) Str::uuid(),
                    'name' => 'Nova Fest',
                    'contact_email' => 'admin@nova-fest.test',
                ],
            ], 201),
        ]);

        $created = $this->withToken($superToken)
            ->postJson('/api/v1/platform/tenants', [
                'slug' => 'nova-fest',
                'name' => 'Nova Fest',
                'admin' => [
                    'name' => 'Nova Admin',
                    'email' => 'ADMIN@nova-fest.test',
                    'password' => 'password123',
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'nova-fest')
            ->assertJsonPath('admin.email', 'admin@nova-fest.test')
            ->assertJsonPath('admin.role', 'ADMIN')
            ->assertJsonPath('admin.tenant_slug', 'nova-fest');

        $this->assertArrayNotHasKey('password_hash', $created->json('admin'));
        $novaId = (string) $created->json('data.id');

        Http::assertSent(fn ($request) => $request->url() === 'http://events-service:8000/api/v1/internal/tenants/bootstrap'
            && $request->hasHeader('X-Internal-Service-Token', 'change-me-internal-service-token-2026')
            && $request->hasHeader('X-Tenant-Id', $novaId)
            && $request->hasHeader('X-Tenant-Slug', 'nova-fest')
            && $request['name'] === 'Nova Fest'
            && $request['contact_email'] === 'admin@nova-fest.test');

        // New ADMIN can immediately log in via unified /auth/login
        $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@nova-fest.test',
            'password' => 'password123',
        ])
            ->assertOk()
            ->assertJsonPath('user.role', 'ADMIN')
            ->assertJsonPath('user.tenant_id', $novaId)
            ->assertJsonPath('user.tenant_slug', 'nova-fest');

        // Admin index contains the newly created admin
        $this->withToken($superToken)
            ->getJson("/api/v1/platform/tenants/{$novaId}/admins")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'admin@nova-fest.test');
    }

    public function test_platform_tenant_admins_endpoints_enforce_super_admin_and_create_additional_admins(): void
    {
        $userToken = $this->loginTenant('luna-live', 'user1@luna-live.test');
        $adminToken = $this->loginTenant('luna-live', 'admin@luna-live.test');
        $superToken = $this->loginPlatform();

        // USER & ADMIN rejected with 403 role-forbidden
        foreach ([$userToken, $adminToken] as $token) {
            $this->withToken($token)
                ->getJson('/api/v1/platform/tenants/'.self::LUNA_ID.'/admins')
                ->assertStatus(403)
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

            $this->withToken($token)
                ->postJson('/api/v1/platform/tenants/'.self::LUNA_ID.'/admins', [
                    'name' => 'Unauthorized Admin',
                    'email' => 'unauth@luna-live.test',
                    'password' => 'password123',
                ])
                ->assertStatus(403)
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');
        }

        // Unknown tenant -> 404 tenant-not-found
        $unknownTenantId = (string) Str::uuid();
        $this->withToken($superToken)
            ->getJson("/api/v1/platform/tenants/{$unknownTenantId}/admins")
            ->assertStatus(404)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-not-found');

        $this->withToken($superToken)
            ->postJson("/api/v1/platform/tenants/{$unknownTenantId}/admins", [
                'name' => 'Missing Tenant Admin',
                'email' => 'missing@test.local',
                'password' => 'password123',
            ])
            ->assertStatus(404)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-not-found');

        // Duplicate email across global namespace -> 409 email-already-registered
        $this->withToken($superToken)
            ->postJson('/api/v1/platform/tenants/'.self::LUNA_ID.'/admins', [
                'name' => 'Duplicate User Email',
                'email' => 'user1@luna-live.test',
                'password' => 'password123',
            ])
            ->assertStatus(409)
            ->assertJsonPath('type', 'https://ticketing.local/errors/email-already-registered');

        // Valid creation of additional tenant ADMIN
        Http::fake([
            'http://events-service:8000/api/v1/internal/tenants/bootstrap' => Http::response(['data' => []], 200),
        ]);

        $created = $this->withToken($superToken)
            ->postJson('/api/v1/platform/tenants/'.self::LUNA_ID.'/admins', [
                'name' => 'Co Admin Luna',
                'email' => 'co-admin@luna-live.test',
                'password' => 'password123',
            ])
            ->assertCreated()
            ->assertJsonPath('data.email', 'co-admin@luna-live.test')
            ->assertJsonPath('data.role', 'ADMIN')
            ->assertJsonPath('data.tenant_id', self::LUNA_ID);

        $this->assertArrayNotHasKey('password_hash', $created->json('data'));

        $this->withToken($superToken)
            ->getJson('/api/v1/platform/tenants/'.self::LUNA_ID.'/admins')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.email', 'admin@luna-live.test')
            ->assertJsonPath('data.1.email', 'co-admin@luna-live.test');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'co-admin@luna-live.test',
            'password' => 'password123',
        ])->assertOk()->assertJsonPath('user.tenant_slug', 'luna-live');
    }

    public function test_organizers_proxy_requires_admin_auto_resolves_tenant_and_enforces_tenant_mismatch(): void
    {
        $userToken = $this->loginTenant('luna-live', 'user1@luna-live.test');
        $adminToken = $this->loginTenant('luna-live', 'admin@luna-live.test');
        $superToken = $this->loginPlatform();

        // Unauthenticated -> 401
        $this->getJson('/api/v1/organizers')->assertUnauthorized();

        // USER & SUPER_ADMIN -> 403 role-forbidden
        $this->withToken($userToken)
            ->getJson('/api/v1/organizers')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        $this->withToken($superToken)
            ->getJson('/api/v1/organizers')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        // ADMIN without X-Tenant-Slug auto-resolves tenant and proxies to events-service
        Http::fake([
            'http://events-service:8000/api/v1/organizers' => Http::response([
                'data' => [
                    [
                        'id' => '10000000-0000-4000-8000-000000000010',
                        'tenant_id' => self::LUNA_ID,
                        'name' => 'Luna Live Entertainment',
                        'contact_email' => 'admin@luna-live.test',
                    ],
                ],
            ]),
        ]);

        $this->withToken($adminToken)
            ->getJson('/api/v1/organizers')
            ->assertOk()
            ->assertJsonPath('data.0.tenant_id', self::LUNA_ID)
            ->assertJsonPath('data.0.name', 'Luna Live Entertainment');

        Http::assertSent(fn ($request) => $request->url() === 'http://events-service:8000/api/v1/organizers'
            && $request->hasHeader('X-Tenant-Id', self::LUNA_ID)
            && $request->hasHeader('X-Tenant-Slug', 'luna-live')
            && $request->hasHeader('X-User-Role', 'ADMIN'));

        // ADMIN with mismatched X-Tenant-Slug -> 403 tenant-mismatch (no downstream call)
        Http::swap(new Factory());
        Http::preventStrayRequests();
        $this->withHeaders(['X-Tenant-Slug' => 'arena-pro'])
            ->withToken($adminToken)
            ->getJson('/api/v1/organizers')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-mismatch');

        Http::assertNothingSent();
    }
}
