<?php

namespace App\Http\Requests;

use App\DTOs\ConfirmSeatsDto;
use Illuminate\Foundation\Http\FormRequest;

class ConfirmSeatsRequest extends FormRequest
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
            'booking_id' => ['required', 'uuid'],
            'seat_ids' => ['required', 'array', 'min:1', 'max:20'],
            'seat_ids.*' => ['required', 'uuid', 'distinct'],
            'confirmed_at' => ['required', 'date'],
        ];
    }

    public function toDto(): ConfirmSeatsDto
    {
        $data = $this->validated();

        return new ConfirmSeatsDto(
            bookingId: $data['booking_id'],
            seatIds: array_values($data['seat_ids']),
            confirmedAt: $data['confirmed_at'],
        );
    }
}
