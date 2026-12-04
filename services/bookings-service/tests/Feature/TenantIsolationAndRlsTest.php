<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\TicketStatus;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\CompensationRecord;
use App\Models\OutboxMessage;
use App\Models\Ticket;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        $this->assertSame('bookings_app', $role->name);
        $this->assertFalse((bool) $role->rolsuper);
        $this->assertFalse((bool) $role->rolbypassrls);
    }

    public function test_rls_returns_zero_rows_without_context_and_blocks_missing_or_cross_tenant_writes(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $bundleA = $this->seedConfirmedBookingAndTicket($tenantContext, self::TENANT_A);
        $this->seedConfirmedBookingAndTicket($tenantContext, self::TENANT_B);

        $tenantContext->runAs(self::TENANT_A, static function () use ($bundleA): void {
            DB::table('idempotency_records')->insert([
                'tenant_id' => self::TENANT_A,
                'idempotency_key' => 'rls-check-key',
                'request_hash' => hash('sha256', 'rls'),
                'response_status' => 201,
                'response_body' => json_encode(['ok' => true], JSON_THROW_ON_ERROR),
                'expires_at' => now()->utc()->addDay(),
            ]);
            DB::table('processed_messages')->insert([
                'tenant_id' => self::TENANT_A,
                'message_id' => (string) Str::uuid(),
                'event_type' => 'payment.approved',
                'processed_at' => now()->utc(),
            ]);
            CompensationRecord::query()->create([
                'tenant_id' => self::TENANT_A,
                'booking_id' => $bundleA['booking']->id,
                'reason' => 'TEST_COMPENSATION',
                'amount_cents' => 15000,
                'created_at' => now()->utc(),
            ]);
            OutboxMessage::query()->create([
                'tenant_id' => self::TENANT_A,
                'message_id' => (string) Str::uuid(),
                'event_type' => 'booking.confirmed',
                'routing_key' => 'booking.confirmed',
                'correlation_id' => (string) Str::uuid(),
                'payload' => ['booking_id' => $bundleA['booking']->id],
                'created_at' => now()->utc(),
                'published_at' => null,
                'attempts' => 0,
            ]);
        });

        // Without app.current_tenant_id, every tenant-scoped table must return 0 rows
        DB::select("SELECT set_config('app.current_tenant_id', '', true)");
        foreach ([
            'bookings',
            'booking_items',
            'tickets',
            'idempotency_records',
            'processed_messages',
            'compensation_records',
            'outbox_messages',
        ] as $table) {
            $this->assertSame(0, DB::table($table)->count(), "Expected 0 rows in {$table} without tenant context.");
        }

        // Write without app.current_tenant_id must fail with SQLSTATE 42501
        $missingContextException = null;
        try {
            DB::transaction(static function (): void {
                DB::select("SELECT set_config('app.current_tenant_id', '', true)");
                DB::table('bookings')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => self::TENANT_A,
                    'user_id' => (string) Str::uuid(),
                    'event_id' => (string) Str::uuid(),
                    'status' => BookingStatus::PENDING->value,
                    'total_amount_cents' => 10000,
                    'currency' => 'USD',
                    'expires_at' => now()->utc()->addMinutes(10),
                    'idempotency_key' => 'no-context-key',
                    'created_at' => now()->utc(),
                    'updated_at' => now()->utc(),
                ]);
            });
        } catch (QueryException $e) {
            $missingContextException = $e;
        }
        $this->assertInstanceOf(QueryException::class, $missingContextException);
        $this->assertSame('42501', $missingContextException->getCode());

        // Cross-tenant write must fail with SQLSTATE 42501
        $crossTenantException = null;
        try {
            $tenantContext->runAs(self::TENANT_A, static function (): void {
                DB::table('bookings')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => self::TENANT_B,
                    'user_id' => (string) Str::uuid(),
                    'event_id' => (string) Str::uuid(),
                    'status' => BookingStatus::PENDING->value,
                    'total_amount_cents' => 10000,
                    'currency' => 'USD',
                    'expires_at' => now()->utc()->addMinutes(10),
                    'idempotency_key' => 'cross-tenant-key',
                    'created_at' => now()->utc(),
                    'updated_at' => now()->utc(),
                ]);
            });
        } catch (QueryException $e) {
            $crossTenantException = $e;
        }
        $this->assertInstanceOf(QueryException::class, $crossTenantException);
        $this->assertSame('42501', $crossTenantException->getCode());
    }

    public function test_cross_tenant_anti_enumeration_including_admin_sales_and_tickets(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $bundleA = $this->seedConfirmedBookingAndTicket($tenantContext, self::TENANT_A);
        $bundleB = $this->seedConfirmedBookingAndTicket($tenantContext, self::TENANT_B);
        $adminA = (string) Str::uuid();

        Http::fake([
            "*/api/v1/events/{$bundleB['event_id']}" => Http::response(['detail' => 'Not found'], 404),
            "*/api/v1/events/{$bundleA['event_id']}" => Http::response(['data' => ['id' => $bundleA['event_id']]], 200),
        ]);

        // Foreign booking, tickets, and internal lookup under Tenant A must return 404
        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_A,
            'X-User-Id' => $adminA,
            'X-User-Role' => 'ADMIN',
        ])->getJson('/api/v1/bookings/'.$bundleB['booking']->id)
            ->assertNotFound();

        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_A,
            'X-User-Id' => $adminA,
            'X-User-Role' => 'ADMIN',
        ])->getJson('/api/v1/bookings/'.$bundleB['booking']->id.'/tickets')
            ->assertNotFound();

        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_A,
            'X-User-Id' => $adminA,
            'X-User-Role' => 'ADMIN',
        ])->getJson('/api/v1/tickets/'.$bundleB['ticket']->ticket_code)
            ->assertNotFound();

        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_A,
            'X-Internal-Service-Token' => self::INTERNAL_TOKEN,
        ])->getJson('/api/v1/internal/bookings/'.$bundleB['booking']->id)
            ->assertNotFound();

        // Admin sales list returns ONLY Tenant A bookings
        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_A,
            'X-User-Id' => $adminA,
            'X-User-Role' => 'ADMIN',
        ])->getJson('/api/v1/admin/bookings')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $bundleA['booking']->id)
            ->assertJsonPath('data.0.tenant_id', self::TENANT_A);

        // Admin event tickets for Tenant A returns Tenant A's ticket; for Tenant B's event returns 404
        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_A,
            'X-User-Id' => $adminA,
            'X-User-Role' => 'ADMIN',
        ])->getJson('/api/v1/admin/events/'.$bundleA['event_id'].'/tickets')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ticket_code', $bundleA['ticket']->ticket_code);

        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_A,
            'X-User-Id' => $adminA,
            'X-User-Role' => 'ADMIN',
        ])->getJson('/api/v1/admin/events/'.$bundleB['event_id'].'/tickets')
            ->assertNotFound();
    }

    public function test_role_forbidden_purchase_and_admin_role_guards(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $bundleA = $this->seedConfirmedBookingAndTicket($tenantContext, self::TENANT_A, BookingStatus::PENDING);

        // ADMIN and SUPER_ADMIN cannot purchase or cancel bookings (403 role-forbidden-purchase)
        foreach (['ADMIN', 'SUPER_ADMIN'] as $role) {
            $headers = [
                'X-Tenant-Id' => self::TENANT_A,
                'X-User-Id' => (string) Str::uuid(),
                'X-User-Role' => $role,
                'Idempotency-Key' => 'forbidden-'.$role,
            ];

            $this->withHeaders($headers)
                ->postJson('/api/v1/bookings', [
                    'event_id' => $bundleA['event_id'],
                    'seat_ids' => [(string) Str::uuid()],
                ])
                ->assertForbidden()
                ->assertHeader('Content-Type', 'application/problem+json')
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden-purchase');

            $this->withHeaders($headers)
                ->postJson('/api/v1/bookings/'.$bundleA['booking']->id.'/cancel')
                ->assertForbidden()
                ->assertHeader('Content-Type', 'application/problem+json')
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden-purchase');
        }

        // USER and SUPER_ADMIN cannot access tenant /admin/* routes (403 role-forbidden)
        foreach (['USER', 'SUPER_ADMIN'] as $role) {
            $headers = [
                'X-Tenant-Id' => self::TENANT_A,
                'X-User-Id' => (string) Str::uuid(),
                'X-User-Role' => $role,
            ];

            $this->withHeaders($headers)
                ->getJson('/api/v1/admin/bookings')
                ->assertForbidden()
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');

            $this->withHeaders($headers)
                ->getJson('/api/v1/admin/events/'.$bundleA['event_id'].'/tickets')
                ->assertForbidden()
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden');
        }
    }

    public function test_internal_platform_metrics_executes_security_definer_without_pii(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $this->seedConfirmedBookingAndTicket($tenantContext, self::TENANT_A, BookingStatus::CONFIRMED);
        $this->seedConfirmedBookingAndTicket($tenantContext, self::TENANT_B, BookingStatus::PENDING);

        $this->getJson('/api/v1/internal/platform/metrics')->assertForbidden();

        $tenants = $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson('/api/v1/internal/platform/metrics')
            ->assertOk()
            ->json('tenants');

        $this->assertSame(1, $tenants[self::TENANT_A]['bookings']['CONFIRMED']);
        $this->assertSame(1, $tenants[self::TENANT_A]['tickets']['ISSUED']);
        $this->assertSame(1, $tenants[self::TENANT_B]['bookings']['PENDING']);

        $encoded = json_encode($tenants, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('TKT-', $encoded);
        $this->assertStringNotContainsString('user_id', $encoded);
    }

    public function test_internal_marketplace_endpoints_require_token_and_isolate_user_bookings(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $userOne = (string) Str::uuid();
        $userTwo = (string) Str::uuid();

        $bundleA = $this->seedConfirmedBookingAndTicket($tenantContext, self::TENANT_A, BookingStatus::CONFIRMED, $userOne);
        $bundleB = $this->seedConfirmedBookingAndTicket($tenantContext, self::TENANT_B, BookingStatus::PENDING, $userOne);
        $otherUserBundle = $this->seedConfirmedBookingAndTicket($tenantContext, self::TENANT_A, BookingStatus::CONFIRMED, $userTwo);

        // Missing internal token -> 403
        $this->getJson("/api/v1/internal/marketplace/users/{$userOne}/bookings")->assertForbidden();
        $this->getJson("/api/v1/internal/marketplace/bookings/{$bundleA['booking']->id}/tenant")->assertForbidden();
        $this->getJson("/api/v1/internal/marketplace/tickets/{$bundleA['ticket']->ticket_code}/tenant")->assertForbidden();

        // Cross-tenant history strictly scoped to $userOne
        $res = $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson("/api/v1/internal/marketplace/users/{$userOne}/bookings")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $ids = array_column($res->json('data'), 'id');
        $this->assertContains($bundleA['booking']->id, $ids);
        $this->assertContains($bundleB['booking']->id, $ids);
        $this->assertNotContains($otherUserBundle['booking']->id, $ids);

        // Booking and ticket tenant auto-resolution
        $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson("/api/v1/internal/marketplace/bookings/{$bundleB['booking']->id}/tenant")
            ->assertOk()
            ->assertJsonPath('booking_id', $bundleB['booking']->id)
            ->assertJsonPath('tenant_id', self::TENANT_B)
            ->assertJsonPath('user_id', $userOne);

        $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson("/api/v1/internal/marketplace/tickets/{$bundleA['ticket']->ticket_code}/tenant")
            ->assertOk()
            ->assertJsonPath('ticket_code', $bundleA['ticket']->ticket_code)
            ->assertJsonPath('tenant_id', self::TENANT_A);
    }

    /**
     * @return array{event_id: string, booking: Booking, ticket: Ticket}
     */
    private function seedConfirmedBookingAndTicket(
        TenantContext $tenantContext,
        string $tenantId,
        BookingStatus $status = BookingStatus::CONFIRMED,
        ?string $userId = null,
    ): array {
        return $tenantContext->runAs($tenantId, static function () use ($tenantId, $status, $userId): array {
            $eventId = (string) Str::uuid();
            $seatId = (string) Str::uuid();
            $booking = Booking::query()->create([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'user_id' => $userId ?? (string) Str::uuid(),
                'event_id' => $eventId,
                'status' => $status->value,
                'total_amount_cents' => 15000,
                'currency' => 'USD',
                'expires_at' => now()->utc()->addMinutes(10),
                'confirmed_at' => $status === BookingStatus::CONFIRMED ? now()->utc() : null,
                'idempotency_key' => 'seed-'.Str::random(10),
            ]);

            $item = BookingItem::query()->create([
                'tenant_id' => $tenantId,
                'booking_id' => $booking->id,
                'seat_id' => $seatId,
                'section_id' => (string) Str::uuid(),
                'section_name' => 'VIP',
                'row_label' => 'A',
                'seat_number' => 1,
                'unit_price_cents' => 15000,
                'is_active' => true,
            ]);

            $code = 'TKT-2026-'.strtoupper(Str::random(8));
            $issuedAt = now()->utc()->toIso8601String();
            $raw = implode('|', [$tenantId, $code, $eventId, $seatId, $issuedAt]);
            $sig = hash_hmac('sha256', $raw, (string) config('services_internal.ticket_signing_secret'));

            $ticket = Ticket::query()->create([
                'tenant_id' => $tenantId,
                'booking_id' => $booking->id,
                'booking_item_id' => $item->id,
                'user_id' => $booking->user_id,
                'event_id' => $eventId,
                'seat_id' => $seatId,
                'ticket_code' => $code,
                'section_name' => 'VIP',
                'row_label' => 'A',
                'seat_number' => 1,
                'qr_payload' => "{$raw}|{$sig}",
                'status' => TicketStatus::ISSUED->value,
                'issued_at' => now()->utc(),
            ]);

            return [
                'event_id' => $eventId,
                'booking' => $booking,
                'ticket' => $ticket,
            ];
        });
    }
}
