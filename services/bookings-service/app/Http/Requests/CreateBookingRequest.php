<?php

namespace App\Http\Requests;

use App\DTOs\CreateBookingDto;
use Illuminate\Foundation\Http\FormRequest;

class CreateBookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxSeats = max(1, (int) config('services_internal.max_seats_per_booking', 10));

        return [
            'event_id' => ['required', 'uuid'],
            'seat_ids' => ['required', 'array', 'min:1', "max:{$maxSeats}"],
            'seat_ids.*' => ['required', 'uuid', 'distinct'],
        ];
    }

    public function toDto(): CreateBookingDto
    {
        $data = $this->validated();

        return new CreateBookingDto(
            userId: (string) $this->attributes->get('auth_user_id'),
            eventId: (string) $data['event_id'],
            seatIds: array_values($data['seat_ids']),
            idempotencyKey: (string) $this->attributes->get('idempotency_key'),
        );
    }
}
