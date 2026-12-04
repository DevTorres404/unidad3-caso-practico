<?php

namespace Tests\Feature;

use App\Models\OutboxMessage;
use App\Models\PaymentTransaction;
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
        $this->assertSame('payments_app', $role->name);
        $this->assertFalse((bool) $role->rolsuper);
        $this->assertFalse((bool) $role->rolbypassrls);
    }

    public function test_rls_returns_zero_rows_without_context_and_blocks_missing_or_cross_tenant_writes(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $paymentA = $this->seedPayment($tenantContext, self::TENANT_A, 'APPROVED', 15000);
        $this->seedPayment($tenantContext, self::TENANT_B, 'REJECTED', 9000);

        $tenantContext->runAs(self::TENANT_A, static function () use ($paymentA): void {
            DB::table('payment_booking_locks')->insertOrIgnore([
                'tenant_id' => self::TENANT_A,
                'booking_id' => $paymentA->booking_id,
            ]);
            DB::table('idempotency_records')->insert([
                'tenant_id' => self::TENANT_A,
                'idempotency_key' => 'pay-rls-key',
                'request_hash' => hash('sha256', 'rls'),
                'response_status' => 201,
                'response_body' => json_encode(['ok' => true], JSON_THROW_ON_ERROR),
                'expires_at' => now()->utc()->addDay(),
            ]);
            OutboxMessage::query()->create([
                'tenant_id' => self::TENANT_A,
                'message_id' => (string) Str::uuid(),
                'event_type' => 'payment.approved',
                'routing_key' => 'payment.approved',
                'correlation_id' => (string) Str::uuid(),
                'payload' => ['payment_id' => $paymentA->id],
                'created_at' => now()->utc(),
                'published_at' => null,
                'attempts' => 0,
            ]);
        });

        // Without app.current_tenant_id, every tenant-scoped table must return 0 rows
        DB::select("SELECT set_config('app.current_tenant_id', '', true)");
        foreach ([
            'payment_booking_locks',
            'payment_transactions',
            'idempotency_records',
            'outbox_messages',
        ] as $table) {
            $this->assertSame(0, DB::table($table)->count(), "Expected 0 rows in {$table} without tenant context.");
        }

        // Write without app.current_tenant_id must fail with SQLSTATE 42501
        $missingContextException = null;
        try {
            DB::transaction(static function (): void {
                DB::select("SELECT set_config('app.current_tenant_id', '', true)");
                DB::table('payment_booking_locks')->insert([
                    'tenant_id' => self::TENANT_A,
                    'booking_id' => (string) Str::uuid(),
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
                DB::table('payment_booking_locks')->insert([
                    'tenant_id' => self::TENANT_B,
                    'booking_id' => (string) Str::uuid(),
                ]);
            });
        } catch (QueryException $e) {
            $crossTenantException = $e;
        }
        $this->assertInstanceOf(QueryException::class, $crossTenantException);
        $this->assertSame('42501', $crossTenantException->getCode());
    }

    public function test_cross_tenant_anti_enumeration_and_role_forbidden_purchase(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $paymentA = $this->seedPayment($tenantContext, self::TENANT_A, 'APPROVED', 15000);
        $paymentB = $this->seedPayment($tenantContext, self::TENANT_B, 'APPROVED', 25000);

        Http::fake([
            "*/api/v1/internal/bookings/{$paymentB->booking_id}" => Http::response(['detail' => 'Not found'], 404),
        ]);

        // Foreign payment lookup under Tenant A returns 404 for both USER and ADMIN
        foreach (['USER', 'ADMIN'] as $role) {
            $this->withHeaders([
                'X-Tenant-Id' => self::TENANT_A,
                'X-User-Id' => $paymentA->user_id,
                'X-User-Role' => $role,
            ])->getJson('/api/v1/payments/'.$paymentB->id)
                ->assertNotFound();
        }

        // Foreign booking payments lookup under Tenant A rejects USER (409 booking-not-found) and returns empty list for ADMIN
        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_A,
            'X-User-Id' => $paymentA->user_id,
            'X-User-Role' => 'USER',
        ])->getJson('/api/v1/bookings/'.$paymentB->booking_id.'/payments')
            ->assertConflict()
            ->assertJsonPath('type', 'https://ticketing.local/errors/booking-not-found');

        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_A,
            'X-User-Id' => (string) Str::uuid(),
            'X-User-Role' => 'ADMIN',
        ])->getJson('/api/v1/bookings/'.$paymentB->booking_id.'/payments')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // ADMIN and SUPER_ADMIN cannot execute POST /payments (403 role-forbidden-purchase)
        foreach (['ADMIN', 'SUPER_ADMIN'] as $role) {
            $this->withHeaders([
                'X-Tenant-Id' => self::TENANT_A,
                'X-User-Id' => (string) Str::uuid(),
                'X-User-Role' => $role,
                'Idempotency-Key' => 'pay-forbidden-'.$role,
            ])->postJson('/api/v1/payments', [
                'booking_id' => (string) Str::uuid(),
                'amount_cents' => 15000,
                'currency' => 'USD',
                'payment_method' => 'SIMULATED_CARD',
                'simulation_mode' => 'APPROVE',
            ])->assertForbidden()
                ->assertHeader('Content-Type', 'application/problem+json')
                ->assertJsonPath('type', 'https://ticketing.local/errors/role-forbidden-purchase');
        }
    }

    public function test_internal_platform_metrics_executes_security_definer_without_pii(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $this->seedPayment($tenantContext, self::TENANT_A, 'APPROVED', 18500, 'USD');
        $this->seedPayment($tenantContext, self::TENANT_A, 'REJECTED', 9500, 'USD');
        $this->seedPayment($tenantContext, self::TENANT_B, 'APPROVED', 24000, 'USD');

        $this->getJson('/api/v1/internal/platform/metrics')->assertForbidden();

        $tenants = $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson('/api/v1/internal/platform/metrics')
            ->assertOk()
            ->json('tenants');

        $this->assertSame(1, $tenants[self::TENANT_A]['payments']['APPROVED']);
        $this->assertSame(1, $tenants[self::TENANT_A]['payments']['REJECTED']);
        $this->assertSame(2, $tenants[self::TENANT_A]['payments']['total']);
        $this->assertSame(18500, $tenants[self::TENANT_A]['payments']['revenue_by_currency']['USD']);
        $this->assertSame(24000, $tenants[self::TENANT_B]['payments']['revenue_by_currency']['USD']);

        $encoded = json_encode($tenants, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('SIM-TXN-', $encoded);
        $this->assertStringNotContainsString('user_id', $encoded);
    }

    public function test_internal_marketplace_payment_tenant_lookup_requires_internal_token(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $paymentB = $this->seedPayment($tenantContext, self::TENANT_B, 'APPROVED', 19900, 'USD');

        $this->getJson("/api/v1/internal/marketplace/payments/{$paymentB->id}/tenant")
            ->assertForbidden();

        $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson("/api/v1/internal/marketplace/payments/{$paymentB->id}/tenant")
            ->assertOk()
            ->assertJsonPath('payment_id', $paymentB->id)
            ->assertJsonPath('tenant_id', self::TENANT_B)
            ->assertJsonPath('status', 'APPROVED');

        $this->withHeaders(['X-Internal-Service-Token' => self::INTERNAL_TOKEN])
            ->getJson('/api/v1/internal/marketplace/payments/'.Str::uuid().'/tenant')
            ->assertNotFound()
            ->assertJsonPath('type', 'https://ticketing.local/errors/payment-not-found');
    }

    private function seedPayment(
        TenantContext $tenantContext,
        string $tenantId,
        string $status,
        int $amountCents,
        string $currency = 'USD',
    ): PaymentTransaction {
        return $tenantContext->runAs($tenantId, static function () use ($tenantId, $status, $amountCents, $currency): PaymentTransaction {
            return PaymentTransaction::query()->create([
                'tenant_id' => $tenantId,
                'booking_id' => (string) Str::uuid(),
                'user_id' => (string) Str::uuid(),
                'amount_cents' => $amountCents,
                'currency' => $currency,
                'payment_method' => 'SIMULATED_CARD',
                'status' => $status,
                'provider_reference' => 'SIM-TXN-'.strtoupper(Str::random(8)),
                'failure_reason' => $status === 'REJECTED' ? 'SIMULATED_REJECTION' : null,
                'idempotency_key' => 'seed-pay-'.Str::random(10),
                'processed_at' => now()->utc(),
            ]);
        });
    }
}
