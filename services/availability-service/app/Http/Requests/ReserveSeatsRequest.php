<?php

namespace App\Http\Requests;

use App\DTOs\ReserveSeatsDto;
use Illuminate\Foundation\Http\FormRequest;

class ReserveSeatsRequest extends FormRequest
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
        return [
            'event_id' => ['required', 'uuid'],
            'booking_id' => ['required', 'uuid'],
            'user_id' => ['required', 'uuid'],
            'seat_ids' => ['required', 'array', 'min:1', 'max:20'],
            'seat_ids.*' => ['required', 'uuid', 'distinct'],
            'expires_at' => ['required', 'date', 'after:now'],
        ];
    }

    public function toDto(): ReserveSeatsDto
    {
        $data = $this->validated();

        return new ReserveSeatsDto(
            eventId: $data['event_id'],
            bookingId: $data['booking_id'],
            userId: $data['user_id'],
            seatIds: array_values($data['seat_ids']),
            expiresAt: $data['expires_at'],
        );
    }
}
