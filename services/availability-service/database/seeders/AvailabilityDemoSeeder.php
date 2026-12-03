<?php

namespace Database\Seeders;

use Database\Seeders\Support\DemoDataset as Demo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AvailabilityDemoSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (Demo::data()['events'] as $event) {
                if ($event['status'] === 'DRAFT') continue;
                foreach (Demo::data()['sections'] as $spec) {
                    $section = Demo::section($event['key'], $spec['key']);
                    for ($row = 0; $row < $section['rows_count']; $row++) {
                        for ($number = 1; $number <= $section['seats_per_row']; $number++) {
                            $seat = Demo::seatRow($event, $section, chr(65 + $row), $number);
                            $existing = DB::table('seats')->where('event_id', $seat['event_id'])
                                ->where('section_id', $seat['section_id'])->where('row_label', $seat['row_label'])
                                ->where('seat_number', $seat['seat_number'])->first();
                            if ($existing && $existing->id !== $seat['id']) {
                                throw new \RuntimeException('Demo seat coordinates already have another ID. No live seat IDs or reservations were replaced.');
                            }
                            DB::table('seats')->insertOrIgnore($seat);
                        }
                    }
                }
                $this->processed('event.seats.initialized', $event['key']);
                if ($event['status'] === 'CANCELLED') $this->processed('event.cancelled', $event['key']);
            }
            foreach (Demo::data()['bookings'] as $booking) {
                if ($booking['payment_status'] === 'APPROVED') $this->processed('booking.confirmed', $booking['key']);
                if ($booking['status'] === 'CANCELLED') $this->processed('booking.cancelled', $booking['key']);
                if ($booking['status'] === 'EXPIRED') $this->processed('booking.expired', $booking['key']);
            }
        });
    }

    private function processed(string $type, string $key): void
    {
        DB::table('processed_messages')->insertOrIgnore(['message_id' => Demo::messageId($type, $key),
            'event_type' => $type, 'processed_at' => Demo::anchor()]);
    }
}
