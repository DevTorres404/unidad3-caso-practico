<?php

namespace Database\Seeders;

use App\Tenancy\TenantContext;
use Database\Seeders\Support\DemoDataset as Demo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class EventsDemoSeeder extends Seeder
{
    public function run(): void
    {
        $tenantContext = app(TenantContext::class);

        foreach (Demo::tenants() as $tenant) {
            $tenantKey = (string) $tenant['key'];
            $tenantId = (string) $tenant['id'];
            $tenantSlug = (string) $tenant['slug'];

            $tenantContext->runAs($tenantId, function () use ($tenantKey, $tenantId): void {
                foreach (Demo::organizersForTenant($tenantKey) as $organizer) {
                    DB::table('organizers')->insertOrIgnore(Demo::organizerRow($organizer));
                }

                foreach (Demo::eventsForTenant($tenantKey) as $event) {
                    $eventRow = Demo::eventRow($event);
                    DB::table('events')->insertOrIgnore($eventRow);

                    foreach (Demo::data()['sections'] as $spec) {
                        DB::table('sections')->insertOrIgnore(Demo::sectionRow($event, $spec));
                    }

                    if ($event['status'] !== 'DRAFT') {
                        DB::table('outbox_messages')->insertOrIgnore(Demo::outbox(
                            $tenantId,
                            'event.seats.initialized',
                            $event['key'],
                            [
                                'event_id' => $eventRow['id'],
                                'sections' => Demo::sectionsPayload($event['key']),
                            ],
                            $eventRow['created_at'],
                        ));
                    }

                    if ($event['status'] === 'CANCELLED') {
                        DB::table('outbox_messages')->insertOrIgnore(Demo::outbox(
                            $tenantId,
                            'event.cancelled',
                            $event['key'],
                            [
                                'event_id' => $eventRow['id'],
                                'cancelled_at' => Demo::anchor()->subMinutes(30)->toIso8601String(),
                            ],
                            Demo::anchor()->subMinutes(30),
                        ));
                    }
                }
            }, $tenantSlug);

            if (! app()->environment('testing')) {
                try {
                    Cache::increment("events:tenant:{$tenantId}:catalog:version");
                } catch (\Throwable) {
                    // Best-effort cache invalidation during seeding.
                }
            }
        }
    }
}
