<?php

namespace App\Http\Requests;

use App\DTOs\CreateEventDto;
use App\Enums\EventCategory;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateEventRequest extends FormRequest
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
        $tenantId = app(TenantContext::class)->idOrFail();

        return [
            'organizer_id' => [
                'required',
                'uuid',
                Rule::exists('organizers', 'id')->where('tenant_id', $tenantId),
            ],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:4000'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'category' => ['required', 'string', Rule::in(EventCategory::values())],
            'venue_name' => ['required', 'string', 'max:150'],
            'venue_address' => ['required', 'string', 'max:255'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ];
    }

    public function toDto(): CreateEventDto
    {
        $data = $this->validated();

        return new CreateEventDto(
            organizerId: $data['organizer_id'],
            title: $data['title'],
            description: $data['description'] ?? null,
            category: EventCategory::from($data['category']),
            venueName: $data['venue_name'],
            venueAddress: $data['venue_address'],
            startsAt: $data['starts_at'],
            endsAt: $data['ends_at'],
            imageUrl: $data['image_url'] ?? null,
        );
    }
}
