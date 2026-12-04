<?php

namespace Tests\Feature;

use App\Enums\EventCategory;
use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\Organizer;
use App\Models\OutboxMessage;
use App\Models\Section;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantIsolationAndRlsTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_A = '10000000-0000-4000-8000-000000000001';

    private const TENANT_B = '20000000-0000-4000-8000-000000000002';

    private const INTERNAL_TOKEN = 'change-me-internal-service-token-2026';

    public function test_database_role_is_non_superuser_and_nobypassrls(): void
    {
        $role = DB::selectOne('SELECT current_user AS name, r.rolsuper, r.rolbypassrls FROM pg_roles r WHERE r.rolname = current_user');

        $this->assertNotNull($role);
        $this->assertSame('events_app', $role->name);
        $this->assertFalse((bool) $role->rolsuper);
        $this->assertFalse((bool) $role->rolbypassrls);
    }

    public function test_rls_returns_zero_rows_without_context_and_blocks_missing_or_cross_tenant_writes(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $eventA = $this->seedPublishedEvent($tenantContext, self::TENANT_A, 'Luna Show');
        $this->seedPublishedEvent($tenantContext, self::TENANT_B, 'Arena Show');

        // Without app.current_tenant_id, every tenant-scoped table must return 0 rows
        DB::select("SELECT set_config('app.current_tenant_id', '', true)");
        foreach (['organizers', 'events', 'sections', 'outbox_messages'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), "Expected 0 rows in {$table} without tenant context.");
        }

        // Write without app.current_tenant_id must fail with SQLSTATE 42501 inside SAVEPOINT
        $missingContextException = null;
        try {
            DB::transaction(static function (): void {
                DB::select("SELECT set_config('app.current_tenant_id', '', true)");
                DB::table('organizers')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => self::TENANT_A,
                    'name' => 'Unauthorized Org',
                    'contact_email' => 'unauth@test.local',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (QueryException $e) {
            $missingContextException = $e;
        }
        $this->assertInstanceOf(QueryException::class, $missingContextException);
        $this->assertSame('42501', $missingContextException->getCode());

        // Cross-tenant write (Tenant A context trying to insert Tenant B row) must fail with SQLSTATE 42501
        $crossTenantException = null;
        try {
            $tenantContext->runAs(self::TENANT_A, static function (): void {
                DB::table('organizers')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => self::TENANT_B,
                    'name' => 'Cross Tenant Org',
                    'contact_email' => 'cross@test.local',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (QueryException $e) {
            $crossTenantException = $e;
        }
        $this->assertInstanceOf(QueryException::class, $crossTenantException);
        $this->assertSame('42501', $crossTenantException->getCode());

        // Legitimate context sees only its own records
        $tenantContext->runAs(self::TENANT_A, function () use ($eventA): void {
            $this->assertSame(1, Event::query()->count());
            $this->assertSame($eventA->id, Event::query()->firstOrFail()->id);
        });
    }

    public function test_cross_tenant_anti_enumeration_and_role_guards(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $eventA = $this->seedPublishedEvent($tenantContext, self::TENANT_A, 'Luna Event');
        $eventB = $this->seedPublishedEvent($tenantContext, self::TENANT_B, 'Arena Event');

        // Public catalog under Tenant A lists only Tenant A events
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_A])
            ->getJson('/api/v1/events')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $eventA->id);

        // Foreign event lookups & mutations under Tenant A return 404 anti-enumeration
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_A])
            ->getJson("/api/v1/events/{$eventB->id}")
            ->assertNotFound();

        $this->withHeaders(['X-Tenant-Id' => self::TENANT_A])
            ->getJson("/api/v1/events/{$eventB->id}/sections")
            ->assertNotFound();

        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_A,
            'X-User-Id' => (string) Str::uuid(),
            'X-User-Role' => 'ADMIN',
        ])->putJson("/api/v1/events/{$eventB->id}", ['title' => 'Hijacked'])
            ->assertNotFound();

        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_A,
            'X-User-Id' => (string) Str::uuid(),
            'X-User-Role' => 'ADMIN',
        ])->deleteJson("/api/v1/events/{$eventB->id}")
            ->assertNotFound();

        // USER and SUPER_ADMIN are rejected with 403 role-forbidden on events-service mutations
        foreach (['USER', 'SUPER_ADMIN'] as $role) {
            $headers = [
                'X-Tenant-Id' => self::TENANT_A,
                'X-User-Id' => (string) Str::uuid(),
                'X-User-Role' => $role,
            ];

            $this->withHeaders($headers)
                ->postJson('/api/v1/events', [])
                ->assertForbidden()
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

            $this->withHeaders($headers)
                ->putJson("/api/v1/events/{$eventA->id}", ['title' => 'Blocked'])
                ->assertForbidden()
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

            $this->withHeaders($headers)
                ->deleteJson("/api/v1/events/{$eventA->id}")
                ->assertForbidden()
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

            $this->withHeaders($headers)
                ->postJson("/api/v1/events/{$eventA->id}/sections", [])
                ->assertForbidden()
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');
        }
    }

    public function test_internal_platform_metrics_executes_security_definer_without_pii(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $this->seedPublishedEvent($tenantContext, self::TENANT_A, 'Luna Published');
        $this->seedPublishedEvent($tenantContext, self::TENANT_B, 'Arena Draft', EventStatus::DRAFT);

        $this->getJson('/api/v1/internal/platform/metrics')->assertForbidden();
        $this->withHeaders(['X-Internal-Service-Token' => 'invalid-token'])
            ->getJson('/api/v1/internal/platform/metrics')
            ->assertForbidden();

        $response = $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson('/api/v1/internal/platform/metrics')
            ->assertOk();

        $tenants = $response->json('tenants');
        $this->assertSame(1, $tenants[self::TENANT_A]['events']['PUBLISHED']);
        $this->assertSame(1, $tenants[self::TENANT_A]['events']['total']);
        $this->assertSame(1, $tenants[self::TENANT_B]['events']['DRAFT']);
        $this->assertSame(1, $tenants[self::TENANT_B]['events']['total']);

        // Filtered by tenant_id
        $filtered = $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson('/api/v1/internal/platform/metrics?tenant_id='.self::TENANT_A)
            ->assertOk()
            ->json('tenants');
        $this->assertArrayHasKey(self::TENANT_A, $filtered);
        $this->assertArrayNotHasKey(self::TENANT_B, $filtered);

        // Ensure zero PII or individual event titles/emails are returned
        $encoded = json_encode($tenants, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Luna Published', $encoded);
        $this->assertStringNotContainsString('@', $encoded);
    }

    public function test_redis_catalog_cache_is_isolated_between_tenants(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $redisTenantA = 'aaaaaaaa-0000-4000-8000-000000000001';
        $redisTenantB = 'bbbbbbbb-0000-4000-8000-000000000002';

        $eventA = $this->seedPublishedEvent($tenantContext, $redisTenantA, 'Luna Cached Event');
        $eventB = $this->seedPublishedEvent($tenantContext, $redisTenantB, 'Arena Cached Event');

        $previousStore = config('cache.default');
        config(['cache.default' => 'redis']);
        Cache::setDefaultDriver('redis');
        Cache::forgetDriver('redis');

        $versionKeyA = "events:tenant:{$redisTenantA}:catalog:version";
        $versionKeyB = "events:tenant:{$redisTenantB}:catalog:version";

        $cleanup = static function () use ($redisTenantA, $redisTenantB, $versionKeyA, $versionKeyB): void {
            Cache::forget($versionKeyA);
            Cache::forget($versionKeyB);
            foreach (Redis::connection('cache')->keys("*events:tenant:{$redisTenantA}*") as $key) {
                $prefix = (string) config('database.redis.options.prefix', '');
                $unprefixed = $prefix !== '' && str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key;
                Redis::connection('cache')->del($unprefixed);
            }
            foreach (Redis::connection('cache')->keys("*events:tenant:{$redisTenantB}*") as $key) {
                $prefix = (string) config('database.redis.options.prefix', '');
                $unprefixed = $prefix !== '' && str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key;
                Redis::connection('cache')->del($unprefixed);
            }
        };

        $cleanup();

        try {
            Cache::put($versionKeyA, 1, 300);
            Cache::put($versionKeyB, 1, 300);

            // Populate Redis catalog cache for both tenants
            $this->withHeaders(['X-Tenant-Id' => $redisTenantA])
                ->getJson('/api/v1/events')
                ->assertOk()
                ->assertJsonPath('data.0.title', 'Luna Cached Event');

            $this->withHeaders(['X-Tenant-Id' => $redisTenantB])
                ->getJson('/api/v1/events')
                ->assertOk()
                ->assertJsonPath('data.0.title', 'Arena Cached Event');

            // Update Tenant A event -> invalidates ONLY Tenant A catalog version in Redis
            $this->withHeaders([
                'X-Tenant-Id' => $redisTenantA,
                'X-User-Id' => (string) Str::uuid(),
                'X-User-Role' => 'ADMIN',
            ])->putJson("/api/v1/events/{$eventA->id}", ['title' => 'Luna Updated Event'])
                ->assertOk();

            $this->assertSame(2, (int) Cache::get($versionKeyA));
            $this->assertSame(1, (int) Cache::get($versionKeyB));

            $this->withHeaders(['X-Tenant-Id' => $redisTenantA])
                ->getJson('/api/v1/events')
                ->assertOk()
                ->assertJsonPath('data.0.title', 'Luna Updated Event');

            $this->withHeaders(['X-Tenant-Id' => $redisTenantB])
                ->getJson('/api/v1/events')
                ->assertOk()
                ->assertJsonPath('data.0.title', 'Arena Cached Event');

            $this->assertNotSame($eventA->id, $eventB->id);
        } finally {
            $cleanup();
            config(['cache.default' => $previousStore]);
            Cache::setDefaultDriver($previousStore);
        }
    }

    public function test_internal_marketplace_endpoints_use_security_definer_without_pii_and_require_internal_token(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $pubA = $this->seedPublishedEvent($tenantContext, self::TENANT_A, 'Luna Symphony', EventStatus::PUBLISHED);
        $pubB = $this->seedPublishedEvent($tenantContext, self::TENANT_B, 'Arena Finals', EventStatus::PUBLISHED);
        $draftA = $this->seedPublishedEvent($tenantContext, self::TENANT_A, 'Secret Draft', EventStatus::DRAFT);

        // Missing or invalid internal token -> 403
        $this->getJson('/api/v1/internal/marketplace/events')->assertForbidden();
        $this->getJson("/api/v1/internal/marketplace/events/{$pubA->id}/tenant")->assertForbidden();
        $this->getJson("/api/v1/internal/marketplace/events/{$pubA->id}/sections")->assertForbidden();

        // Valid internal token returns only PUBLISHED events across requested active tenants without PII
        $res = $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson('/api/v1/internal/marketplace/events?tenant_ids[]='.self::TENANT_A.'&tenant_ids[]='.self::TENANT_B)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2);

        $encoded = json_encode($res->json('data'), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('contact_email', $encoded);
        $this->assertStringNotContainsString('@example.test', $encoded);
        $this->assertStringNotContainsString($draftA->id, $encoded);

        // Tenant lookup & sections lookup
        $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson("/api/v1/internal/marketplace/events/{$pubB->id}/tenant")
            ->assertOk()
            ->assertJsonPath('event_id', $pubB->id)
            ->assertJsonPath('tenant_id', self::TENANT_B)
            ->assertJsonPath('status', 'PUBLISHED');

        $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson("/api/v1/internal/marketplace/events/{$pubA->id}/sections")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.price_cents', 15000);

        // Draft event sections must return 404
        $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson("/api/v1/internal/marketplace/events/{$draftA->id}/sections")
            ->assertNotFound();
    }

    public function test_internal_tenant_bootstrap_creates_organizer_idempotently_under_rls_and_requires_internal_token_and_tenant_context(): void
    {
        // Missing X-Tenant-Id -> 400 tenant-required
        $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->postJson('/api/v1/internal/tenants/bootstrap', [
                'name' => 'Nova Fest',
                'contact_email' => 'admin@nova-fest.test',
            ])
            ->assertStatus(400)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-required');

        $this->flushHeaders();

        // Missing internal token -> 403
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_A])
            ->postJson('/api/v1/internal/tenants/bootstrap', [
                'name' => 'Nova Fest',
                'contact_email' => 'admin@nova-fest.test',
            ])
            ->assertForbidden();

        $this->flushHeaders();

        // Invalid payload -> 422
        $this->withHeaders([
            'X-Internal-Service-Token' => self::INTERNAL_TOKEN,
            'X-Tenant-Id' => self::TENANT_A,
        ])->postJson('/api/v1/internal/tenants/bootstrap', [
            'name' => '',
            'contact_email' => 'not-an-email',
        ])->assertUnprocessable();

        // First bootstrap creates organizer (201)
        $first = $this->withHeaders([
            'X-Internal-Service-Token' => self::INTERNAL_TOKEN,
            'X-Tenant-Id' => self::TENANT_A,
        ])->postJson('/api/v1/internal/tenants/bootstrap', [
            'name' => 'Nova Fest',
            'contact_email' => 'Admin@Nova-Fest.test',
        ])
            ->assertCreated()
            ->assertJsonPath('data.tenant_id', self::TENANT_A)
            ->assertJsonPath('data.name', 'Nova Fest')
            ->assertJsonPath('data.contact_email', 'admin@nova-fest.test');

        $organizerId = (string) $first->json('data.id');
        $this->assertNotSame('', $organizerId);

        // Second bootstrap for the same tenant is idempotent (200) and returns the same organizer
        $this->withHeaders([
            'X-Internal-Service-Token' => self::INTERNAL_TOKEN,
            'X-Tenant-Id' => self::TENANT_A,
        ])->postJson('/api/v1/internal/tenants/bootstrap', [
            'name' => 'Nova Fest Secondary',
            'contact_email' => 'other@nova-fest.test',
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $organizerId)
            ->assertJsonPath('data.tenant_id', self::TENANT_A);

        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);
        $tenantContext->runAs(self::TENANT_A, function (): void {
            $this->assertSame(1, Organizer::query()->count());
        });

        // Bootstrap for Tenant B creates an isolated organizer (201)
        $this->withHeaders([
            'X-Internal-Service-Token' => self::INTERNAL_TOKEN,
            'X-Tenant-Id' => self::TENANT_B,
        ])->postJson('/api/v1/internal/tenants/bootstrap', [
            'name' => 'Arena Pro',
            'contact_email' => 'admin@arena-pro.test',
        ])
            ->assertCreated()
            ->assertJsonPath('data.tenant_id', self::TENANT_B);
    }

    public function test_organizers_endpoint_returns_only_active_tenant_organizers_ordered_by_name_under_rls(): void
    {
        $this->getJson('/api/v1/organizers')
            ->assertStatus(400)
            ->assertJsonPath('type', 'https://ticketing.local/errors/tenant-required');

        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $tenantContext->runAs(self::TENANT_A, static function (): void {
            Organizer::query()->create([
                'tenant_id' => self::TENANT_A,
                'name' => 'Zeta Productions',
                'contact_email' => 'zeta@luna-live.test',
            ]);
            Organizer::query()->create([
                'tenant_id' => self::TENANT_A,
                'name' => 'Alpha Concerts',
                'contact_email' => 'alpha@luna-live.test',
            ]);
        });

        $tenantContext->runAs(self::TENANT_B, static function (): void {
            Organizer::query()->create([
                'tenant_id' => self::TENANT_B,
                'name' => 'Beta Arena',
                'contact_email' => 'beta@arena-pro.test',
            ]);
        });

        $this->withHeaders(['X-Tenant-Id' => self::TENANT_A])
            ->getJson('/api/v1/organizers')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Alpha Concerts')
            ->assertJsonPath('data.1.name', 'Zeta Productions');

        $this->withHeaders(['X-Tenant-Id' => self::TENANT_B])
            ->getJson('/api/v1/organizers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Beta Arena');
    }

    private function seedPublishedEvent(
        TenantContext $tenantContext,
        string $tenantId,
        string $title,
        EventStatus $status = EventStatus::PUBLISHED,
    ): Event {
        return $tenantContext->runAs($tenantId, static function () use ($tenantId, $title, $status): Event {
            $organizer = Organizer::query()->create([
                'tenant_id' => $tenantId,
                'name' => 'Org '.$tenantId,
                'contact_email' => 'org-'.Str::random(6).'@example.test',
            ]);

            $event = Event::query()->create([
                'tenant_id' => $tenantId,
                'organizer_id' => $organizer->id,
                'title' => $title,
                'description' => 'Tenant isolated event',
                'category' => EventCategory::CONCERT->value,
                'venue_name' => 'Venue '.$tenantId,
                'venue_address' => '123 St',
                'starts_at' => now()->utc()->addDays(5),
                'ends_at' => now()->utc()->addDays(5)->addHours(3),
                'status' => $status->value,
            ]);

            Section::query()->create([
                'tenant_id' => $tenantId,
                'event_id' => $event->id,
                'name' => 'VIP',
                'category' => 'VIP',
                'price_cents' => 15000,
                'currency' => 'USD',
                'rows_count' => 1,
                'seats_per_row' => 2,
                'capacity' => 2,
            ]);

            OutboxMessage::query()->create([
                'tenant_id' => $tenantId,
                'message_id' => (string) Str::uuid(),
                'event_type' => 'event.seats.initialized',
                'routing_key' => 'event.seats.initialized',
                'correlation_id' => (string) Str::uuid(),
                'payload' => ['event_id' => $event->id],
                'created_at' => now()->utc(),
                'published_at' => now()->utc(),
                'attempts' => 1,
            ]);

            return $event;
        });
    }
}
