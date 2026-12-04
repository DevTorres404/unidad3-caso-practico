<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Messaging\BookingsMessageHandler;
use App\Messaging\EventPublisherInterface;
use App\Messaging\InvalidEventEnvelopeException;
use App\Messaging\Middleware\ValidateEventEnvelopeMiddleware;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\OutboxMessage;
use App\Models\Ticket;
use App\Services\OutboxRelayService;
use App\Services\TicketGeneratorService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MultitenantMessagingAndQrTest extends TestCase
{
    use RefreshDatabase;

    private const LUNA_TENANT_ID = '10000000-0000-4000-8000-000000000001';

    private const ARENA_TENANT_ID = '20000000-0000-4000-8000-000000000002';

    public function test_validate_event_envelope_middleware_rejects_missing_or_invalid_tenant_id(): void
    {
        /** @var ValidateEventEnvelopeMiddleware $middleware */
        $middleware = $this->app->make(ValidateEventEnvelopeMiddleware::class);

        $base = [
            'message_id' => (string) Str::uuid(),
            'event_type' => 'payment.approved',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'payments-service',
            'payload' => ['booking_id' => (string) Str::uuid()],
        ];

        $missingThrown = false;
        try {
            $middleware->handle(json_encode($base, JSON_THROW_ON_ERROR), 'payment.approved', static function (): void {});
        } catch (InvalidEventEnvelopeException $e) {
            $missingThrown = true;
            $this->assertStringContainsString('tenant_id', $e->getMessage());
        }
        $this->assertTrue($missingThrown);

        $invalid = array_merge($base, ['tenant_id' => 'invalid-uuid']);
        $invalidThrown = false;
        try {
            $middleware->handle(json_encode($invalid, JSON_THROW_ON_ERROR), 'payment.approved', static function (): void {});
        } catch (InvalidEventEnvelopeException $e) {
            $invalidThrown = true;
            $this->assertStringContainsString('tenant_id', $e->getMessage());
        }
        $this->assertTrue($invalidThrown);

        /** @var BookingsMessageHandler $handler */
        $handler = $this->app->make(BookingsMessageHandler::class);
        $this->assertSame('nack_dlq', $handler->processRawMessage(json_encode($base, JSON_THROW_ON_ERROR), 'payment.approved', [0]));
        $this->assertSame('nack_dlq', $handler->processRawMessage(json_encode($invalid, JSON_THROW_ON_ERROR), 'payment.approved', [0]));
        $this->assertNull($this->app->make(TenantContext::class)->id());
    }

    public function test_interleaved_tenant_messages_propagate_x_tenant_id_and_clear_context(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $lunaBookingId = $this->seedPendingBooking($tenantContext, self::LUNA_TENANT_ID, 'luna-key-1', now()->utc()->addMinutes(10));
        $arenaBookingId = $this->seedPendingBooking($tenantContext, self::ARENA_TENANT_ID, 'arena-key-1', now()->utc()->addMinutes(10));

        Http::fake([
            '*/api/v1/internal/seats/confirm' => Http::response(['data' => []], 200),
        ]);

        /** @var BookingsMessageHandler $handler */
        $handler = $this->app->make(BookingsMessageHandler::class);
        $sharedMessageId = (string) Str::uuid();

        $lunaEnvelope = json_encode([
            'message_id' => $sharedMessageId,
            'tenant_id' => self::LUNA_TENANT_ID,
            'event_type' => 'payment.approved',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'payments-service',
            'payload' => ['booking_id' => $lunaBookingId],
        ], JSON_THROW_ON_ERROR);

        $arenaEnvelope = json_encode([
            'message_id' => $sharedMessageId,
            'tenant_id' => self::ARENA_TENANT_ID,
            'event_type' => 'payment.approved',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'payments-service',
            'payload' => ['booking_id' => $arenaBookingId],
        ], JSON_THROW_ON_ERROR);

        $this->assertSame('ack', $handler->processRawMessage($lunaEnvelope, 'payment.approved', [0]));
        $this->assertNull($tenantContext->id());

        $this->assertSame('ack', $handler->processRawMessage($arenaEnvelope, 'payment.approved', [0]));
        $this->assertNull($tenantContext->id());

        // Verify synchronous POST /api/v1/internal/seats/confirm propagated X-Tenant-Id for each tenant
        Http::assertSentCount(2);
        Http::assertSent(static fn (ClientRequest $request): bool => str_ends_with($request->url(), '/api/v1/internal/seats/confirm')
            && $request->hasHeader('X-Tenant-Id', self::LUNA_TENANT_ID)
            && $request['booking_id'] === $lunaBookingId);
        Http::assertSent(static fn (ClientRequest $request): bool => str_ends_with($request->url(), '/api/v1/internal/seats/confirm')
            && $request->hasHeader('X-Tenant-Id', self::ARENA_TENANT_ID)
            && $request['booking_id'] === $arenaBookingId);

        // Verify bookings, 6-segment QR tickets, and outbox_messages are isolated per tenant
        $tenantContext->runAs(self::LUNA_TENANT_ID, function () use ($lunaBookingId): void {
            $booking = Booking::query()->findOrFail($lunaBookingId);
            $this->assertSame(BookingStatus::CONFIRMED, $booking->status);

            $ticket = Ticket::query()->where('booking_id', $lunaBookingId)->firstOrFail();
            $this->assertSame(self::LUNA_TENANT_ID, $ticket->tenant_id);
            $this->assertTrue(TicketGeneratorService::verifyQrPayloadSignature($ticket->qr_payload, self::LUNA_TENANT_ID));
            $this->assertFalse(TicketGeneratorService::verifyQrPayloadSignature($ticket->qr_payload, self::ARENA_TENANT_ID));

            $outbox = OutboxMessage::query()->where('event_type', 'booking.confirmed')->firstOrFail();
            $this->assertSame(self::LUNA_TENANT_ID, $outbox->tenant_id);
            $this->assertSame(self::LUNA_TENANT_ID, $outbox->toEnvelope()['tenant_id']);
        });

        $tenantContext->runAs(self::ARENA_TENANT_ID, function () use ($arenaBookingId): void {
            $booking = Booking::query()->findOrFail($arenaBookingId);
            $this->assertSame(BookingStatus::CONFIRMED, $booking->status);

            $ticket = Ticket::query()->where('booking_id', $arenaBookingId)->firstOrFail();
            $this->assertSame(self::ARENA_TENANT_ID, $ticket->tenant_id);
            $this->assertTrue(TicketGeneratorService::verifyQrPayloadSignature($ticket->qr_payload, self::ARENA_TENANT_ID));
            $this->assertFalse(TicketGeneratorService::verifyQrPayloadSignature($ticket->qr_payload, self::LUNA_TENANT_ID));
        });
    }

    public function test_transient_failure_exhausting_retries_routes_to_dlq_and_clears_context(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);
        /** @var BookingsMessageHandler $handler */
        $handler = $this->app->make(BookingsMessageHandler::class);

        $failingBookingId = $this->seedPendingBooking($tenantContext, self::LUNA_TENANT_ID, 'luna-key-503', now()->utc()->addMinutes(10));
        Http::fake([
            '*/api/v1/internal/seats/confirm' => Http::response(['detail' => 'Unavailable'], 503),
        ]);
        $failingEnvelope = json_encode([
            'message_id' => (string) Str::uuid(),
            'tenant_id' => self::LUNA_TENANT_ID,
            'event_type' => 'payment.approved',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'payments-service',
            'payload' => ['booking_id' => $failingBookingId],
        ], JSON_THROW_ON_ERROR);

        $this->assertSame('nack_dlq', $handler->processRawMessage($failingEnvelope, 'payment.approved', [0]));
        $this->assertNull($tenantContext->id());
    }

    public function test_expire_dispatch_outbox_and_purge_commands_isolate_tenants_and_clear_context(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $expiredLunaId = $this->seedPendingBooking($tenantContext, self::LUNA_TENANT_ID, 'exp-luna', now()->utc()->subMinutes(5));
        $expiredArenaId = $this->seedPendingBooking($tenantContext, self::ARENA_TENANT_ID, 'exp-arena', now()->utc()->subMinutes(2));
        $activeArenaId = $this->seedPendingBooking($tenantContext, self::ARENA_TENANT_ID, 'active-arena', now()->utc()->addMinutes(15));

        $this->artisan('bookings:expire')->assertExitCode(0);
        $this->assertNull($tenantContext->id());

        $tenantContext->runAs(self::LUNA_TENANT_ID, function () use ($expiredLunaId): void {
            $this->assertSame(BookingStatus::EXPIRED, Booking::query()->findOrFail($expiredLunaId)->status);
            $this->assertSame(1, OutboxMessage::query()->where('event_type', 'booking.expired')->count());
        });

        $tenantContext->runAs(self::ARENA_TENANT_ID, function () use ($expiredArenaId, $activeArenaId): void {
            $this->assertSame(BookingStatus::EXPIRED, Booking::query()->findOrFail($expiredArenaId)->status);
            $this->assertSame(BookingStatus::PENDING, Booking::query()->findOrFail($activeArenaId)->status);
            $this->assertSame(1, OutboxMessage::query()->where('event_type', 'booking.expired')->count());
        });

        $publishedEnvelopes = [];
        $this->app->instance(EventPublisherInterface::class, new class($publishedEnvelopes) implements EventPublisherInterface
        {
            /** @param list<array<string, mixed>> $published */
            public function __construct(private array &$published) {}

            public function publishEnvelope(string $routingKey, array $envelope): void
            {
                $this->published[] = ['routing_key' => $routingKey, 'envelope' => $envelope];
            }
        });
        $this->app->forgetInstance(OutboxRelayService::class);

        $this->artisan('bookings:dispatch-outbox')->assertExitCode(0);
        $this->assertNull($tenantContext->id());
        $this->assertCount(2, $publishedEnvelopes);
        $tenantIdsPublished = array_map(static fn (array $item): string => (string) $item['envelope']['tenant_id'], $publishedEnvelopes);
        sort($tenantIdsPublished);
        $this->assertSame([self::LUNA_TENANT_ID, self::ARENA_TENANT_ID], $tenantIdsPublished);

        // Purge processed messages across tenants
        $oldMessageId = (string) Str::uuid();
        $recentMessageId = (string) Str::uuid();

        $tenantContext->runAs(self::LUNA_TENANT_ID, static function () use ($oldMessageId): void {
            DB::table('processed_messages')->insert([
                'tenant_id' => self::LUNA_TENANT_ID,
                'message_id' => $oldMessageId,
                'event_type' => 'payment.approved',
                'processed_at' => now()->utc()->subDays(10),
            ]);
        });
        $tenantContext->runAs(self::ARENA_TENANT_ID, static function () use ($recentMessageId): void {
            DB::table('processed_messages')->insert([
                'tenant_id' => self::ARENA_TENANT_ID,
                'message_id' => $recentMessageId,
                'event_type' => 'payment.approved',
                'processed_at' => now()->utc()->subDays(1),
            ]);
        });

        $this->artisan('bookings:purge-processed-messages', ['--days' => 7])->assertExitCode(0);
        $this->assertNull($tenantContext->id());

        $tenantContext->runAs(self::LUNA_TENANT_ID, function () use ($oldMessageId): void {
            $this->assertFalse(DB::table('processed_messages')->where('message_id', $oldMessageId)->exists());
        });
        $tenantContext->runAs(self::ARENA_TENANT_ID, function () use ($recentMessageId): void {
            $this->assertTrue(DB::table('processed_messages')->where('message_id', $recentMessageId)->exists());
        });
    }

    public function test_qr_payload_verification_requires_six_segments_and_matching_tenant_id(): void
    {
        $issuedAt = now()->utc()->toIso8601String();
        $secret = (string) config('services_internal.ticket_signing_secret');
        $raw = implode('|', [self::LUNA_TENANT_ID, 'TKT-2026-ABCDEF12', (string) Str::uuid(), (string) Str::uuid(), $issuedAt]);
        $hmac = hash_hmac('sha256', $raw, $secret);
        $validSixSegment = "{$raw}|{$hmac}";

        $this->assertTrue(TicketGeneratorService::verifyQrPayloadSignature($validSixSegment, self::LUNA_TENANT_ID));
        $this->assertTrue(TicketGeneratorService::verifyQrPayloadSignature($validSixSegment, strtoupper(self::LUNA_TENANT_ID)));
        $this->assertFalse(TicketGeneratorService::verifyQrPayloadSignature($validSixSegment, self::ARENA_TENANT_ID));
        $this->assertFalse(TicketGeneratorService::verifyQrPayloadSignature($validSixSegment, 'not-a-uuid'));

        // Legacy 5-segment format must be rejected
        $legacyRaw = implode('|', ['TKT-2026-ABCDEF12', (string) Str::uuid(), (string) Str::uuid(), $issuedAt]);
        $legacyPayload = $legacyRaw.'|'.hash_hmac('sha256', $legacyRaw, $secret);
        $this->assertFalse(TicketGeneratorService::verifyQrPayloadSignature($legacyPayload, self::LUNA_TENANT_ID));
    }

    private function seedPendingBooking(
        TenantContext $tenantContext,
        string $tenantId,
        string $idempotencyKey,
        \Carbon\CarbonInterface $expiresAt,
    ): string {
        return $tenantContext->runAs($tenantId, static function () use ($tenantId, $idempotencyKey, $expiresAt): string {
            $booking = Booking::query()->create([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'user_id' => (string) Str::uuid(),
                'event_id' => (string) Str::uuid(),
                'status' => BookingStatus::PENDING->value,
                'total_amount_cents' => 15000,
                'currency' => 'USD',
                'expires_at' => $expiresAt,
                'idempotency_key' => $idempotencyKey,
            ]);

            BookingItem::query()->create([
                'tenant_id' => $tenantId,
                'booking_id' => $booking->id,
                'seat_id' => (string) Str::uuid(),
                'section_id' => (string) Str::uuid(),
                'section_name' => 'VIP',
                'row_label' => 'A',
                'seat_number' => 1,
                'unit_price_cents' => 15000,
                'is_active' => true,
            ]);

            return $booking->id;
        });
    }
}
