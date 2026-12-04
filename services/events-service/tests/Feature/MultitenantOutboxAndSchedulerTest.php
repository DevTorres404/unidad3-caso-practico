<?php

namespace Tests\Feature;

use App\Enums\EventCategory;
use App\Enums\EventStatus;
use App\Messaging\EventPublisherInterface;
use App\Models\Event;
use App\Models\Organizer;
use App\Models\OutboxMessage;
use App\Services\OutboxRelayService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MultitenantOutboxAndSchedulerTest extends TestCase
{
    use RefreshDatabase;

    private const LUNA_TENANT_ID = '10000000-0000-4000-8000-000000000001';

    private const ARENA_TENANT_ID = '20000000-0000-4000-8000-000000000002';

    public function test_complete_past_events_and_outbox_dispatch_isolate_tenants_and_emit_v2_envelope(): void
    {
        /** @var TenantContext $tenantContext */
        $tenantContext = $this->app->make(TenantContext::class);

        $lunaPastEventId = $this->seedEvent($tenantContext, self::LUNA_TENANT_ID, now()->utc()->subHours(2));
        $arenaPastEventId = $this->seedEvent($tenantContext, self::ARENA_TENANT_ID, now()->utc()->subHours(1));
        $arenaFutureEventId = $this->seedEvent($tenantContext, self::ARENA_TENANT_ID, now()->utc()->addDays(2));

        $this->artisan('events:complete-past')->assertExitCode(0);
        $this->assertNull($tenantContext->id());

        $tenantContext->runAs(self::LUNA_TENANT_ID, function () use ($lunaPastEventId): void {
            $this->assertSame(EventStatus::COMPLETED, Event::query()->findOrFail($lunaPastEventId)->status);
        });

        $tenantContext->runAs(self::ARENA_TENANT_ID, function () use ($arenaPastEventId, $arenaFutureEventId): void {
            $this->assertSame(EventStatus::COMPLETED, Event::query()->findOrFail($arenaPastEventId)->status);
            $this->assertSame(EventStatus::PUBLISHED, Event::query()->findOrFail($arenaFutureEventId)->status);
        });

        // Seed pending outbox messages for both tenants and verify toEnvelope() + CLI dispatch
        $tenantContext->runAs(self::LUNA_TENANT_ID, function () use ($lunaPastEventId): void {
            $msg = OutboxMessage::query()->create([
                'tenant_id' => self::LUNA_TENANT_ID,
                'message_id' => (string) Str::uuid(),
                'event_type' => 'event.cancelled',
                'routing_key' => 'event.cancelled',
                'correlation_id' => (string) Str::uuid(),
                'payload' => ['event_id' => $lunaPastEventId, 'reason' => 'Test'],
                'created_at' => now()->utc(),
                'published_at' => null,
                'attempts' => 0,
            ]);
            $this->assertSame(self::LUNA_TENANT_ID, $msg->toEnvelope()['tenant_id']);
        });

        $tenantContext->runAs(self::ARENA_TENANT_ID, static function () use ($arenaFutureEventId): void {
            OutboxMessage::query()->create([
                'tenant_id' => self::ARENA_TENANT_ID,
                'message_id' => (string) Str::uuid(),
                'event_type' => 'event.cancelled',
                'routing_key' => 'event.cancelled',
                'correlation_id' => (string) Str::uuid(),
                'payload' => ['event_id' => $arenaFutureEventId, 'reason' => 'Test'],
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

        $this->artisan('events:dispatch-outbox')->assertExitCode(0);
        $this->assertNull($tenantContext->id());
        $this->assertCount(2, $published);

        $tenantIds = array_map(static fn (array $env): string => (string) $env['tenant_id'], $published);
        sort($tenantIds);
        $this->assertSame([self::LUNA_TENANT_ID, self::ARENA_TENANT_ID], $tenantIds);
    }

    private function seedEvent(TenantContext $tenantContext, string $tenantId, \Carbon\CarbonInterface $endsAt): string
    {
        return $tenantContext->runAs($tenantId, static function () use ($tenantId, $endsAt): string {
            $organizer = Organizer::query()->create([
                'tenant_id' => $tenantId,
                'name' => 'Org '.$tenantId,
                'contact_email' => 'org-'.Str::random(6).'@example.test',
            ]);

            $event = Event::query()->create([
                'tenant_id' => $tenantId,
                'organizer_id' => $organizer->id,
                'title' => 'Concert '.Str::random(5),
                'description' => 'Test event',
                'category' => EventCategory::CONCERT->value,
                'venue_name' => 'Main Venue',
                'venue_address' => '123 Main St',
                'starts_at' => $endsAt->copy()->subHours(3),
                'ends_at' => $endsAt,
                'status' => EventStatus::PUBLISHED->value,
            ]);

            return $event->id;
        });
    }
}
