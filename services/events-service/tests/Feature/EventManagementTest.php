<?php

namespace Tests\Feature;

use App\Enums\EventCategory;
use App\Enums\EventStatus;
use App\Messaging\EventPublisherInterface;
use App\Models\Event;
use App\Models\Organizer;
use App\Models\OutboxMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class EventManagementTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{routing_key: string, envelope: array<string, mixed>}> */
    private array $publishedEnvelopes = [];

    private bool $shouldFailPublish = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->publishedEnvelopes = [];
        $this->shouldFailPublish = false;

        $fakePublisher = new class($this->publishedEnvelopes, $this->shouldFailPublish) implements EventPublisherInterface
        {
            /** @param list<array{routing_key: string, envelope: array<string, mixed>}> $log */
            public function __construct(private array &$log, private bool &$shouldFail) {}

            public function publishEnvelope(string $routingKey, array $envelope): void
            {
                if ($this->shouldFail) {
                    throw new RuntimeException('Simulated broker failure');
                }

                $this->log[] = [
                    'routing_key' => $routingKey,
                    'envelope' => $envelope,
                ];
            }
        };

        $this->app->instance(EventPublisherInterface::class, $fakePublisher);
    }

    public function test_can_create_event_add_section_publish_into_outbox_and_relay_with_standard_envelope(): void
    {
        $organizer = Organizer::query()->create([
            'name' => 'Test Organizer',
            'contact_email' => 'organizer@test.local',
        ]);

        $createResponse = $this->postJson('/api/v1/events', [
            'organizer_id' => $organizer->id,
            'title' => 'Symphony Night 2026',
            'description' => 'Live concert',
            'category' => 'CONCERT',
            'venue_name' => 'Main Arena',
            'venue_address' => '123 Main St',
            'starts_at' => '2026-12-20T20:00:00Z',
            'ends_at' => '2026-12-20T23:00:00Z',
        ]);

        $createResponse->assertStatus(201)
            ->assertHeader('X-Correlation-Id')
            ->assertJsonPath('data.status', 'DRAFT')
            ->assertJsonPath('data.category', 'CONCERT');

        $eventId = $createResponse->json('data.id');

        $this->postJson("/api/v1/events/{$eventId}/sections", [
            'name' => 'VIP Norte',
            'category' => 'VIP',
            'price_cents' => 15000,
            'currency' => 'USD',
            'rows_count' => 5,
            'seats_per_row' => 10,
        ])->assertStatus(201)->assertJsonPath('data.capacity', 50);

        $publishResponse = $this->putJson("/api/v1/events/{$eventId}", [
            'status' => 'PUBLISHED',
        ]);

        $publishResponse->assertStatus(200)
            ->assertJsonPath('data.status', 'PUBLISHED')
            ->assertJsonPath('data.total_capacity', 50);

        // Outbox message persisted in same transaction, unpublished until relay confirms
        $outbox = OutboxMessage::query()->firstOrFail();
        $this->assertSame('event.seats.initialized', $outbox->event_type);
        $this->assertSame('event.seats.initialized', $outbox->routing_key);
        $this->assertNull($outbox->published_at);
        $this->assertSame(0, $outbox->attempts);

        // Run outbox relay
        $this->artisan('events:dispatch-outbox')->assertExitCode(0);

        $outbox->refresh();
        $this->assertNotNull($outbox->published_at);
        $this->assertSame(1, $outbox->attempts);
        $this->assertCount(1, $this->publishedEnvelopes);

        $envelope = $this->publishedEnvelopes[0]['envelope'];
        $this->assertSame($outbox->message_id, $envelope['message_id']);
        $this->assertSame('event.seats.initialized', $envelope['event_type']);
        $this->assertSame('events-service', $envelope['producer']);
        $this->assertSame($eventId, $envelope['payload']['event_id']);
        $this->assertCount(1, $envelope['payload']['sections']);
    }

    public function test_outbox_relay_keeps_published_at_null_when_broker_fails(): void
    {
        $organizer = Organizer::query()->create([
            'name' => 'Broker Failure Organizer',
            'contact_email' => 'fail@test.local',
        ]);

        $event = Event::query()->create([
            'organizer_id' => $organizer->id,
            'title' => 'Outbox Retry Event',
            'category' => EventCategory::CONCERT->value,
            'venue_name' => 'Arena',
            'venue_address' => '123 Ave',
            'starts_at' => now()->addDays(10),
            'ends_at' => now()->addDays(10)->addHours(2),
            'status' => EventStatus::PUBLISHED->value,
        ]);

        $this->deleteJson("/api/v1/events/{$event->id}")->assertStatus(200);

        $this->shouldFailPublish = true;
        $this->artisan('events:dispatch-outbox')->assertExitCode(0);

        $outbox = OutboxMessage::query()->firstOrFail();
        $this->assertNull($outbox->published_at);
        $this->assertSame(1, $outbox->attempts);
    }

    public function test_rejects_invalid_dates_with_rfc7807_even_without_accept_json_header(): void
    {
        $organizer = Organizer::query()->create([
            'name' => 'Date Tester',
            'contact_email' => 'dates@test.local',
        ]);

        $response = $this->post('/api/v1/events', [
            'organizer_id' => $organizer->id,
            'title' => 'Bad Dates Event',
            'category' => 'SPORTS',
            'venue_name' => 'Stadium',
            'venue_address' => '456 Ave',
            'starts_at' => '2026-12-20T22:00:00Z',
            'ends_at' => '2026-12-20T20:00:00Z',
        ]);

        $response->assertStatus(422)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertHeader('X-Correlation-Id')
            ->assertJsonPath('status', 422)
            ->assertJsonStructure(['type', 'title', 'status', 'detail', 'instance', 'correlation_id', 'errors' => ['ends_at']]);
    }

    public function test_cannot_publish_event_without_sections(): void
    {
        $organizer = Organizer::query()->create([
            'name' => 'Empty Organizer',
            'contact_email' => 'empty@test.local',
        ]);

        $event = Event::query()->create([
            'organizer_id' => $organizer->id,
            'title' => 'No Sections Yet',
            'category' => EventCategory::SHOW->value,
            'venue_name' => 'Hall A',
            'venue_address' => '789 Road',
            'starts_at' => now()->addDays(5),
            'ends_at' => now()->addDays(5)->addHours(2),
            'status' => EventStatus::DRAFT->value,
        ]);

        $response = $this->putJson("/api/v1/events/{$event->id}", [
            'status' => 'PUBLISHED',
        ]);

        $response->assertStatus(422)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'https://ticketing.local/errors/event-missing-sections');
    }

    public function test_deleting_draft_event_marks_cancelled_logically_returns_204_and_emits_no_event(): void
    {
        $organizer = Organizer::query()->create([
            'name' => 'Draft Organizer',
            'contact_email' => 'draft@test.local',
        ]);

        $event = Event::query()->create([
            'organizer_id' => $organizer->id,
            'title' => 'Draft Show',
            'category' => EventCategory::SHOW->value,
            'venue_name' => 'Theater',
            'venue_address' => '100 Main',
            'starts_at' => now()->addDays(10),
            'ends_at' => now()->addDays(10)->addHours(3),
            'status' => EventStatus::DRAFT->value,
        ]);

        $this->deleteJson("/api/v1/events/{$event->id}")
            ->assertStatus(204);

        $this->assertDatabaseHas('events', [
            'id' => $event->id,
            'status' => 'CANCELLED',
        ]);
        $this->assertSame(0, OutboxMessage::query()->count());
    }

    public function test_deleting_published_event_cancels_returns_200_and_records_outbox_event(): void
    {
        $organizer = Organizer::query()->create([
            'name' => 'Cancel Organizer',
            'contact_email' => 'cancel@test.local',
        ]);

        $event = Event::query()->create([
            'organizer_id' => $organizer->id,
            'title' => 'Published Show',
            'category' => EventCategory::SHOW->value,
            'venue_name' => 'Theater',
            'venue_address' => '100 Main',
            'starts_at' => now()->addDays(10),
            'ends_at' => now()->addDays(10)->addHours(3),
            'status' => EventStatus::PUBLISHED->value,
        ]);

        $this->deleteJson("/api/v1/events/{$event->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'CANCELLED');

        $this->assertDatabaseHas('events', [
            'id' => $event->id,
            'status' => 'CANCELLED',
        ]);

        $this->assertDatabaseHas('outbox_messages', [
            'event_type' => 'event.cancelled',
            'routing_key' => 'event.cancelled',
        ]);
    }

    public function test_lists_only_published_events_with_category_filter(): void
    {
        $organizer = Organizer::query()->create([
            'name' => 'Filter Organizer',
            'contact_email' => 'filter@test.local',
        ]);

        Event::query()->create([
            'organizer_id' => $organizer->id,
            'title' => 'Concert Published',
            'category' => EventCategory::CONCERT->value,
            'venue_name' => 'Arena 1',
            'venue_address' => 'Addr 1',
            'starts_at' => now()->addDays(5),
            'ends_at' => now()->addDays(5)->addHours(2),
            'status' => EventStatus::PUBLISHED->value,
        ]);

        Event::query()->create([
            'organizer_id' => $organizer->id,
            'title' => 'Concert Draft',
            'category' => EventCategory::CONCERT->value,
            'venue_name' => 'Arena 2',
            'venue_address' => 'Addr 2',
            'starts_at' => now()->addDays(6),
            'ends_at' => now()->addDays(6)->addHours(2),
            'status' => EventStatus::DRAFT->value,
        ]);

        Event::query()->create([
            'organizer_id' => $organizer->id,
            'title' => 'Sports Published',
            'category' => EventCategory::SPORTS->value,
            'venue_name' => 'Stadium 1',
            'venue_address' => 'Addr 3',
            'starts_at' => now()->addDays(7),
            'ends_at' => now()->addDays(7)->addHours(2),
            'status' => EventStatus::PUBLISHED->value,
        ]);

        $this->getJson('/api/v1/events?category=CONCERT&page=1&per_page=10')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Concert Published')
            ->assertJsonPath('meta.total', 1);
    }

    public function test_scheduler_marks_past_published_events_as_completed_without_emitting_events(): void
    {
        $organizer = Organizer::query()->create([
            'name' => 'Scheduler Organizer',
            'contact_email' => 'scheduler@test.local',
        ]);

        $pastEvent = Event::query()->create([
            'organizer_id' => $organizer->id,
            'title' => 'Past Concert',
            'category' => EventCategory::CONCERT->value,
            'venue_name' => 'Old Arena',
            'venue_address' => 'Addr',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDay(),
            'status' => EventStatus::PUBLISHED->value,
        ]);

        $futureEvent = Event::query()->create([
            'organizer_id' => $organizer->id,
            'title' => 'Future Concert',
            'category' => EventCategory::CONCERT->value,
            'venue_name' => 'New Arena',
            'venue_address' => 'Addr',
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(3),
            'status' => EventStatus::PUBLISHED->value,
        ]);

        $this->artisan('events:complete-past')->assertExitCode(0);

        $this->assertDatabaseHas('events', ['id' => $pastEvent->id, 'status' => 'COMPLETED']);
        $this->assertDatabaseHas('events', ['id' => $futureEvent->id, 'status' => 'PUBLISHED']);
        $this->assertSame(0, OutboxMessage::query()->count());
    }
}
