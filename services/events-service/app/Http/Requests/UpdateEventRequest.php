<?php

namespace App\Http\Requests;

use App\DTOs\UpdateEventDto;
use App\Enums\EventCategory;
use App\Enums\EventStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEventRequest extends FormRequest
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
            'title' => ['sometimes', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'image_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'category' => ['sometimes', 'string', Rule::in(EventCategory::values())],
            'venue_name' => ['sometimes', 'string', 'max:150'],
            'venue_address' => ['sometimes', 'string', 'max:255'],
            'starts_at' => ['sometimes', 'date'],
            'ends_at' => ['sometimes', 'date'],
            'status' => ['sometimes', 'string', Rule::in(EventStatus::values())],
        ];
    }

    public function toDto(): UpdateEventDto
    {
        $data = $this->validated();

        return new UpdateEventDto(
            title: $data['title'] ?? null,
            description: array_key_exists('description', $data) ? $data['description'] : null,
            category: isset($data['category']) ? EventCategory::from($data['category']) : null,
            venueName: $data['venue_name'] ?? null,
            venueAddress: $data['venue_address'] ?? null,
            startsAt: $data['starts_at'] ?? null,
            endsAt: $data['ends_at'] ?? null,
            status: isset($data['status']) ? EventStatus::from($data['status']) : null,
            imageUrl: array_key_exists('image_url', $data) ? $data['image_url'] : null,
        );
    }
}
