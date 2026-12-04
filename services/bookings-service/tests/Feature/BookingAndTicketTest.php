<?php

namespace Tests\Feature;

use App\Clients\AvailabilityClientInterface;
use App\Enums\BookingStatus;
use App\Enums\TicketStatus;
use App\Messaging\BookingsMessageHandler;
use App\Models\Booking;
use App\Models\CompensationRecord;
use App\Models\OutboxMessage;
use App\Models\Ticket;
use App\Services\TicketGeneratorService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BookingAndTicketTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_ID = '10000000-0000-4000-8000-000000000001';

    private string $internalToken = 'change-me-internal-service-token-2026';

    private int $reserveCalls = 0;

    private int $confirmStatusToReturn = 200;

    /** @var list<array<string, mixed>> */
    private array $releaseCalls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->reserveCalls = 0;
        $this->confirmStatusToReturn = 200;
        $this->releaseCalls = [];

        $fakeClient = new class($this->reserveCalls, $this->confirmStatusToReturn, $this->releaseCalls) implements AvailabilityClientInterface
        {
            /** @param list<array<string, mixed>> $releases */
            public function __construct(
                private int &$reserveCalls,
                private int &$confirmStatus,
                private array &$releases,
            ) {}

            public function reserveSeats(
                string $eventId,
                string $bookingId,
                string $userId,
                array $seatIds,
                string $expiresAt,
                ?string $correlationId = null,
            ): array {
                $this->reserveCalls++;
                $sectionId = (string) Str::uuid();
                $seats = [];
                foreach ($seatIds as $idx => $seatId) {
                    $seats[] = [
                        'id' => $seatId,
                        'event_id' => $eventId,
                        'section_id' => $sectionId,
                        'section_name' => 'VIP Norte',
                        'row_label' => 'A',
                        'seat_number' => $idx + 1,
                        'price_cents' => 15000,
                    ];
                }

                return $seats;
            }

            public function confirmSeats(
                string $bookingId,
                array $seatIds,
                string $confirmedAt,
                ?string $correlationId = null,
            ): int {
                return $this->confirmStatus;
            }

            public function releaseSeats(
                string $bookingId,
                array $seatIds,
                string $reason,
                ?string $correlationId = null,
            ): void {
                $this->releases[] = [
                    'booking_id' => $bookingId,
                    'seat_ids' => $seatIds,
                    'reason' => $reason,
                ];
            }
        };

        $this->app->instance(AvailabilityClientInterface::class, $fakeClient);
    }

    private function runInTenant(callable $callback): mixed
    {
        return $this->app->make(TenantContext::class)->runAs(self::TENANT_ID, $callback);
    }

    public function test_create_booking_idempotency_rules_and_outbox(): void
    {
        $userId = (string) Str::uuid();
        $eventId = (string) Str::uuid();
        $seat1 = (string) Str::uuid();
        $seat2 = (string) Str::uuid();

        // Missing X-User-Id -> 401
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID])
            ->postJson('/api/v1/bookings', ['event_id' => $eventId, 'seat_ids' => [$seat1]])
            ->assertStatus(401)
            ->assertHeader('Content-Type', 'application/problem+json');

        // Missing Idempotency-Key -> 400
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID, 'X-User-Id' => $userId])
            ->postJson('/api/v1/bookings', ['event_id' => $eventId, 'seat_ids' => [$seat1]])
            ->assertStatus(400)
            ->assertHeader('Content-Type', 'application/problem+json');

        // Valid creation -> 201 Created + booking.created outbox
        $payload = ['event_id' => $eventId, 'seat_ids' => [$seat1, $seat2]];
        $res1 = $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $userId,
            'Idempotency-Key' => 'key-001',
        ])->postJson('/api/v1/bookings', $payload);

        $res1->assertStatus(201)
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.total_amount_cents', 30000)
            ->assertJsonPath('data.tenant_id', self::TENANT_ID);

        $bookingId = $res1->json('data.id');
        $this->assertSame(1, $this->reserveCalls);
        $this->runInTenant(function (): void {
            $this->assertDatabaseHas('outbox_messages', ['event_type' => 'booking.created', 'routing_key' => 'booking.created']);
        });

        // Replay same key + same payload -> 200 OK without calling availability-service again
        $res2 = $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $userId,
            'Idempotency-Key' => 'key-001',
        ])->postJson('/api/v1/bookings', $payload);

        $res2->assertStatus(200)
            ->assertJsonPath('data.id', $bookingId);
        $this->assertSame(1, $this->reserveCalls);

        // Same key + different payload -> 409 Conflict
        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $userId,
            'Idempotency-Key' => 'key-001',
        ])->postJson('/api/v1/bookings', ['event_id' => $eventId, 'seat_ids' => [(string) Str::uuid()]])
            ->assertStatus(409)
            ->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_authorization_owner_admin_and_internal_lookup(): void
    {
        $ownerId = (string) Str::uuid();
        $otherUserId = (string) Str::uuid();
        $eventId = (string) Str::uuid();

        $res = $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $ownerId,
            'Idempotency-Key' => 'key-auth-1',
        ])->postJson('/api/v1/bookings', ['event_id' => $eventId, 'seat_ids' => [(string) Str::uuid()]]);
        $bookingId = $res->json('data.id');

        // Other user -> 403
        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $otherUserId,
            'X-User-Role' => 'USER',
        ])->getJson("/api/v1/bookings/{$bookingId}")
            ->assertStatus(403);

        // Admin -> 200
        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $otherUserId,
            'X-User-Role' => 'ADMIN',
        ])->getJson("/api/v1/bookings/{$bookingId}")
            ->assertStatus(200);

        // Internal lookup without token -> 403; with token -> 200
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID])
            ->getJson("/api/v1/internal/bookings/{$bookingId}")
            ->assertStatus(403);
        $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-Internal-Service-Token' => $this->internalToken,
        ])->getJson("/api/v1/internal/bookings/{$bookingId}")
            ->assertStatus(200)
            ->assertJsonPath('booking_id', $bookingId)
            ->assertJsonPath('status', 'PENDING');

        // Tickets on PENDING booking -> 409
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID, 'X-User-Id' => $ownerId])
            ->getJson("/api/v1/bookings/{$bookingId}/tickets")
            ->assertStatus(409);
    }

    public function test_payment_approved_confirms_booking_issues_signed_qr_tickets_and_deduplicates(): void
    {
        $userId = (string) Str::uuid();
        $eventId = (string) Str::uuid();
        $res = $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $userId,
            'Idempotency-Key' => 'key-pay-ok',
        ])->postJson('/api/v1/bookings', [
            'event_id' => $eventId,
            'seat_ids' => [(string) Str::uuid(), (string) Str::uuid()],
        ]);
        $bookingId = $res->json('data.id');

        /** @var BookingsMessageHandler $handler */
        $handler = $this->app->make(BookingsMessageHandler::class);
        $envelope = json_encode([
            'message_id' => (string) Str::uuid(),
            'tenant_id' => self::TENANT_ID,
            'event_type' => 'payment.approved',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'payments-service',
            'payload' => ['booking_id' => $bookingId],
        ], JSON_THROW_ON_ERROR);

        $this->assertSame('ack', $handler->processRawMessage($envelope, 'payment.approved', [0]));
        // Duplicate delivery -> ACK without duplicating tickets
        $this->assertSame('ack', $handler->processRawMessage($envelope, 'payment.approved', [0]));

        $this->runInTenant(function () use ($bookingId): void {
            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'CONFIRMED']);
            $this->assertSame(2, Ticket::query()->where('booking_id', $bookingId)->count());
            $this->assertDatabaseHas('outbox_messages', ['event_type' => 'booking.confirmed']);
            $this->assertDatabaseHas('outbox_messages', ['event_type' => 'ticket.issued']);
        });

        $ticketsRes = $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID, 'X-User-Id' => $userId])
            ->getJson("/api/v1/bookings/{$bookingId}/tickets")
            ->assertStatus(200)
            ->assertJsonCount(2, 'tickets');

        $firstTicket = $ticketsRes->json('tickets.0');
        $this->assertTrue(TicketGeneratorService::verifyQrPayloadSignature(
            $firstTicket['qr_payload'],
            self::TENANT_ID,
        ));
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $firstTicket['qr_svg_data_uri']);

        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID, 'X-User-Id' => $userId])
            ->getJson("/api/v1/tickets/{$firstTicket['ticket_code']}")
            ->assertStatus(200)
            ->assertJsonPath('data.ticket_code', $firstTicket['ticket_code']);
    }

    public function test_seat_confirm_409_triggers_compensation_without_tickets_and_503_retries(): void
    {
        $userId = (string) Str::uuid();
        $eventId = (string) Str::uuid();
        $res = $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $userId,
            'Idempotency-Key' => 'key-confirm-409',
        ])->postJson('/api/v1/bookings', ['event_id' => $eventId, 'seat_ids' => [(string) Str::uuid()]]);
        $bookingId = $res->json('data.id');

        /** @var BookingsMessageHandler $handler */
        $handler = $this->app->make(BookingsMessageHandler::class);

        // 503 should NOT transition booking and should exhaust retries -> nack_dlq
        $this->confirmStatusToReturn = 503;
        $env503 = json_encode([
            'message_id' => (string) Str::uuid(),
            'tenant_id' => self::TENANT_ID,
            'event_type' => 'payment.approved',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'payments-service',
            'payload' => ['booking_id' => $bookingId],
        ], JSON_THROW_ON_ERROR);
        $this->assertSame('nack_dlq', $handler->processRawMessage($env503, 'payment.approved', [0, 0]));
        $this->runInTenant(function () use ($bookingId): void {
            $this->assertDatabaseHas('bookings', ['id' => $bookingId, 'status' => 'PENDING']);
        });

        // 409 -> CANCELLED (SEAT_CONFIRMATION_FAILED) + compensation_records + 0 tickets
        $this->confirmStatusToReturn = 409;
        $env409 = json_encode([
            'message_id' => (string) Str::uuid(),
            'tenant_id' => self::TENANT_ID,
            'event_type' => 'payment.approved',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'payments-service',
            'payload' => ['booking_id' => $bookingId],
        ], JSON_THROW_ON_ERROR);
        $this->assertSame('ack', $handler->processRawMessage($env409, 'payment.approved', [0]));

        $this->runInTenant(function () use ($bookingId): void {
            $this->assertDatabaseHas('bookings', [
                'id' => $bookingId,
                'status' => 'CANCELLED',
                'cancellation_reason' => 'SEAT_CONFIRMATION_FAILED',
            ]);
            $this->assertSame(0, Ticket::query()->where('booking_id', $bookingId)->count());
            $this->assertSame(1, CompensationRecord::query()->where('booking_id', $bookingId)->count());
        });
    }

    public function test_manual_cancellation_is_owned_and_records_release_event(): void
    {
        $userId = (string) Str::uuid();
        $created = $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $userId,
            'Idempotency-Key' => 'manual-cancel',
        ])->postJson('/api/v1/bookings', ['event_id' => (string) Str::uuid(), 'seat_ids' => [(string) Str::uuid()]])->assertCreated();
        $id = $created->json('data.id');

        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID, 'X-User-Id' => (string) Str::uuid()])
            ->postJson("/api/v1/bookings/{$id}/cancel")
            ->assertForbidden();
        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID, 'X-User-Id' => $userId])
            ->postJson("/api/v1/bookings/{$id}/cancel")
            ->assertOk();

        $this->runInTenant(function () use ($id): void {
            $this->assertDatabaseHas('bookings', ['id' => $id, 'status' => 'CANCELLED', 'cancellation_reason' => 'USER_CANCELLED']);
            $this->assertDatabaseHas('booking_items', ['booking_id' => $id, 'is_active' => false]);
            $this->assertDatabaseHas('outbox_messages', ['event_type' => 'booking.cancelled']);
        });

        $this->withHeaders(['X-Tenant-Id' => self::TENANT_ID, 'X-User-Id' => $userId])
            ->postJson("/api/v1/bookings/{$id}/cancel")
            ->assertConflict();
    }

    public function test_persistence_failure_compensates_seats_and_does_not_store_idempotency_receipt(): void
    {
        Booking::creating(function (): void {
            throw new \RuntimeException('Simulated persistence failure');
        });
        try {
            $this->withHeaders([
                'X-Tenant-Id' => self::TENANT_ID,
                'X-User-Id' => (string) Str::uuid(),
                'Idempotency-Key' => 'failed-persistence',
            ])->postJson('/api/v1/bookings', ['event_id' => (string) Str::uuid(), 'seat_ids' => [(string) Str::uuid()]])
                ->assertStatus(500);

            $this->assertCount(1, $this->releaseCalls);
            $this->assertSame('COMPENSATION', $this->releaseCalls[0]['reason']);

            $this->runInTenant(function (): void {
                $this->assertDatabaseCount('bookings', 0);
                $this->assertDatabaseCount('idempotency_records', 0);
                $this->assertDatabaseCount('outbox_messages', 0);
            });
        } finally {
            Booking::flushEventListeners();
        }
    }

    public function test_expiration_worker_and_event_cancelled_compensation(): void
    {
        $userId = (string) Str::uuid();
        $eventId = (string) Str::uuid();

        // Create booking that expires
        $resExpired = $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $userId,
            'Idempotency-Key' => 'key-exp-1',
        ])->postJson('/api/v1/bookings', ['event_id' => $eventId, 'seat_ids' => [(string) Str::uuid()]]);
        $expiredBookingId = $resExpired->json('data.id');
        $this->runInTenant(static function () use ($expiredBookingId): void {
            Booking::query()->where('id', $expiredBookingId)->update(['expires_at' => now()->subMinute()]);
        });

        $this->artisan('bookings:expire')->assertExitCode(0);
        $this->runInTenant(function () use ($expiredBookingId): void {
            $this->assertDatabaseHas('bookings', [
                'id' => $expiredBookingId,
                'status' => BookingStatus::EXPIRED->value,
                'cancellation_reason' => 'EXPIRED',
            ]);
            $this->assertDatabaseHas('outbox_messages', ['event_type' => 'booking.expired']);
        });

        // Create a confirmed booking and a pending booking on the same event, then consume event.cancelled
        $resConf = $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $userId,
            'Idempotency-Key' => 'key-evc-1',
        ])->postJson('/api/v1/bookings', ['event_id' => $eventId, 'seat_ids' => [(string) Str::uuid()]]);
        $confirmedId = $resConf->json('data.id');

        $resPend = $this->withHeaders([
            'X-Tenant-Id' => self::TENANT_ID,
            'X-User-Id' => $userId,
            'Idempotency-Key' => 'key-evc-2',
        ])->postJson('/api/v1/bookings', ['event_id' => $eventId, 'seat_ids' => [(string) Str::uuid()]]);
        $pendingId = $resPend->json('data.id');

        /** @var BookingsMessageHandler $handler */
        $handler = $this->app->make(BookingsMessageHandler::class);

        $payEnv = json_encode([
            'message_id' => (string) Str::uuid(),
            'tenant_id' => self::TENANT_ID,
            'event_type' => 'payment.approved',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'payments-service',
            'payload' => ['booking_id' => $confirmedId],
        ], JSON_THROW_ON_ERROR);
        $this->assertSame('ack', $handler->processRawMessage($payEnv, 'payment.approved', [0]));

        $cancelEventEnv = json_encode([
            'message_id' => (string) Str::uuid(),
            'tenant_id' => self::TENANT_ID,
            'event_type' => 'event.cancelled',
            'occurred_at' => now()->utc()->toIso8601String(),
            'correlation_id' => (string) Str::uuid(),
            'producer' => 'events-service',
            'payload' => ['event_id' => $eventId, 'reason' => 'Cancelled'],
        ], JSON_THROW_ON_ERROR);
        $this->assertSame('ack', $handler->processRawMessage($cancelEventEnv, 'event.cancelled', [0]));

        $this->runInTenant(function () use ($confirmedId, $pendingId): void {
            $this->assertDatabaseHas('bookings', ['id' => $confirmedId, 'status' => 'CANCELLED', 'cancellation_reason' => 'EVENT_CANCELLED']);
            $this->assertDatabaseHas('bookings', ['id' => $pendingId, 'status' => 'CANCELLED', 'cancellation_reason' => 'EVENT_CANCELLED']);
            $this->assertDatabaseHas('tickets', ['booking_id' => $confirmedId, 'status' => TicketStatus::VOIDED->value]);
            $this->assertDatabaseHas('compensation_records', ['booking_id' => $confirmedId, 'reason' => 'EVENT_CANCELLED']);
            $this->assertGreaterThanOrEqual(2, OutboxMessage::query()->where('event_type', 'booking.cancelled')->count());
        });
    }
}
