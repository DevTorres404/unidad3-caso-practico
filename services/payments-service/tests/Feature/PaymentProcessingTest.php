<?php

namespace Tests\Feature;

use App\Messaging\EventPublisherInterface;
use App\Models\OutboxMessage;
use App\Services\OutboxRelayService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentProcessingTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_ID = '10000000-0000-4000-8000-000000000001';

    private string $userId;

    private string $bookingId;

    /** @var array<string, mixed> */
    private array $booking;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->userId = (string) Str::uuid();
        $this->bookingId = (string) Str::uuid();
        $this->booking = [
            'booking_id' => $this->bookingId,
            'user_id' => $this->userId,
            'status' => 'PENDING',
            'total_amount_cents' => 30000,
            'currency' => 'USD',
            'expires_at' => now()->addMinutes(10)->toIso8601String(),
        ];
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response($this->booking)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $mode = 'APPROVE'): array
    {
        return [
            'booking_id' => $this->bookingId,
            'amount_cents' => 30000,
            'currency' => 'USD',
            'payment_method' => 'SIMULATED_CARD',
            'simulation_mode' => $mode,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $key = 'pay-001'): array
    {
        return [
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $this->userId,
            'Idempotency-Key' => $key,
        ];
    }

    private function runInTenant(callable $callback): mixed
    {
        return $this->app->make(TenantContext::class)->runAs(self::TENANT_ID, $callback);
    }

    public function test_approved_replay_is_atomic_and_does_not_duplicate_outbox(): void
    {
        $first = $this->withHeaders($this->headers())
            ->postJson('/api/v1/payments', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'APPROVED')
            ->assertJsonPath('data.tenant_id', self::TENANT_ID);

        $this->withHeaders($this->headers())
            ->postJson('/api/v1/payments', array_reverse($this->payload(), true))
            ->assertOk()
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->runInTenant(function (): void {
            $this->assertDatabaseCount('payment_transactions', 1);
            $this->assertDatabaseCount('outbox_messages', 1);
            $this->assertDatabaseCount('idempotency_records', 1);
        });

        $this->withHeaders($this->headers())
            ->postJson('/api/v1/payments', [...$this->payload(), 'amount_cents' => 40000])
            ->assertConflict();
        $this->withHeaders($this->headers('second-key'))
            ->postJson('/api/v1/payments', $this->payload())
            ->assertConflict();
        Http::assertSentCount(1);
    }

    public function test_rejection_is_created_and_auto_rate_can_be_deterministic(): void
    {
        $this->withHeaders($this->headers())
            ->postJson('/api/v1/payments', $this->payload('REJECT'))
            ->assertCreated()
            ->assertJsonPath('data.status', 'REJECTED')
            ->assertJsonPath('data.failure_reason', 'SIMULATED_REJECTION');

        $this->runInTenant(function (): void {
            $this->assertDatabaseHas('outbox_messages', ['event_type' => 'payment.rejected']);
        });

        config(['payments.approval_rate' => 0]);
        $this->withHeaders($this->headers('auto'))
            ->postJson('/api/v1/payments', $this->payload('AUTO'))
            ->assertCreated()
            ->assertJsonPath('data.status', 'REJECTED');
    }

    public function test_authentication_keys_and_dto_errors(): void
    {
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID])
            ->postJson('/api/v1/payments', $this->payload())
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/problem+json');
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID, 'X-User-Id' => $this->userId])
            ->postJson('/api/v1/payments', $this->payload())
            ->assertBadRequest();
        $this->withHeaders($this->headers('bad key'))
            ->postJson('/api/v1/payments', $this->payload())
            ->assertBadRequest();
        $this->withHeaders($this->headers())
            ->postJson('/api/v1/payments', [...$this->payload(), 'amount_cents' => -1])
            ->assertUnprocessable();

        $this->runInTenant(function (): void {
            $this->assertDatabaseCount('payment_transactions', 0);
        });
    }

    public function test_expired_missing_or_unavailable_booking_never_records_a_charge(): void
    {
        foreach ([Http::response([...$this->booking, 'expires_at' => now()->subMinute()->toIso8601String()]), Http::response([], 404)] as $fake) {
            Http::swap(new Factory());
            Http::fake(['*' => $fake]);
            $this->withHeaders($this->headers())->postJson('/api/v1/payments', $this->payload())->assertConflict();
        }
        foreach ([403, 503] as $code) {
            Http::swap(new Factory());
            Http::fake(['*' => Http::response([], $code)]);
            $this->withHeaders($this->headers())->postJson('/api/v1/payments', $this->payload())->assertStatus(503)->assertHeader('Retry-After', '2');
        }

        $this->runInTenant(function (): void {
            $this->assertDatabaseCount('payment_transactions', 0);
            $this->assertDatabaseCount('outbox_messages', 0);
        });
    }

    public function test_amount_mismatch_and_forged_user_id_are_rejected(): void
    {
        $this->withHeaders($this->headers())
            ->postJson('/api/v1/payments', [...$this->payload(), 'amount_cents' => 100])
            ->assertUnprocessable();
        $this->withHeaders([...$this->headers(), 'X-User-Id' => (string) Str::uuid()])
            ->postJson('/api/v1/payments', [...$this->payload(), 'user_id' => $this->userId])
            ->assertForbidden();

        $this->runInTenant(function (): void {
            $this->assertDatabaseCount('payment_transactions', 0);
        });
    }

    public function test_owner_and_admin_can_read_but_other_users_cannot(): void
    {
        $first = $this->withHeaders($this->headers())->postJson('/api/v1/payments', $this->payload())->assertCreated();
        $id = $first->json('data.id');

        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID, 'X-User-Id' => $this->userId])
            ->getJson('/api/v1/payments/'.$id)
            ->assertOk();
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID, 'X-User-Id' => (string) Str::uuid()])
            ->getJson('/api/v1/payments/'.$id)
            ->assertForbidden();
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID, 'X-User-Id' => (string) Str::uuid()])
            ->getJson('/api/v1/bookings/'.$this->bookingId.'/payments')
            ->assertForbidden();
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID, 'X-User-Id' => (string) Str::uuid(), 'X-User-Role' => 'ADMIN'])
            ->getJson('/api/v1/payments/'.$id)
            ->assertOk();
    }

    public function test_outbox_only_marks_published_after_confirmation_and_preserves_envelope(): void
    {
        $this->withHeaders($this->headers())->postJson('/api/v1/payments', $this->payload())->assertCreated();

        $publisher = new class implements EventPublisherInterface
        {
            public bool $fail = true;

            /** @var array<string, mixed> */
            public array $envelope = [];

            public function publishEnvelope(string $routingKey, array $envelope): void
            {
                if ($this->fail) {
                    throw new \RuntimeException('Broker unavailable');
                }
                $this->envelope = $envelope;
                if ($routingKey !== $envelope['event_type']) {
                    throw new \RuntimeException('Routing mismatch');
                }
            }
        };

        $relay = new OutboxRelayService($publisher, $this->app->make(TenantContext::class));
        $this->runInTenant(function () use ($relay): void {
            $this->assertSame(1, $relay->dispatchPending()['failed']);
            $this->assertNull(OutboxMessage::query()->first()->published_at);
        });

        $publisher->fail = false;
        $this->runInTenant(function () use ($relay, $publisher): void {
            $this->assertSame(1, $relay->dispatchPending()['published']);
            $this->assertSame('payments-service', $publisher->envelope['producer']);
            $this->assertSame(self::TENANT_ID, $publisher->envelope['tenant_id']);
            $this->assertNotNull(OutboxMessage::query()->first()->published_at);
        });
    }

    public function test_lock_contention_returns_retry_after(): void
    {
        $lock = Cache::lock('payment:lock:'.self::TENANT_ID.':'.$this->bookingId, 30);
        $lock->get();
        try {
            $this->withHeaders($this->headers())->postJson('/api/v1/payments', $this->payload())->assertStatus(503)->assertHeader('Retry-After');
        } finally {
            $lock->release();
        }

        $this->runInTenant(function (): void {
            $this->assertDatabaseCount('payment_transactions', 0);
        });
    }

    public function test_openapi_snapshot_is_available(): void
    {
        $this->getJson('/docs')->assertOk()->assertJsonPath('openapi', '3.1.0');
    }

    public function test_payment_middleware_order_requires_identity_before_idempotency(): void
    {
        $route = $this->app['router']->getRoutes()->match(Request::create('/api/v1/payments', 'POST'));
        $this->assertSame(['api', 'tenant.context', 'user.context', 'role.customer', 'idempotency'], $route->gatherMiddleware());
    }
}
