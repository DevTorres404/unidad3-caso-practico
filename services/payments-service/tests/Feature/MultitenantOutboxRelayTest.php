<?php

namespace Tests\Feature;

use App\Messaging\EventPublisherInterface;
use App\Models\OutboxMessage;
use App\Services\OutboxRelayService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MultitenantOutboxRelayTest extends TestCase
{
    use RefreshDatabase;

    private const LUNA_TENANT_ID = '10000000-0000-4000-8000-000000000001';

    private const ARENA_TENANT_ID = '20000000-0000-4000-8000-000000000002';

    public function test_payments_outbox_relay_dispatches_per_tenant_with_v2_envelope_and_clears_context(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $tenantContext->runAs(self::LUNA_TENANT_ID, function (): void {
            $msg = OutboxMessage::query()->create([
                'tenant_id' => self::LUNA_TENANT_ID,
                'message_id' => (string) Str::uuid(),
                'event_type' => 'payment.approved',
                'routing_key' => 'payment.approved',
                'correlation_id' => (string) Str::uuid(),
                'payload' => [
                    'payment_id' => (string) Str::uuid(),
                    'booking_id' => (string) Str::uuid(),
                    'user_id' => (string) Str::uuid(),
                    'amount_cents' => 15000,
                ],
                'created_at' => now()->utc(),
                'published_at' => null,
                'attempts' => 0,
            ]);

            $envelope = $msg->toEnvelope();
            $this->assertSame(self::LUNA_TENANT_ID, $envelope['tenant_id']);
            $this->assertSame('payments-service', $envelope['producer']);
        });

        $tenantContext->runAs(self::ARENA_TENANT_ID, static function (): void {
            OutboxMessage::query()->create([
                'tenant_id' => self::ARENA_TENANT_ID,
                'message_id' => (string) Str::uuid(),
                'event_type' => 'payment.rejected',
                'routing_key' => 'payment.rejected',
                'correlation_id' => (string) Str::uuid(),
                'payload' => [
                    'payment_id' => (string) Str::uuid(),
                    'booking_id' => (string) Str::uuid(),
                    'user_id' => (string) Str::uuid(),
                    'amount_cents' => 9000,
                ],
                'created_at' => now()->utc(),
                'published_at' => null,
                'attempts' => 0,
            ]);
        });

        $published = [];
        $this->app->instance(EventPublisherInterface::class, new class($published) implements EventPublisherInterface
        {
            /** @param list<array<string, mixed>> $published */
            public function __construct(private array &$published) {}

            public function publishEnvelope(string $routingKey, array $envelope): void
            {
                $this->published[] = $envelope;
            }
        });
        $this->app->forgetInstance(OutboxRelayService::class);

        $this->artisan('payments:dispatch-outbox')->assertExitCode(0);
        $this->assertNull($tenantContext->id());
        $this->assertCount(2, $published);

        $tenantIds = array_map(static fn (array $env): string => (string) $env['tenant_id'], $published);
        sort($tenantIds);
        $this->assertSame([self::LUNA_TENANT_ID, self::ARENA_TENANT_ID], $tenantIds);

        $tenantContext->runAs(self::LUNA_TENANT_ID, function (): void {
            $this->assertSame(0, OutboxMessage::query()->whereNull('published_at')->count());
        });
        $tenantContext->runAs(self::ARENA_TENANT_ID, function (): void {
            $this->assertSame(0, OutboxMessage::query()->whereNull('published_at')->count());
        });
    }
}
