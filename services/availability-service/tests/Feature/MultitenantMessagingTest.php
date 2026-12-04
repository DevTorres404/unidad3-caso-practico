<?php

namespace Tests\Feature;

use App\Enums\SeatStatus;
use App\Messaging\AvailabilityMessageHandler;
use App\Messaging\InvalidEventEnvelopeException;
use App\Messaging\Middleware\ValidateEventEnvelopeMiddleware;
use App\Models\Seat;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MultitenantMessagingTest extends TestCase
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
            'event_type' => 'event.cancelled',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'events-service',
            'payload' => ['event_id' => (string) Str::uuid()],
        ];

        $missingCalled = false;
        try {
            $middleware->handle(json_encode($base, JSON_THROW_ON_ERROR), 'event.cancelled', static function (): void {});
            $this->fail('Expected InvalidEventEnvelopeException when tenant_id is missing.');
        } catch (InvalidEventEnvelopeException $e) {
            $missingCalled = true;
            $this->assertStringContainsString('tenant_id', $e->getMessage());
        }
        $this->assertTrue($missingCalled);

        $invalidEnvelope = array_merge($base, ['tenant_id' => 'not-a-uuid']);
        $invalidCalled = false;
        try {
            $middleware->handle(json_encode($invalidEnvelope, JSON_THROW_ON_ERROR), 'event.cancelled', static function (): void {});
            $this->fail('Expected InvalidEventEnvelopeException when tenant_id is invalid UUID.');
        } catch (InvalidEventEnvelopeException $e) {
            $invalidCalled = true;
            $this->assertStringContainsString('tenant_id', $e->getMessage());
        }
        $this->assertTrue($invalidCalled);

        /** @var AvailabilityMessageHandler $handler */
        $handler = $this->app->make(AvailabilityMessageHandler::class);
        $this->assertSame('nack_dlq', $handler->processRawMessage(json_encode($base, JSON_THROW_ON_ERROR), 'event.cancelled', [0]));
        $this->assertSame('nack_dlq', $handler->processRawMessage(json_encode($invalidEnvelope, JSON_THROW_ON_ERROR), 'event.cancelled', [0]));
        $this->assertNull($this->app->make(TenantContext::class)->id());
    }

    public function test_interleaved_tenant_messages_do_not_leak_context_and_deduplicate_by_tenant(): void
    {
        /** @var AvailabilityMessageHandler $handler */
        $handler = $this->app->make(AvailabilityMessageHandler::class);
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $lunaEventId = (string) Str::uuid();
        $arenaEventId = (string) Str::uuid();
        $sharedMessageId = (string) Str::uuid();

        $lunaInit = json_encode([
            'message_id' => $sharedMessageId,
            'tenant_id' => self::LUNA_TENANT_ID,
            'event_type' => 'event.seats.initialized',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'events-service',
            'payload' => [
                'event_id' => $lunaEventId,
                'sections' => [[
                    'section_id' => (string) Str::uuid(),
                    'name' => 'VIP Luna',
                    'category' => 'VIP',
                    'price_cents' => 12000,
                    'rows_count' => 1,
                    'seats_per_row' => 2,
                ]],
            ],
        ], JSON_THROW_ON_ERROR);

        $arenaInit = json_encode([
            'message_id' => $sharedMessageId,
            'tenant_id' => self::ARENA_TENANT_ID,
            'event_type' => 'event.seats.initialized',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'events-service',
            'payload' => [
                'event_id' => $arenaEventId,
                'sections' => [[
                    'section_id' => (string) Str::uuid(),
                    'name' => 'General Arena',
                    'category' => 'GENERAL',
                    'price_cents' => 5000,
                    'rows_count' => 1,
                    'seats_per_row' => 3,
                ]],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->assertSame('ack', $handler->processRawMessage($lunaInit, 'event.seats.initialized', [0]));
        $this->assertNull($tenantContext->id());

        // Same message_id in a different tenant must NOT collide (composite PK (tenant_id, message_id))
        $this->assertSame('ack', $handler->processRawMessage($arenaInit, 'event.seats.initialized', [0]));
        $this->assertNull($tenantContext->id());

        // Duplicate delivery for luna-live must be deduplicated cleanly
        $this->assertSame('ack', $handler->processRawMessage($lunaInit, 'event.seats.initialized', [0]));
        $this->assertNull($tenantContext->id());

        $tenantContext->runAs(self::LUNA_TENANT_ID, function () use ($lunaEventId, $arenaEventId): void {
            $this->assertSame(2, Seat::query()->where('event_id', $lunaEventId)->count());
            $this->assertSame(0, Seat::query()->where('event_id', $arenaEventId)->count());
        });

        $tenantContext->runAs(self::ARENA_TENANT_ID, function () use ($lunaEventId, $arenaEventId): void {
            $this->assertSame(3, Seat::query()->where('event_id', $arenaEventId)->count());
            $this->assertSame(0, Seat::query()->where('event_id', $lunaEventId)->count());
        });

        // Malformed payload after tenant context is established must still clear TenantContext in finally
        $malformedPayload = json_encode([
            'message_id' => (string) Str::uuid(),
            'tenant_id' => self::LUNA_TENANT_ID,
            'event_type' => 'event.cancelled',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'events-service',
            'payload' => ['reason' => 'Missing event_id'],
        ], JSON_THROW_ON_ERROR);
        $this->assertSame('nack_dlq', $handler->processRawMessage($malformedPayload, 'event.cancelled', [0]));
        $this->assertNull($tenantContext->id());

        // Interleave booking.cancelled on reserved seat for luna-live while arena-pro seat stays untouched
        $lunaSeat = $tenantContext->runAs(self::LUNA_TENANT_ID, static fn () => Seat::query()->where('event_id', $lunaEventId)->firstOrFail());
        $arenaSeat = $tenantContext->runAs(self::ARENA_TENANT_ID, static fn () => Seat::query()->where('event_id', $arenaEventId)->firstOrFail());

        $bookingId = (string) Str::uuid();
        $tenantContext->runAs(self::LUNA_TENANT_ID, static function () use ($lunaSeat, $bookingId): void {
            $lunaSeat->update(['status' => SeatStatus::RESERVED->value, 'current_booking_id' => $bookingId]);
        });
        $tenantContext->runAs(self::ARENA_TENANT_ID, static function () use ($arenaSeat, $bookingId): void {
            $arenaSeat->update(['status' => SeatStatus::RESERVED->value, 'current_booking_id' => $bookingId]);
        });

        $lunaCancelBooking = json_encode([
            'message_id' => (string) Str::uuid(),
            'tenant_id' => self::LUNA_TENANT_ID,
            'event_type' => 'booking.cancelled',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'bookings-service',
            'payload' => ['booking_id' => $bookingId, 'seat_ids' => [$lunaSeat->id]],
        ], JSON_THROW_ON_ERROR);

        $this->assertSame('ack', $handler->processRawMessage($lunaCancelBooking, 'booking.cancelled', [0]));
        $this->assertNull($tenantContext->id());

        $tenantContext->runAs(self::LUNA_TENANT_ID, function () use ($lunaSeat): void {
            $this->assertSame(SeatStatus::AVAILABLE, $lunaSeat->fresh()->status);
        });
        $tenantContext->runAs(self::ARENA_TENANT_ID, function () use ($arenaSeat): void {
            $this->assertSame(SeatStatus::RESERVED, $arenaSeat->fresh()->status);
        });
    }

    public function test_purge_processed_messages_command_runs_per_tenant_and_clears_context(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $oldTime = now()->utc()->subDays(10);
        $recentTime = now()->utc()->subDays(1);

        $oldLunaId = (string) Str::uuid();
        $oldArenaId = (string) Str::uuid();
        $recentLunaId = (string) Str::uuid();

        $tenantContext->runAs(self::LUNA_TENANT_ID, static function () use ($oldLunaId, $recentLunaId, $oldTime, $recentTime): void {
            DB::table('processed_messages')->insert([
                [
                    'tenant_id' => self::LUNA_TENANT_ID,
                    'message_id' => $oldLunaId,
                    'event_type' => 'event.seats.initialized',
                    'processed_at' => $oldTime,
                ],
                [
                    'tenant_id' => self::LUNA_TENANT_ID,
                    'message_id' => $recentLunaId,
                    'event_type' => 'event.seats.initialized',
                    'processed_at' => $recentTime,
                ],
            ]);
        });

        $tenantContext->runAs(self::ARENA_TENANT_ID, static function () use ($oldArenaId, $oldTime): void {
            DB::table('processed_messages')->insert([
                'tenant_id' => self::ARENA_TENANT_ID,
                'message_id' => $oldArenaId,
                'event_type' => 'event.cancelled',
                'processed_at' => $oldTime,
            ]);
        });

        $this->artisan('availability:purge-processed-messages', ['--days' => 7])->assertExitCode(0);
        $this->assertNull($tenantContext->id());

        $tenantContext->runAs(self::LUNA_TENANT_ID, function () use ($oldLunaId, $recentLunaId): void {
            $this->assertFalse(DB::table('processed_messages')->where('message_id', $oldLunaId)->exists());
            $this->assertTrue(DB::table('processed_messages')->where('message_id', $recentLunaId)->exists());
        });

        $tenantContext->runAs(self::ARENA_TENANT_ID, function () use ($oldArenaId): void {
            $this->assertFalse(DB::table('processed_messages')->where('message_id', $oldArenaId)->exists());
        });
    }
}
