<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\TicketStatus;
use App\Exceptions\DomainException;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Ticket;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

class AdminSalesQueryService
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * Paginated tenant-scoped bookings for tenant ADMIN sales console.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listBookings(array $filters): array
    {
        $tenantId = $this->tenantContext->idOrFail();
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));

        $query = Booking::query()
            ->with('items')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['event_id'])) {
            $query->where('event_id', (string) $filters['event_id']);
        }

        if (! empty($filters['status'])) {
            $status = strtoupper(trim((string) $filters['status']));
            if (BookingStatus::tryFrom($status) !== null) {
                $query->where('status', $status);
            }
        }

        if (! empty($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse((string) $filters['from'])->utc());
        }

        if (! empty($filters['to'])) {
            $query->where('created_at', '<=', Carbon::parse((string) $filters['to'])->utc());
        }

        $paginator = $query->paginate(perPage: $perPage, page: $page);

        $data = array_map(function (Booking $booking): array {
            $seatIds = [];
            $seatLabels = [];
            $seats = [];

            foreach ($booking->items as $item) {
                /** @var BookingItem $item */
                $label = trim("{$item->section_name} {$item->row_label}-{$item->seat_number}");
                $seatIds[] = $item->seat_id;
                $seatLabels[] = $label;
                $seats[] = [
                    'seat_id' => $item->seat_id,
                    'section_name' => $item->section_name,
                    'row_label' => $item->row_label,
                    'seat_number' => $item->seat_number,
                    'label' => $label,
                ];
            }

            return [
                'id' => $booking->id,
                'tenant_id' => $booking->tenant_id,
                'event_id' => $booking->event_id,
                'user_id' => $booking->user_id,
                'buyer' => [
                    'user_id' => $booking->user_id,
                    'identifier' => $booking->user_id,
                ],
                'seat_count' => count($seats),
                'seats' => $seats,
                'seats_summary' => [
                    'count' => count($seats),
                    'seat_ids' => $seatIds,
                    'labels' => $seatLabels,
                ],
                'status' => $booking->status->value,
                'total_amount_cents' => $booking->total_amount_cents,
                'total_amount' => round($booking->total_amount_cents / 100, 2),
                'currency' => $booking->currency,
                'expires_at' => $booking->expires_at?->utc()->toIso8601String(),
                'confirmed_at' => $booking->confirmed_at?->utc()->toIso8601String(),
                'cancelled_at' => $booking->cancelled_at?->utc()->toIso8601String(),
                'created_at' => $booking->created_at?->utc()->toIso8601String(),
            ];
        }, $paginator->items());

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    /**
     * Paginated tenant-scoped tickets for a specific event (ISSUED / VOIDED) with anti-enumeration.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listEventTickets(string $eventId, array $filters, ?string $correlationId = null): array
    {
        $tenantId = $this->tenantContext->idOrFail();
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($filters['per_page'] ?? 50)));

        $hasLocalActivity = Ticket::query()
            ->where('tenant_id', $tenantId)
            ->where('event_id', $eventId)
            ->exists()
            || Booking::query()
                ->where('tenant_id', $tenantId)
                ->where('event_id', $eventId)
                ->exists();

        if (! $hasLocalActivity && ! $this->eventBelongsToTenant($eventId, $tenantId, $correlationId)) {
            throw new DomainException(
                message: 'The requested event was not found.',
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/event-not-found',
                title: 'Event Not Found',
            );
        }

        $query = Ticket::query()
            ->with('booking')
            ->where('tenant_id', $tenantId)
            ->where('event_id', $eventId)
            ->orderByDesc('issued_at')
            ->orderByDesc('id');

        if (! empty($filters['status'])) {
            $status = strtoupper(trim((string) $filters['status']));
            if (TicketStatus::tryFrom($status) !== null) {
                $query->where('status', $status);
            }
        }

        $paginator = $query->paginate(perPage: $perPage, page: $page);

        $data = array_map(function (Ticket $ticket): array {
            $bookingStatus = $ticket->booking?->status?->value;

            return [
                'id' => $ticket->id,
                'tenant_id' => $ticket->tenant_id,
                'ticket_code' => $ticket->ticket_code,
                'status' => $ticket->status->value,
                'issued_at' => $ticket->issued_at?->utc()->toIso8601String(),
                'seat_id' => $ticket->seat_id,
                'section_name' => $ticket->section_name,
                'row_label' => $ticket->row_label,
                'seat_number' => $ticket->seat_number,
                'seat' => [
                    'seat_id' => $ticket->seat_id,
                    'section_name' => $ticket->section_name,
                    'row_label' => $ticket->row_label,
                    'seat_number' => $ticket->seat_number,
                ],
                'booking_id' => $ticket->booking_id,
                'booking_status' => $bookingStatus,
                'user_id' => $ticket->user_id,
                'booking' => [
                    'id' => $ticket->booking_id,
                    'status' => $bookingStatus,
                    'buyer_user_id' => $ticket->user_id,
                    'buyer_identifier' => $ticket->user_id,
                ],
            ];
        }, $paginator->items());

        return [
            'event_id' => $eventId,
            'tenant_id' => $tenantId,
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    /**
     * Confirm whether an event with zero local bookings/tickets belongs to the active tenant via events-service.
     */
    private function eventBelongsToTenant(string $eventId, string $tenantId, ?string $correlationId): bool
    {
        $eventsUrl = rtrim((string) config('services_internal.events_url', ''), '/');
        if ($eventsUrl === '') {
            return false;
        }

        $headers = [
            'Accept' => 'application/json',
            'X-Tenant-Id' => $tenantId,
        ];

        $tenantSlug = $this->tenantContext->slug();
        if ($tenantSlug !== null) {
            $headers['X-Tenant-Slug'] = $tenantSlug;
        }

        if ($correlationId !== null && $correlationId !== '') {
            $headers['X-Correlation-Id'] = $correlationId;
        }

        try {
            $response = Http::connectTimeout(2)
                ->timeout(3)
                ->withHeaders($headers)
                ->get("{$eventsUrl}/api/v1/events/{$eventId}");

            return $response->status() === 200;
        } catch (Throwable) {
            // Anti-enumeration safe default when ownership cannot be confirmed.
            return false;
        }
    }
}
