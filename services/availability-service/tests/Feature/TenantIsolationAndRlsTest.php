<?php

namespace Tests\Feature;

use App\Enums\SeatStatus;
use App\Models\Seat;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        $this->assertSame('availability_app', $role->name);
        $this->assertFalse((bool) $role->rolsuper);
        $this->assertFalse((bool) $role->rolbypassrls);
    }

    public function test_rls_returns_zero_rows_without_context_and_blocks_missing_or_cross_tenant_writes(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $seatA = $this->seedSeat($tenantContext, self::TENANT_A, (string) Str::uuid(), 1);
        $this->seedSeat($tenantContext, self::TENANT_B, (string) Str::uuid(), 1);

        $tenantContext->runAs(self::TENANT_A, static function (): void {
            DB::table('processed_messages')->insert([
                'tenant_id' => self::TENANT_A,
                'message_id' => (string) Str::uuid(),
                'event_type' => 'event.seats.initialized',
                'processed_at' => now()->utc(),
            ]);
        });

        // Without app.current_tenant_id, every tenant-scoped table must return 0 rows
        DB::select("SELECT set_config('app.current_tenant_id', '', true)");
        foreach (['seats', 'processed_messages'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), "Expected 0 rows in {$table} without tenant context.");
        }

        // Write without app.current_tenant_id must fail with SQLSTATE 42501
        $missingContextException = null;
        try {
            DB::transaction(static function (): void {
                DB::select("SELECT set_config('app.current_tenant_id', '', true)");
                DB::table('seats')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => self::TENANT_A,
                    'event_id' => (string) Str::uuid(),
                    'section_id' => (string) Str::uuid(),
                    'section_name' => 'VIP',
                    'section_category' => 'VIP',
                    'price_cents' => 10000,
                    'row_label' => 'Z',
                    'seat_number' => 1,
                    'status' => SeatStatus::AVAILABLE->value,
                    'event_cancelled' => false,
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
                DB::table('seats')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => self::TENANT_B,
                    'event_id' => (string) Str::uuid(),
                    'section_id' => (string) Str::uuid(),
                    'section_name' => 'VIP',
                    'section_category' => 'VIP',
                    'price_cents' => 10000,
                    'row_label' => 'Z',
                    'seat_number' => 2,
                    'status' => SeatStatus::AVAILABLE->value,
                    'event_cancelled' => false,
                ]);
            });
        } catch (QueryException $e) {
            $crossTenantException = $e;
        }
        $this->assertInstanceOf(QueryException::class, $crossTenantException);
        $this->assertSame('42501', $crossTenantException->getCode());

        $tenantContext->runAs(self::TENANT_A, function () use ($seatA): void {
            $this->assertSame(1, Seat::query()->count());
            $this->assertSame($seatA->id, Seat::query()->firstOrFail()->id);
        });
    }

    public function test_cross_tenant_anti_enumeration_on_public_and_internal_seat_endpoints(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $eventA = (string) Str::uuid();
        $eventB = (string) Str::uuid();
        $seatA = $this->seedSeat($tenantContext, self::TENANT_A, $eventA, 1);
        $seatB = $this->seedSeat($tenantContext, self::TENANT_B, $eventB, 1);

        // Tenant A cannot view Tenant B event seats or summary (404 anti-enumeration)
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_A])
            ->getJson("/api/v1/events/{$eventB}/seats")
            ->assertNotFound();

        $this->withHeaders(['X-Tenant-Id' => self::TENANT_A])
            ->getJson("/api/v1/events/{$eventB}/availability/summary")
            ->assertNotFound();

        // Tenant A sees its own seats
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_A])
            ->getJson("/api/v1/events/{$eventA}/seats")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $seatA->id);

        // Tenant A internal reserve against Tenant B seat fails with 404 without touching Tenant B
        $this->withHeaders([
            'X-Internal-Service-Token' => self::INTERNAL_TOKEN,
            'X-Tenant-Id' => self::TENANT_A,
        ])->postJson('/api/v1/internal/seats/reserve', [
            'event_id' => $eventB,
            'booking_id' => (string) Str::uuid(),
            'user_id' => (string) Str::uuid(),
            'seat_ids' => [$seatB->id],
            'expires_at' => now()->utc()->addMinutes(10)->toIso8601String(),
        ])->assertNotFound();

        $tenantContext->runAs(self::TENANT_B, function () use ($seatB): void {
            $fresh = Seat::query()->findOrFail($seatB->id);
            $this->assertSame(SeatStatus::AVAILABLE, $fresh->status);
            $this->assertNull($fresh->current_booking_id);
        });
    }

    public function test_internal_platform_metrics_executes_security_definer_without_pii(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $this->seedSeat($tenantContext, self::TENANT_A, (string) Str::uuid(), 1, SeatStatus::AVAILABLE);
        $this->seedSeat($tenantContext, self::TENANT_A, (string) Str::uuid(), 2, SeatStatus::SOLD);
        $this->seedSeat($tenantContext, self::TENANT_B, (string) Str::uuid(), 1, SeatStatus::RESERVED);

        $this->getJson('/api/v1/internal/platform/metrics')->assertForbidden();

        $tenants = $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson('/api/v1/internal/platform/metrics')
            ->assertOk()
            ->json('tenants');

        $this->assertSame(1, $tenants[self::TENANT_A]['seats']['AVAILABLE']);
        $this->assertSame(1, $tenants[self::TENANT_A]['seats']['SOLD']);
        $this->assertSame(2, $tenants[self::TENANT_A]['seats']['total']);
        $this->assertSame(1, $tenants[self::TENANT_B]['seats']['RESERVED']);
        $this->assertSame(1, $tenants[self::TENANT_B]['seats']['total']);

        $filtered = $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson('/api/v1/internal/platform/metrics?tenant_id='.self::TENANT_B)
            ->assertOk()
            ->json('tenants');
        $this->assertArrayHasKey(self::TENANT_B, $filtered);
        $this->assertArrayNotHasKey(self::TENANT_A, $filtered);
    }

    private function seedSeat(
        TenantContext $tenantContext,
        string $tenantId,
        string $eventId,
        int $seatNumber,
        SeatStatus $status = SeatStatus::AVAILABLE,
    ): Seat {
        return $tenantContext->runAs($tenantId, static function () use ($tenantId, $eventId, $seatNumber, $status): Seat {
            return Seat::query()->create([
                'tenant_id' => $tenantId,
                'event_id' => $eventId,
                'section_id' => (string) Str::uuid(),
                'section_name' => 'VIP',
                'section_category' => 'VIP',
                'price_cents' => 15000,
                'row_label' => 'A',
                'seat_number' => $seatNumber,
                'status' => $status->value,
                'current_booking_id' => $status === SeatStatus::AVAILABLE ? null : (string) Str::uuid(),
                'reserved_until' => $status === SeatStatus::RESERVED ? now()->utc()->addMinutes(10) : null,
                'event_cancelled' => false,
            ]);
        });
    }
}
