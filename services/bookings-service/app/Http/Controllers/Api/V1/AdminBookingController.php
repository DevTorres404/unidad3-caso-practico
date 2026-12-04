<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BookingStatus;
use App\Enums\TicketStatus;
use App\Http\Controllers\Controller;
use App\Services\AdminSalesQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminBookingController extends Controller
{
    public function __construct(
        private readonly AdminSalesQueryService $salesQueryService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'event_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'nullable', 'string', Rule::in(array_column(BookingStatus::cases(), 'value'))],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
        ]);

        return response()->json($this->salesQueryService->listBookings($validated));
    }

    public function eventTickets(Request $request, string $eventId): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'status' => ['sometimes', 'nullable', 'string', Rule::in(array_column(TicketStatus::cases(), 'value'))],
        ]);

        $correlationId = $request->attributes->get('correlation_id');

        return response()->json(
            $this->salesQueryService->listEventTickets(
                eventId: $eventId,
                filters: $validated,
                correlationId: is_string($correlationId) ? $correlationId : null,
            )
        );
    }
}
