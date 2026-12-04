<?php

namespace Tests\Feature;

use App\Enums\SeatStatus;
use App\Messaging\AvailabilityMessageHandler;
use App\Models\Seat;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SeatAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_ID = '10000000-0000-4000-8000-000000000001';

    private string $internalToken = 'change-me-internal-service-token-2026';

    private function runInTenant(callable $callback): mixed
    {
        return $this->app->make(TenantContext::class)->runAs(self::TENANT_ID, $callback);
    }

    private function createSeat(string $eventId, string $sectionId, string $row, int $num, array $overrides = []): Seat
    {
        return $this->runInTenant(static fn () => Seat::query()->create(array_merge([
            'tenant_id' => self::TENANT_ID,
            'event_id' => $eventId,
            'section_id' => $sectionId,
            'section_name' => 'VIP Norte',
            'section_category' => 'VIP',
            'price_cents' => 15000,
            'row_label' => $row,
            'seat_number' => $num,
            'status' => SeatStatus::AVAILABLE->value,
            'event_cancelled' => false,
        ], $overrides)));
    }

    public function test_public_seats_filter_and_summary(): void
    {
        $eventId = (string) Str::uuid();
        $vipId = (string) Str::uuid();
        $genId = (string) Str::uuid();

        $this->createSeat($eventId, $vipId, 'A', 1, ['status' => SeatStatus::AVAILABLE->value]);
        $this->createSeat($eventId, $vipId, 'A', 2, [
            'status' => SeatStatus::RESERVED->value,
            'current_booking_id' => (string) Str::uuid(),
            'reserved_until' => now()->addMinutes(10),
        ]);
        $this->createSeat($eventId, $genId, 'B', 1, [
            'section_name' => 'General',
            'section_category' => 'GENERAL',
            'price_cents' => 4500,
            'status' => SeatStatus::SOLD->value,
            'current_booking_id' => (string) Str::uuid(),
        ]);

        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID])
            ->getJson("/api/v1/events/{$eventId}/seats?status=AVAILABLE&section_id={$vipId}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.row_label', 'A')
            ->assertJsonPath('data.0.seat_number', 1);

        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID])
            ->getJson("/api/v1/events/{$eventId}/availability/summary")
            ->assertStatus(200)
            ->assertJsonPath('data.totals.total', 3)
            ->assertJsonPath('data.totals.available', 1)
            ->assertJsonPath('data.totals.reserved', 1)
            ->assertJsonPath('data.totals.sold', 1);
    }

    public function test_internal_endpoints_reject_missing_or_invalid_service_token_with_403(): void
    {
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID])
            ->postJson('/api/v1/internal/seats/reserve', [])
            ->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json');

        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-Internal-Service-Token' => 'wrong-token',
        ])->postJson('/api/v1/internal/seats/reserve', [])
            ->assertStatus(403)
            ->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_atomic_multi_seat_reservation_and_all_or_nothing_rollback(): void
    {
        $eventId = (string) Str::uuid();
        $sectionId = (string) Str::uuid();
        $seat1 = $this->createSeat($eventId, $sectionId, 'A', 1);
        $seat2 = $this->createSeat($eventId, $sectionId, 'A', 2);
        $seat3 = $this->createSeat($eventId, $sectionId, 'A', 3);

        $booking1 = (string) Str::uuid();
        $user1 = (string) Str::uuid();

        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-Internal-Service-Token' => $this->internalToken,
        ])->postJson('/api/v1/internal/seats/reserve', [
            'event_id' => $eventId,
            'booking_id' => $booking1,
            'user_id' => $user1,
            'seat_ids' => [$seat2->id, $seat1->id],
            'expires_at' => now()->addMinutes(10)->utc()->toIso8601String(),
        ])->assertStatus(200)->assertJsonCount(2, 'data');

        // Partial conflict: seat3 is AVAILABLE, seat2 is RESERVED -> must rollback seat3 too!
        $booking2 = (string) Str::uuid();
        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-Internal-Service-Token' => $this->internalToken,
        ])->postJson('/api/v1/internal/seats/reserve', [
            'event_id' => $eventId,
            'booking_id' => $booking2,
            'user_id' => (string) Str::uuid(),
            'seat_ids' => [$seat3->id, $seat2->id],
            'expires_at' => now()->addMinutes(10)->utc()->toIso8601String(),
        ])->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('errors.unavailable_seat_ids.0', $seat2->id);

        $this->runInTenant(function () use ($seat3): void {
            $this->assertDatabaseHas('seats', ['id' => $seat3->id, 'status' => 'AVAILABLE', 'current_booking_id' => null]);
        });
    }

    public function test_idempotent_confirm_and_release_and_409_on_owner_mismatch(): void
    {
        $eventId = (string) Str::uuid();
        $sectionId = (string) Str::uuid();
        $booking1 = (string) Str::uuid();
        $otherBooking = (string) Str::uuid();

        $seat1 = $this->createSeat($eventId, $sectionId, 'A', 1, [
            'status' => SeatStatus::RESERVED->value,
            'current_booking_id' => $booking1,
            'reserved_until' => now()->addMinutes(10),
        ]);

        // Release with wrong booking_id -> 409
        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-Internal-Service-Token' => $this->internalToken,
        ])->postJson('/api/v1/internal/seats/release', [
            'booking_id' => $otherBooking,
            'seat_ids' => [$seat1->id],
            'reason' => 'BOOKING_CANCELLED',
        ])->assertStatus(409);

        // Confirm with owner -> 200 SOLD; retry -> 200 idempotent
        $confirmPayload = [
            'booking_id' => $booking1,
            'seat_ids' => [$seat1->id],
            'confirmed_at' => now()->utc()->toIso8601String(),
        ];

        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-Internal-Service-Token' => $this->internalToken,
        ])->postJson('/api/v1/internal/seats/confirm', $confirmPayload)
            ->assertStatus(200)
            ->assertJsonPath('data.0.status', 'SOLD');

        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-Internal-Service-Token' => $this->internalToken,
        ])->postJson('/api/v1/internal/seats/confirm', $confirmPayload)
            ->assertStatus(200)
            ->assertJsonPath('data.0.status', 'SOLD');

        // Confirm with wrong booking_id -> 409
        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-Internal-Service-Token' => $this->internalToken,
        ])->postJson('/api/v1/internal/seats/confirm', [
            'booking_id' => $otherBooking,
            'seat_ids' => [$seat1->id],
            'confirmed_at' => now()->utc()->toIso8601String(),
        ])->assertStatus(409);
    }

    public function test_conditional_claim_of_expired_seat_during_new_reservation(): void
    {
        $eventId = (string) Str::uuid();
        $sectionId = (string) Str::uuid();
        $expiredBooking = (string) Str::uuid();
        $newBooking = (string) Str::uuid();

        $seat = $this->createSeat($eventId, $sectionId, 'A', 3, [
            'status' => SeatStatus::RESERVED->value,
            'current_booking_id' => $expiredBooking,
            'reserved_until' => now()->subSeconds(30),
        ]);

        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-Internal-Service-Token' => $this->internalToken,
        ])->postJson('/api/v1/internal/seats/reserve', [
            'event_id' => $eventId,
            'booking_id' => $newBooking,
            'user_id' => (string) Str::uuid(),
            'seat_ids' => [$seat->id],
            'expires_at' => now()->addMinutes(10)->utc()->toIso8601String(),
        ])->assertStatus(200)
            ->assertJsonPath('data.0.current_booking_id', $newBooking);
    }

    public function test_rabbitmq_consumer_initializes_deduplicates_handles_cancellation_and_dlqs_malformed(): void
    {
        /** @var AvailabilityMessageHandler $handler */
        $handler = $this->app->make(AvailabilityMessageHandler::class);

        $eventId = (string) Str::uuid();
        $sectionId = (string) Str::uuid();
        $messageId = (string) Str::uuid();

        $initEnvelope = json_encode([
            'message_id' => $messageId,
            'tenant_id' => self::TENANT_ID,
            'event_type' => 'event.seats.initialized',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'events-service',
            'payload' => [
                'event_id' => $eventId,
                'sections' => [[
                    'section_id' => $sectionId,
                    'name' => 'VIP',
                    'category' => 'VIP',
                    'price_cents' => 10000,
                    'rows_count' => 2,
                    'seats_per_row' => 3,
                ]],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->assertSame('ack', $handler->processRawMessage($initEnvelope, 'event.seats.initialized', [0]));
        $this->runInTenant(function () use ($eventId): void {
            $this->assertSame(6, Seat::query()->where('event_id', $eventId)->count());
        });

        // Duplicate message_id -> ACK without error or duplicates
        $this->assertSame('ack', $handler->processRawMessage($initEnvelope, 'event.seats.initialized', [0]));
        $this->runInTenant(function () use ($eventId): void {
            $this->assertSame(6, Seat::query()->where('event_id', $eventId)->count());
        });

        // Prepare 1 SOLD seat and 1 RESERVED seat
        $soldBooking = (string) Str::uuid();
        $reservedBooking = (string) Str::uuid();

        $seats = $this->runInTenant(static function () use ($eventId, $soldBooking, $reservedBooking) {
            $seats = Seat::query()->where('event_id', $eventId)->orderBy('id')->get();
            $seats[0]->update(['status' => SeatStatus::SOLD->value, 'current_booking_id' => $soldBooking]);
            $seats[1]->update([
                'status' => SeatStatus::RESERVED->value,
                'current_booking_id' => $reservedBooking,
                'reserved_until' => now()->addMinutes(5),
            ]);

            return $seats;
        });

        // Consume event.cancelled -> marks event_cancelled=true, keeps SOLD as SOLD and RESERVED as RESERVED
        $cancelEnvelope = json_encode([
            'message_id' => (string) Str::uuid(),
            'tenant_id' => self::TENANT_ID,
            'event_type' => 'event.cancelled',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'events-service',
            'payload' => ['event_id' => $eventId, 'reason' => 'Cancelled'],
        ], JSON_THROW_ON_ERROR);

        $this->assertSame('ack', $handler->processRawMessage($cancelEnvelope, 'event.cancelled', [0]));
        $this->runInTenant(function () use ($seats): void {
            $this->assertDatabaseHas('seats', ['id' => $seats[0]->id, 'status' => 'SOLD', 'event_cancelled' => true]);
            $this->assertDatabaseHas('seats', ['id' => $seats[1]->id, 'status' => 'RESERVED', 'event_cancelled' => true]);
        });

        // New reservation on cancelled event -> 409
        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-Internal-Service-Token' => $this->internalToken,
        ])->postJson('/api/v1/internal/seats/reserve', [
            'event_id' => $eventId,
            'booking_id' => (string) Str::uuid(),
            'user_id' => (string) Str::uuid(),
            'seat_ids' => [$seats[2]->id],
            'expires_at' => now()->addMinutes(10)->utc()->toIso8601String(),
        ])->assertStatus(409);

        // Consume booking.cancelled -> releases RESERVED seat only
        $bookingCancelledEnvelope = json_encode([
            'message_id' => (string) Str::uuid(),
            'tenant_id' => self::TENANT_ID,
            'event_type' => 'booking.cancelled',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'bookings-service',
            'payload' => ['booking_id' => $reservedBooking, 'seat_ids' => [$seats[1]->id]],
        ], JSON_THROW_ON_ERROR);

        $this->assertSame('ack', $handler->processRawMessage($bookingCancelledEnvelope, 'booking.cancelled', [0]));
        $this->runInTenant(function () use ($seats): void {
            $this->assertDatabaseHas('seats', ['id' => $seats[1]->id, 'status' => 'AVAILABLE', 'current_booking_id' => null]);
        });

        // Malformed envelope -> nack_dlq
        $this->assertSame('nack_dlq', $handler->processRawMessage('{"bad":"payload"}', 'event.cancelled', [0]));
    }
}
