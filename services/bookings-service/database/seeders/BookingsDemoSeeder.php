<?php

namespace Database\Seeders;

use App\Tenancy\TenantContext;
use Database\Seeders\Support\DemoDataset as Demo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class BookingsDemoSeeder extends Seeder
{
    public function run(): void
    {
        $secret = (string) config('services_internal.ticket_signing_secret');
        if ($secret === '') {
            throw new \RuntimeException('Configure TICKET_SIGNING_SECRET before creating demo tickets.');
        }

        $tenantContext = app(TenantContext::class);

        foreach (Demo::tenants() as $tenant) {
            $tenantKey = (string) $tenant['key'];
            $tenantId = (string) $tenant['id'];
            $tenantSlug = (string) $tenant['slug'];

            $tenantContext->runAs($tenantId, function () use ($tenantKey, $tenantId, $secret): void {
                foreach (Demo::bookingsForTenant($tenantKey) as $booking) {
                    $row = Demo::bookingRow($booking);

                    // Preserve demo bookings that have since been paid, cancelled, or expired through the application.
                    if (DB::table('bookings')->where('tenant_id', $tenantId)->where('id', $row['id'])->exists()) {
                        continue;
                    }

                    DB::table('bookings')->insert($row);
                    $items = Demo::items($booking);
                    DB::table('booking_items')->insert($items);

                    $seatIds = array_column($items, 'seat_id');
                    sort($seatIds, SORT_STRING);
                    $times = Demo::bookingTimes($booking);

                    $responseItems = array_map(static function (array $item): array {
                        unset($item['tenant_id'], $item['booking_id'], $item['is_active'], $item['created_at'], $item['updated_at']);

                        return $item;
                    }, $items);

                    $originalResponse = [
                        ...$row,
                        'status' => 'PENDING',
                        'items' => $responseItems,
                        'expires_at' => $times['expires']->toIso8601String(),
                        'confirmed_at' => null,
                        'cancelled_at' => null,
                        'cancellation_reason' => null,
                        'created_at' => $times['created']->toIso8601String(),
                        'updated_at' => $times['created']->toIso8601String(),
                    ];
                    unset($originalResponse['idempotency_key']);

                    DB::table('idempotency_records')->insertOrIgnore(Demo::receipt(
                        $tenantId,
                        $row['idempotency_key'],
                        $row['user_id'],
                        'api/v1/bookings',
                        ['event_id' => $row['event_id'], 'seat_ids' => $seatIds],
                        ['data' => $originalResponse],
                    ));

                    $payload = [
                        'booking_id' => $row['id'],
                        'event_id' => $row['event_id'],
                        'user_id' => $row['user_id'],
                        'seat_ids' => $seatIds,
                    ];

                    DB::table('outbox_messages')->insertOrIgnore(Demo::outbox(
                        $tenantId,
                        'booking.created',
                        $booking['key'],
                        [
                            ...$payload,
                            'total_amount_cents' => $row['total_amount_cents'],
                            'expires_at' => $times['expires']->toIso8601String(),
                        ],
                        $times['created'],
                    ));

                    if ($booking['payment_status'] === 'APPROVED') {
                        $codes = [];
                        foreach ($items as $item) {
                            $ticket = Demo::ticketRow($booking, $item, $secret);
                            DB::table('tickets')->insert($ticket);
                            $codes[] = $ticket['ticket_code'];
                        }

                        DB::table('outbox_messages')->insertOrIgnore(Demo::outbox(
                            $tenantId,
                            'booking.confirmed',
                            $booking['key'],
                            [...$payload, 'confirmed_at' => $times['confirmed']->toIso8601String()],
                            $times['confirmed'],
                        ));

                        DB::table('outbox_messages')->insertOrIgnore(Demo::outbox(
                            $tenantId,
                            'ticket.issued',
                            $booking['key'],
                            [
                                'booking_id' => $row['id'],
                                'event_id' => $row['event_id'],
                                'user_id' => $row['user_id'],
                                'ticket_codes' => $codes,
                                'issued_at' => $times['confirmed']->toIso8601String(),
                            ],
                            $times['confirmed'],
                        ));
                    }

                    if ($booking['status'] === 'CANCELLED') {
                        DB::table('outbox_messages')->insertOrIgnore(Demo::outbox(
                            $tenantId,
                            'booking.cancelled',
                            $booking['key'],
                            [
                                ...$payload,
                                'reason' => $row['cancellation_reason'],
                                'cancelled_at' => $times['cancelled']->toIso8601String(),
                            ],
                            $times['cancelled'],
                        ));
                    }

                    if ($booking['status'] === 'EXPIRED') {
                        DB::table('outbox_messages')->insertOrIgnore(Demo::outbox(
                            $tenantId,
                            'booking.expired',
                            $booking['key'],
                            [...$payload, 'expired_at' => $times['expires']->toIso8601String()],
                            $times['expires'],
                        ));
                    }

                    if ($booking['cancellation_reason'] === 'EVENT_CANCELLED') {
                        DB::table('compensation_records')->insertOrIgnore([
                            'id' => Demo::id('compensation/'.$booking['key']),
                            'tenant_id' => $tenantId,
                            'booking_id' => $row['id'],
                            'reason' => 'EVENT_CANCELLED',
                            'amount_cents' => $row['total_amount_cents'],
                            'created_at' => $times['cancelled'],
                        ]);
                    }

                    if (in_array($booking['payment_status'], ['APPROVED', 'REJECTED'], true)) {
                        $type = $booking['payment_status'] === 'APPROVED' ? 'payment.approved' : 'payment.rejected';
                        $this->processed($tenantId, $type, $booking['key']);
                    }
                }

                foreach (Demo::eventsForTenant($tenantKey) as $event) {
                    if ($event['status'] === 'CANCELLED') {
                        $this->processed($tenantId, 'event.cancelled', $event['key']);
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
