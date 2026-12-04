<?php

namespace Database\Seeders\Support;

use Carbon\CarbonImmutable;
use Ramsey\Uuid\Uuid;

/** Shared multitenant fixture definition; mirrored into each service by scripts/sync-demo-seed-data.mjs. */
final class DemoDataset
{
    private static ?array $dataset = null;

    private static ?CarbonImmutable $clock = null;

    public static function data(): array
    {
        return self::$dataset ??= json_decode(
            file_get_contents(dirname(__DIR__).'/data/ticketing-demo.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    public static function anchor(): CarbonImmutable
    {
        // The launcher supplies one identical UTC instant to all containers.
        return self::$clock ??= CarbonImmutable::parse(env('DEMO_SEED_ANCHOR') ?: 'now', 'UTC')->utc();
    }

    public static function id(string $key): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'https://ticketing.local/demo/v2/'.$key)->toString();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function tenants(): array
    {
        return self::data()['tenants'];
    }

    public static function tenantId(string $tenantKey): string
    {
        foreach (self::tenants() as $tenant) {
            if ($tenant['key'] === $tenantKey) {
                return (string) $tenant['id'];
            }
        }

        throw new \InvalidArgumentException('Unknown demo tenant: '.$tenantKey);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function organizersForTenant(string $tenantKey): array
    {
        return array_values(array_filter(
            self::data()['organizers'],
            static fn (array $organizer): bool => ($organizer['tenant_key'] ?? '') === $tenantKey,
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function eventsForTenant(string $tenantKey): array
    {
        return array_values(array_filter(
            self::data()['events'],
            static fn (array $event): bool => ($event['tenant_key'] ?? '') === $tenantKey,
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function bookingsForTenant(string $tenantKey): array
    {
        return array_values(array_filter(
            self::data()['bookings'],
            static fn (array $booking): bool => ($booking['tenant_key'] ?? '') === $tenantKey,
        ));
    }

    public static function event(string $key): array
    {
        foreach (self::data()['events'] as $event) {
            if ($event['key'] === $key) {
                return $event;
            }
        }

        throw new \InvalidArgumentException('Unknown demo event: '.$key);
    }

    public static function organizerRow(array $organizer): array
    {
        return [
            'id' => self::id('organizer/'.$organizer['key']),
            'tenant_id' => self::tenantId($organizer['tenant_key']),
            'name' => $organizer['name'],
            'contact_email' => $organizer['contact_email'],
            'created_at' => self::anchor()->subDays(7),
            'updated_at' => self::anchor(),
        ];
    }

    public static function section(string $eventKey, string $sectionKey): array
    {
        $event = self::event($eventKey);
        $tenantId = self::tenantId($event['tenant_key']);

        foreach (self::data()['sections'] as $section) {
            if ($section['key'] === $sectionKey) {
                return [
                    ...$section,
                    'id' => self::id('section/'.$eventKey.'/'.$sectionKey),
                    'tenant_id' => $tenantId,
                    'event_id' => self::id($eventKey),
                    'currency' => 'USD',
                ];
            }
        }

        throw new \InvalidArgumentException('Unknown demo section: '.$sectionKey);
    }

    public static function sectionRow(array $event, array $spec): array
    {
        return [
            'id' => self::id('section/'.$event['key'].'/'.$spec['key']),
            'tenant_id' => self::tenantId($event['tenant_key']),
            'event_id' => self::id($event['key']),
            'name' => $spec['name'],
            'category' => $spec['category'],
            'price_cents' => $spec['price_cents'],
            'currency' => 'USD',
            'rows_count' => $spec['rows_count'],
            'seats_per_row' => $spec['seats_per_row'],
            'created_at' => self::anchor()->subDays(7),
            'updated_at' => self::anchor(),
        ];
    }

    public static function eventRow(array $event): array
    {
        $start = self::anchor()->startOfDay()->addDays($event['starts_in_days'])->setTime(23, 0);

        return [
            'id' => self::id($event['key']),
            'tenant_id' => self::tenantId($event['tenant_key']),
            'organizer_id' => self::id('organizer/'.$event['organizer_key']),
            'title' => $event['title'],
            'description' => $event['description'],
            'image_url' => $event['image_url'] ?? null,
            'category' => $event['category'],
            'venue_name' => $event['venue_name'],
            'venue_address' => $event['venue_address'],
            'starts_at' => $start,
            'ends_at' => $start->addMinutes($event['duration_minutes']),
            'status' => $event['status'],
            'created_at' => self::anchor()->subDays(7),
            'updated_at' => self::anchor(),
        ];
    }

    public static function bookingTimes(array $booking): array
    {
        $created = self::anchor()->addMinutes($booking['created_minutes']);
        $expires = $created->addSeconds(self::data()['booking_ttl_seconds']);
        $processed = $created->addMinutes(5);

        return [
            'created' => $created,
            'expires' => $expires,
            'processed' => $processed,
            'confirmed' => $booking['payment_status'] === 'APPROVED' ? $processed->addSecond() : null,
            'cancelled' => match (true) {
                $booking['cancellation_reason'] === 'EVENT_CANCELLED' => self::anchor()->subMinutes(30),
                $booking['status'] === 'EXPIRED' => $expires,
                $booking['status'] === 'CANCELLED' => $processed->addSecond(),
                default => null,
            },
        ];
    }

    public static function seatId(string $eventKey, string $sectionKey, string $row, int $number): string
    {
        return self::id('seat/'.$eventKey.'/'.$sectionKey.'/'.$row.'/'.$number);
    }

    public static function seatRow(array $event, array $section, string $row, int $number): array
    {
        $tenantId = self::tenantId($event['tenant_key']);
        $result = [
            'id' => self::seatId($event['key'], $section['key'], $row, $number),
            'tenant_id' => $tenantId,
            'event_id' => self::id($event['key']),
            'section_id' => $section['id'],
            'section_name' => $section['name'],
            'section_category' => $section['category'],
            'price_cents' => $section['price_cents'],
            'row_label' => $row,
            'seat_number' => $number,
            'status' => 'AVAILABLE',
            'current_booking_id' => null,
            'reserved_by_user_id' => null,
            'reserved_until' => null,
            'event_cancelled' => $event['status'] === 'CANCELLED',
            'created_at' => self::anchor()->subDays(7),
            'updated_at' => self::anchor(),
        ];

        foreach (self::bookingsForTenant($event['tenant_key']) as $booking) {
            if (
                $booking['event_key'] !== $event['key']
                || $booking['section_key'] !== $section['key']
                || $booking['row_label'] !== $row
                || ! in_array($number, $booking['seat_numbers'], true)
            ) {
                continue;
            }

            $sold = $booking['status'] === 'CONFIRMED' || $booking['cancellation_reason'] === 'EVENT_CANCELLED';
            if ($booking['status'] === 'PENDING' || $sold) {
                $result['status'] = $sold ? 'SOLD' : 'RESERVED';
                $result['current_booking_id'] = self::id('booking/'.$booking['key']);
                $result['reserved_by_user_id'] = $booking['user_id'];
                $result['reserved_until'] = $sold ? null : self::bookingTimes($booking)['expires'];
            }
        }

        return $result;
    }

    public static function items(array $booking): array
    {
        $tenantId = self::tenantId($booking['tenant_key']);
        $section = self::section($booking['event_key'], $booking['section_key']);
        $created = self::bookingTimes($booking)['created'];

        return array_map(static fn (int $number): array => [
            'id' => self::id('item/'.$booking['key'].'/'.$number),
            'tenant_id' => $tenantId,
            'booking_id' => self::id('booking/'.$booking['key']),
            'seat_id' => self::seatId($booking['event_key'], $booking['section_key'], $booking['row_label'], $number),
            'section_id' => $section['id'],
            'section_name' => $section['name'],
            'row_label' => $booking['row_label'],
            'seat_number' => $number,
            'unit_price_cents' => $section['price_cents'],
            'is_active' => in_array($booking['status'], ['PENDING', 'CONFIRMED'], true),
            'created_at' => $created,
            'updated_at' => self::anchor(),
        ], $booking['seat_numbers']);
    }

    public static function bookingRow(array $booking): array
    {
        $tenantId = self::tenantId($booking['tenant_key']);
        $times = self::bookingTimes($booking);

        return [
            'id' => self::id('booking/'.$booking['key']),
            'tenant_id' => $tenantId,
            'user_id' => $booking['user_id'],
            'event_id' => self::id($booking['event_key']),
            'status' => $booking['status'],
            'total_amount_cents' => array_sum(array_column(self::items($booking), 'unit_price_cents')),
            'currency' => 'USD',
            'expires_at' => $times['expires'],
            'confirmed_at' => $times['confirmed'],
            'cancelled_at' => $times['cancelled'],
            'cancellation_reason' => $booking['cancellation_reason'],
            'idempotency_key' => 'demo-v2-booking-'.$booking['key'],
            'created_at' => $times['created'],
            'updated_at' => self::anchor(),
        ];
    }

    public static function paymentRow(array $booking): array
    {
        $tenantId = self::tenantId($booking['tenant_key']);
        $row = self::bookingRow($booking);
        $times = self::bookingTimes($booking);

        return [
            'id' => self::id('payment/'.$booking['key']),
            'tenant_id' => $tenantId,
            'booking_id' => $row['id'],
            'user_id' => $booking['user_id'],
            'amount_cents' => $row['total_amount_cents'],
            'currency' => 'USD',
            'payment_method' => $booking['payment_method'],
            'status' => $booking['payment_status'],
            'provider_reference' => 'SIM-DEMO-'.self::id('payment/'.$booking['key']),
            'failure_reason' => $booking['payment_status'] === 'REJECTED' ? 'SIMULATED_REJECTION' : null,
            'idempotency_key' => 'demo-v2-payment-'.$booking['key'],
            'processed_at' => $booking['payment_status'] === 'PENDING' ? null : $times['processed'],
            'created_at' => $booking['payment_status'] === 'PENDING' ? $times['created'] : $times['processed'],
            'updated_at' => self::anchor(),
        ];
    }

    public static function ticketRow(array $booking, array $item, string $secret): array
    {
        $tenantId = self::tenantId($booking['tenant_key']);
        $issued = self::bookingTimes($booking)['confirmed'];
        if ($issued === null) {
            throw new \LogicException('A demo ticket requires a historically confirmed booking.');
        }

        $code = 'TKT-'.$issued->format('Y').'-'.strtoupper(substr(hash('sha256', $tenantId.'|'.$item['id']), 0, 8));
        $rawData = implode('|', [
            $tenantId,
            $code,
            self::id($booking['event_key']),
            $item['seat_id'],
            $issued->toIso8601String(),
        ]);

        return [
            'id' => self::id('ticket/'.$item['id']),
            'tenant_id' => $tenantId,
            'booking_id' => $item['booking_id'],
            'booking_item_id' => $item['id'],
            'event_id' => self::id($booking['event_key']),
            'user_id' => $booking['user_id'],
            'seat_id' => $item['seat_id'],
            'section_name' => $item['section_name'],
            'row_label' => $item['row_label'],
            'seat_number' => $item['seat_number'],
            'ticket_code' => $code,
            'qr_payload' => $rawData.'|'.hash_hmac('sha256', $rawData, $secret),
            'status' => $booking['status'] === 'CONFIRMED' ? 'ISSUED' : 'VOIDED',
            'issued_at' => $issued,
        ];
    }

    public static function messageId(string $type, string $key): string
    {
        return self::id('message/'.$type.'/'.$key);
    }

    public static function outbox(string $tenantId, string $type, string $key, array $payload, CarbonImmutable $at): array
    {
        return [
            'id' => self::id('outbox/'.$tenantId.'/'.$type.'/'.$key),
            'tenant_id' => $tenantId,
            'message_id' => self::messageId($type, $tenantId.'/'.$key),
            'event_type' => $type,
            'routing_key' => $type,
            'correlation_id' => self::id('correlation/'.$tenantId.'/'.$key),
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => $at,
            // Historical examples only: the real relay must never replay this fixture state.
            'published_at' => $at->addSecond(),
            'attempts' => 1,
        ];
    }

    public static function receipt(
        string $tenantId,
        string $key,
        string $userId,
        string $path,
        array $request,
        array $response,
    ): array {
        $canonical = function (mixed $value) use (&$canonical): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($canonical, $value);
        };

        return [
            'tenant_id' => $tenantId,
            'idempotency_key' => $key,
            'request_hash' => hash(
                'sha256',
                $tenantId.'|'.$userId.'|POST|'.$path.'|'.json_encode($canonical($request), JSON_THROW_ON_ERROR),
            ),
            'response_status' => 201,
            'response_body' => json_encode($response, JSON_THROW_ON_ERROR),
            'expires_at' => self::anchor()->addDay(),
        ];
    }

    public static function sectionsPayload(string $eventKey): array
    {
        return array_map(static function (array $spec) use ($eventKey): array {
            $section = self::section($eventKey, $spec['key']);

            return [
                'section_id' => $section['id'],
                'name' => $section['name'],
                'category' => $section['category'],
                'price_cents' => $section['price_cents'],
                'rows_count' => $section['rows_count'],
                'seats_per_row' => $section['seats_per_row'],
            ];
        }, self::data()['sections']);
    }
}
