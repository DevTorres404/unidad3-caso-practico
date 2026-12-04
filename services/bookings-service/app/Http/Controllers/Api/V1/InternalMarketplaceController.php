<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InternalMarketplaceController extends Controller
{
    public function userBookings(Request $request, string $userId): JsonResponse
    {
        $tenantIds = $this->parseTenantIds($request->query('tenant_ids'));

        if ($tenantIds !== null && $tenantIds === []) {
            return response()->json(['data' => []]);
        }

        $normalizedUserId = strtolower($userId);

        $rows = DB::connection()->getDriverName() === 'pgsql'
            ? DB::select('SELECT * FROM public.marketplace_user_bookings(?::uuid)', [$normalizedUserId])
            : $this->queryUserBookingsFallback($normalizedUserId);

        $data = [];
        foreach ($rows as $row) {
            $tenantId = strtolower((string) $row->tenant_id);
            if ($tenantIds !== null && ! in_array($tenantId, $tenantIds, true)) {
                continue;
            }

            $rawItems = is_string($row->items_json)
                ? json_decode($row->items_json, true)
                : (is_array($row->items_json) ? $row->items_json : []);

            $items = [];
            if (is_array($rawItems)) {
                foreach ($rawItems as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $items[] = [
                        'id' => (string) ($item['id'] ?? ''),
                        'seat_id' => (string) ($item['seat_id'] ?? ''),
                        'section_id' => (string) ($item['section_id'] ?? ''),
                        'section_name' => (string) ($item['section_name'] ?? ''),
                        'row_label' => (string) ($item['row_label'] ?? ''),
                        'seat_number' => (int) ($item['seat_number'] ?? 0),
                        'unit_price_cents' => (int) ($item['unit_price_cents'] ?? 0),
                        'is_active' => (bool) ($item['is_active'] ?? true),
                    ];
                }
            }

            $data[] = [
                'id' => (string) $row->id,
                'tenant_id' => $tenantId,
                'user_id' => strtolower((string) $row->user_id),
                'event_id' => strtolower((string) $row->event_id),
                'status' => (string) $row->status,
                'total_amount_cents' => (int) $row->total_amount_cents,
                'currency' => (string) $row->currency,
                'expires_at' => $this->toIso8601($row->expires_at),
                'confirmed_at' => $this->toIso8601($row->confirmed_at),
                'cancelled_at' => $this->toIso8601($row->cancelled_at),
                'cancellation_reason' => $row->cancellation_reason !== null ? (string) $row->cancellation_reason : null,
                'items' => $items,
                'created_at' => $this->toIso8601($row->created_at),
                'updated_at' => $this->toIso8601($row->updated_at),
            ];
        }

        return response()->json([
            'data' => $data,
        ]);
    }

    public function bookingTenant(string $bookingId): JsonResponse
    {
        $normalizedId = strtolower($bookingId);

        $row = DB::connection()->getDriverName() === 'pgsql'
            ? (DB::select('SELECT booking_id, tenant_id, user_id, status FROM public.marketplace_booking_owner_tenant(?::uuid)', [$normalizedId])[0] ?? null)
            : DB::table('bookings')
                ->selectRaw('id AS booking_id, tenant_id, user_id, status')
                ->where('id', $normalizedId)
                ->first();

        if ($row === null) {
            throw new DomainException(
                message: 'Booking not found.',
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/booking-not-found',
                title: 'Booking Not Found',
            );
        }

        return response()->json([
            'booking_id' => (string) $row->booking_id,
            'tenant_id' => strtolower((string) $row->tenant_id),
            'user_id' => strtolower((string) $row->user_id),
            'status' => (string) $row->status,
        ]);
    }

    public function ticketTenant(string $ticketCode): JsonResponse
    {
        $row = DB::connection()->getDriverName() === 'pgsql'
            ? (DB::select('SELECT ticket_id, ticket_code, booking_id, tenant_id, user_id, status FROM public.marketplace_ticket_owner_tenant(?::text)', [$ticketCode])[0] ?? null)
            : DB::table('tickets')
                ->selectRaw('id AS ticket_id, ticket_code, booking_id, tenant_id, user_id, status')
                ->where('ticket_code', $ticketCode)
                ->first();

        if ($row === null) {
            throw new DomainException(
                message: 'Ticket not found.',
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/ticket-not-found',
                title: 'Ticket Not Found',
            );
        }

        return response()->json([
            'ticket_id' => (string) $row->ticket_id,
            'ticket_code' => (string) $row->ticket_code,
            'booking_id' => strtolower((string) $row->booking_id),
            'tenant_id' => strtolower((string) $row->tenant_id),
            'user_id' => strtolower((string) $row->user_id),
            'status' => (string) $row->status,
        ]);
    }

    /**
     * @return list<string>|null
     */
    private function parseTenantIds(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        if (! is_array($raw)) {
            throw new DomainException(
                message: 'The tenant_ids query parameter must be an array of UUIDs.',
                statusCode: 422,
                errorType: 'https://ticketing.local/errors/validation-failed',
                title: 'Validation Failed',
                errors: ['tenant_ids' => ['The tenant_ids field must be an array.']],
            );
        }

        $parsed = [];
        foreach ($raw as $item) {
            if (! is_string($item) || ! Str::isUuid($item)) {
                throw new DomainException(
                    message: 'Each tenant_ids entry must be a valid UUID.',
                    statusCode: 422,
                    errorType: 'https://ticketing.local/errors/validation-failed',
                    title: 'Validation Failed',
                    errors: ['tenant_ids' => ['Each tenant_ids entry must be a valid UUID.']],
                );
            }
            $parsed[] = strtolower($item);
        }

        return array_values(array_unique($parsed));
    }

    /**
     * @return list<object>
     */
    private function queryUserBookingsFallback(string $userId): array
    {
        $bookings = DB::table('bookings')
            ->where('user_id', $userId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->all();

        foreach ($bookings as $booking) {
            $items = DB::table('booking_items')
                ->where('tenant_id', $booking->tenant_id)
                ->where('booking_id', $booking->id)
                ->orderBy('row_label')
                ->orderBy('seat_number')
                ->get([
                    'id',
                    'seat_id',
                    'section_id',
                    'section_name',
                    'row_label',
                    'seat_number',
                    'unit_price_cents',
                    'is_active',
                ])
                ->all();

            $booking->items_json = json_encode($items, JSON_THROW_ON_ERROR);
        }

        return $bookings;
    }

    private function toIso8601(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse((string) $value)->utc()->toIso8601String();
    }
}
