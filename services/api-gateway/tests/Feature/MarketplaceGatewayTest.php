<?php

namespace Tests\Feature;

use App\Services\AuthService;
use App\Services\TenantRegistryService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarketplaceGatewayTest extends TestCase
{
    private const LUNA_ID = '10000000-0000-4000-8000-000000000001';

    private const ARENA_ID = '20000000-0000-4000-8000-000000000002';

    private const SUSPENDED_ID = '30000000-0000-4000-8000-000000000003';

    private const LUNA_USER1_ID = '10000000-0000-4000-8000-000000000102';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();
        Http::preventStrayRequests();
    }

    public function test_unified_login_resolves_all_roles_and_blocks_suspended_admin(): void
    {
        // Preserved deterministic UUIDs for seeded USER, ADMIN, and SUPER_ADMIN without X-Tenant-Slug
        $this->postJson('/api/v1/auth/login', [
            'email' => 'user1@luna-live.test',
            'password' => 'password',
        ])->assertOk()
            ->assertJsonPath('user.id', self::LUNA_USER1_ID)
            ->assertJsonPath('user.role', 'USER')
            ->assertJsonPath('user.tenant_id', null)
            ->assertJsonPath('user.tenant_slug', null);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@luna-live.test',
            'password' => 'password',
        ])->assertOk()
            ->assertJsonPath('user.id', '10000000-0000-4000-8000-000000000101')
            ->assertJsonPath('user.role', 'ADMIN')
            ->assertJsonPath('user.tenant_id', self::LUNA_ID)
            ->assertJsonPath('user.tenant_slug', 'luna-live');

        $this->postJson('/api/v1/auth/login', [
            'email' => 'superadmin@platform.local',
            'password' => 'password',
        ])->assertOk()
            ->assertJsonPath('user.id', '90000000-0000-4000-8000-000000000001')
            ->assertJsonPath('user.role', 'SUPER_ADMIN')
            ->assertJsonPath('user.tenant_id', null)
            ->assertJsonPath('user.tenant_slug', null);

        // Suspending luna-live blocks ADMIN login with 403 tenant-suspended
        app(TenantRegistryService::class)->setStatus(self::LUNA_ID, TenantRegistryService::STATUS_SUSPENDED);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@luna-live.test',
            'password' => 'password',
        ])->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-suspended');

        // Global USER and SUPER_ADMIN can still authenticate
        $this->postJson('/api/v1/auth/login', [
            'email' => 'user1@luna-live.test',
            'password' => 'password',
        ])->assertOk();
    }

    public function test_marketplace_catalog_aggregates_active_tenants_excludes_suspended_and_strips_pii(): void
    {
        app(TenantRegistryService::class)->create([
            'id' => self::SUSPENDED_ID,
            'slug' => 'suspended-demo',
            'name' => 'Suspended Demo Org',
            'status' => TenantRegistryService::STATUS_SUSPENDED,
        ]);

        $lunaEventId = (string) Str::uuid();
        $arenaEventId = (string) Str::uuid();

        Http::fake([
            'http://events-service:8000/api/v1/internal/marketplace/events*' => Http::response([
                'data' => [
                    [
                        'id' => $lunaEventId,
                        'tenant_id' => self::LUNA_ID,
                        'organizer_id' => (string) Str::uuid(),
                        'organizer' => ['id' => (string) Str::uuid(), 'name' => 'Luna Live Concerts'],
                        'title' => 'Symphonic Night',
                        'category' => 'CONCERT',
                        'venue_name' => 'Teatro Central',
                        'starts_at' => '2026-12-20T20:00:00+00:00',
                        'status' => 'PUBLISHED',
                    ],
                    [
                        'id' => $arenaEventId,
                        'tenant_id' => self::ARENA_ID,
                        'organizer_id' => (string) Str::uuid(),
                        'organizer' => ['id' => (string) Str::uuid(), 'name' => 'Arena Pro Sports'],
                        'title' => 'Championship Cup',
                        'category' => 'SPORTS',
                        'venue_name' => 'Estadio Nacional',
                        'starts_at' => '2026-12-22T18:00:00+00:00',
                        'status' => 'PUBLISHED',
                    ],
                ],
                'meta' => ['current_page' => 1, 'per_page' => 12, 'total' => 2, 'last_page' => 1],
            ]),
        ]);

        $res = $this->getJson('/api/v1/events')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.tenant.slug', 'luna-live')
            ->assertJsonPath('data.0.tenant.name', 'Luna Live Entertainment')
            ->assertJsonPath('data.1.tenant.slug', 'arena-pro')
            ->assertJsonPath('data.1.tenant.branding.primary_color', '#0ea5e9');

        Http::assertSent(function ($request): bool {
            $url = $request->url();

            return str_starts_with($url, 'http://events-service:8000/api/v1/internal/marketplace/events')
                && $request->hasHeader('X-Internal-Service-Token', 'change-me-internal-service-token-2026')
                && str_contains($url, self::LUNA_ID)
                && str_contains($url, self::ARENA_ID)
                && ! str_contains($url, self::SUSPENDED_ID);
        });

        $this->assertStringNotContainsString('contact_email', json_encode($res->json(), JSON_THROW_ON_ERROR));

        // Filtering by suspended ?tenant_slug= returns 403 tenant-suspended
        $this->getJson('/api/v1/events?tenant_slug=suspended-demo')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-suspended');
    }

    public function test_auto_resolution_for_event_booking_and_payment_routes_without_tenant_slug(): void
    {
        $userToken = (string) $this->postJson('/api/v1/auth/login', [
            'email' => 'user1@luna-live.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $eventId = (string) Str::uuid();
        $bookingId = (string) Str::uuid();
        $paymentId = (string) Str::uuid();
        $seatId = (string) Str::uuid();

        Http::fake([
            "http://events-service:8000/api/v1/internal/marketplace/events/{$eventId}/tenant" => Http::response([
                'event_id' => $eventId,
                'tenant_id' => self::ARENA_ID,
                'status' => 'PUBLISHED',
            ]),
            "http://events-service:8000/api/v1/events/{$eventId}" => Http::response([
                'data' => ['id' => $eventId, 'tenant_id' => self::ARENA_ID, 'title' => 'Arena Match'],
            ]),
            'http://bookings-service:8000/api/v1/bookings' => Http::response([
                'data' => ['id' => $bookingId, 'tenant_id' => self::ARENA_ID, 'status' => 'PENDING'],
            ], 201),
            "http://bookings-service:8000/api/v1/internal/marketplace/bookings/{$bookingId}/tenant" => Http::response([
                'booking_id' => $bookingId,
                'tenant_id' => self::ARENA_ID,
                'user_id' => self::LUNA_USER1_ID,
                'status' => 'PENDING',
            ]),
            'http://payments-service:8000/api/v1/payments' => Http::response([
                'data' => ['id' => $paymentId, 'tenant_id' => self::ARENA_ID, 'status' => 'APPROVED'],
            ], 201),
            "http://payments-service:8000/api/v1/internal/marketplace/payments/{$paymentId}/tenant" => Http::response([
                'payment_id' => $paymentId,
                'booking_id' => $bookingId,
                'tenant_id' => self::ARENA_ID,
                'user_id' => self::LUNA_USER1_ID,
                'status' => 'APPROVED',
            ]),
            "http://payments-service:8000/api/v1/payments/{$paymentId}" => Http::response([
                'data' => ['id' => $paymentId, 'status' => 'APPROVED'],
            ]),
        ]);

        // 1. Public event detail auto-resolves ARENA_ID and enriches tenant metadata
        $this->getJson("/api/v1/events/{$eventId}")
            ->assertOk()
            ->assertJsonPath('data.tenant.slug', 'arena-pro');

        // 2. Booking creation auto-resolves ARENA_ID from body.event_id
        $this->withToken($userToken)
            ->withHeader('Idempotency-Key', 'auto-bkg-1')
            ->postJson('/api/v1/bookings', ['event_id' => $eventId, 'seat_ids' => [$seatId]])
            ->assertCreated()
            ->assertJsonPath('data.id', $bookingId);

        // 3. Payment creation auto-resolves ARENA_ID from body.booking_id
        $this->withToken($userToken)
            ->withHeader('Idempotency-Key', 'auto-pay-1')
            ->postJson('/api/v1/payments', ['booking_id' => $bookingId, 'simulation_mode' => 'APPROVE'])
            ->assertCreated()
            ->assertJsonPath('data.id', $paymentId);

        // 4. Payment detail auto-resolves ARENA_ID from paymentId
        $this->withToken($userToken)
            ->getJson("/api/v1/payments/{$paymentId}")
            ->assertOk()
            ->assertJsonPath('data.id', $paymentId);

        Http::assertSent(fn ($req) => $req->url() === 'http://bookings-service:8000/api/v1/bookings'
            && $req->hasHeader('X-Tenant-Id', self::ARENA_ID)
            && $req->hasHeader('X-Tenant-Slug', 'arena-pro')
            && $req->hasHeader('X-User-Id', self::LUNA_USER1_ID)
            && $req->hasHeader('X-User-Role', 'USER'));

        // Auto-resolving an event belonging to a SUSPENDED tenant returns 403 tenant-suspended
        app(TenantRegistryService::class)->setStatus(self::ARENA_ID, TenantRegistryService::STATUS_SUSPENDED);
        $this->withToken($userToken)
            ->postJson('/api/v1/bookings', ['event_id' => $eventId, 'seat_ids' => [$seatId]])
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-suspended');
    }

    public function test_cross_tenant_user_bookings_and_admin_auto_resolution(): void
    {
        $userToken = (string) $this->postJson('/api/v1/auth/login', [
            'email' => 'user1@luna-live.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $adminToken = (string) $this->postJson('/api/v1/auth/login', [
            'email' => 'admin@luna-live.test',
            'password' => 'password',
        ])->assertOk()->json('token');

        $lunaBookingId = (string) Str::uuid();
        $arenaBookingId = (string) Str::uuid();
        $arenaEventId = (string) Str::uuid();

        Http::fake([
            'http://bookings-service:8000/api/v1/internal/marketplace/users/'.self::LUNA_USER1_ID.'/bookings' => Http::response([
                'data' => [
                    [
                        'id' => $arenaBookingId,
                        'tenant_id' => self::ARENA_ID,
                        'user_id' => self::LUNA_USER1_ID,
                        'event_id' => $arenaEventId,
                        'status' => 'CONFIRMED',
                        'total_amount_cents' => 12000,
                        'currency' => 'USD',
                        'items' => [],
                    ],
                    [
                        'id' => $lunaBookingId,
                        'tenant_id' => self::LUNA_ID,
                        'user_id' => self::LUNA_USER1_ID,
                        'event_id' => (string) Str::uuid(),
                        'status' => 'PENDING',
                        'total_amount_cents' => 15000,
                        'currency' => 'USD',
                        'items' => [],
                    ],
                ],
            ]),
            'http://events-service:8000/api/v1/internal/marketplace/events*' => Http::response([
                'data' => [
                    ['id' => $arenaEventId, 'title' => 'Arena Cup', 'starts_at' => '2026-12-22T18:00:00Z'],
                ],
            ]),
            'http://bookings-service:8000/api/v1/admin/bookings*' => Http::response(['data' => [], 'meta' => ['total' => 0]]),
        ]);

        // USER reads consolidated cross-tenant bookings without X-Tenant-Slug
        $this->withToken($userToken)
            ->getJson('/api/v1/users/'.self::LUNA_USER1_ID.'/bookings')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.tenant.slug', 'arena-pro')
            ->assertJsonPath('data.0.event_title', 'Arena Cup')
            ->assertJsonPath('data.1.tenant.slug', 'luna-live');

        // USER cannot read another user's bookings
        $this->withToken($userToken)
            ->getJson('/api/v1/users/'.Str::uuid().'/bookings')
            ->assertForbidden();

        // ADMIN cannot access consolidated buyer history
        $this->withToken($adminToken)
            ->getJson('/api/v1/users/'.self::LUNA_USER1_ID.'/bookings')
            ->assertStatus(403)
            ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

        // ADMIN accesses /api/v1/admin/bookings WITHOUT X-Tenant-Slug -> auto-resolved from token
        $this->withToken($adminToken)
            ->getJson('/api/v1/admin/bookings')
            ->assertOk();

        Http::assertSent(fn ($req) => $req->url() === 'http://bookings-service:8000/api/v1/admin/bookings'
            && $req->hasHeader('X-Tenant-Id', self::LUNA_ID)
            && $req->hasHeader('X-Tenant-Slug', 'luna-live')
            && $req->hasHeader('X-User-Role', 'ADMIN'));

        // External call to /api/v1/internal/marketplace/* is always blocked by gateway (403)
        Http::swap(new Factory());
        Http::preventStrayRequests();
        $this->getJson('/api/v1/internal/marketplace/events')->assertForbidden();
        $this->getJson('/api/v1/%69nternal/marketplace/events')->assertForbidden();
        Http::assertNothingSent();
    }
}
