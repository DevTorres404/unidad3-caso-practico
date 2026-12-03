<?php

namespace App\Http\Requests;

use App\DTOs\ReleaseSeatsDto;
use App\Enums\ReleaseReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReleaseSeatsRequest extends FormRequest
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
            'reason' => ['required', 'string', Rule::in(ReleaseReason::values())],
        ];
    }

    public function toDto(): ReleaseSeatsDto
    {
        $data = $this->validated();

        return new ReleaseSeatsDto(
            bookingId: $data['booking_id'],
            seatIds: array_values($data['seat_ids']),
            reason: ReleaseReason::from($data['reason']),
        );
    }
}
