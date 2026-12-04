<?php

namespace Database\Seeders;

use App\Tenancy\TenantContext;
use Database\Seeders\Support\DemoDataset as Demo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AvailabilityDemoSeeder extends Seeder
{
    public function run(): void
    {
        $tenantContext = app(TenantContext::class);

        foreach (Demo::tenants() as $tenant) {
            $tenantKey = (string) $tenant['key'];
            $tenantId = (string) $tenant['id'];
            $tenantSlug = (string) $tenant['slug'];

            $tenantContext->runAs($tenantId, function () use ($tenantKey, $tenantId): void {
                foreach (Demo::eventsForTenant($tenantKey) as $event) {
                    if ($event['status'] === 'DRAFT') {
                        continue;
                    }

                    $eventId = Demo::id($event['key']);
                    $hasExistingSeats = DB::table('seats')
                        ->where('tenant_id', $tenantId)
                        ->where('event_id', $eventId)
                        ->exists();

                    $batch = [];
                    foreach (Demo::data()['sections'] as $spec) {
                        $section = Demo::section($event['key'], $spec['key']);
                        for ($row = 0; $row < $section['rows_count']; $row++) {
                            for ($number = 1; $number <= $section['seats_per_row']; $number++) {
                                $seat = Demo::seatRow($event, $section, chr(65 + $row), $number);
                                if (! $hasExistingSeats) {
                                    $batch[] = $seat;

                                    continue;
                                }

                                $existing = DB::table('seats')
                                    ->where('tenant_id', $tenantId)
                                    ->where('event_id', $seat['event_id'])
                                    ->where('section_id', $seat['section_id'])
                                    ->where('row_label', $seat['row_label'])
                                    ->where('seat_number', $seat['seat_number'])
                                    ->first();

                                if ($existing && $existing->id !== $seat['id']) {
                                    throw new \RuntimeException(
                                        'Demo seat coordinates already have another ID. No live seat IDs or reservations were replaced.'
                                    );
                                }

                                DB::table('seats')->insertOrIgnore($seat);
                            }
                        }
                    }

                    if ($batch !== []) {
                        foreach (array_chunk($batch, 200) as $chunk) {
                            DB::table('seats')->insertOrIgnore($chunk);
                        }
                    }

                    $this->processed($tenantId, 'event.seats.initialized', $event['key']);
                    if ($event['status'] === 'CANCELLED') {
                        $this->processed($tenantId, 'event.cancelled', $event['key']);
                    }
                }

                foreach (Demo::bookingsForTenant($tenantKey) as $booking) {
                    if ($booking['payment_status'] === 'APPROVED') {
                        $this->processed($tenantId, 'booking.confirmed', $booking['key']);
                    }
                    if ($booking['status'] === 'CANCELLED') {
                        $this->processed($tenantId, 'booking.cancelled', $booking['key']);
                    }
                    if ($booking['status'] === 'EXPIRED') {
                        $this->processed($tenantId, 'booking.expired', $booking['key']);
                    }
                }
            }, $tenantSlug);
        }
    }

    private function processed(string $tenantId, string $type, string $key): void
    {
        DB::table('processed_messages')->insertOrIgnore([
            'tenant_id' => $tenantId,
            'message_id' => Demo::messageId($type, $tenantId.'/'.$key),
            'event_type' => $type,
            'processed_at' => Demo::anchor(),
        ]);
    }
}
