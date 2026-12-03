<?php

namespace App\Http\Requests;

use App\DTOs\UpsertSectionDto;
use App\Enums\SectionCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpsertSectionRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'category' => ['required', 'string', Rule::in(SectionCategory::values())],
            'price_cents' => ['required', 'integer', 'min:1'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'rows_count' => ['required', 'integer', 'min:1', 'max:26'],
            'seats_per_row' => ['required', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function toDto(): UpsertSectionDto
    {
        $data = $this->validated();

        return new UpsertSectionDto(
            name: $data['name'],
            category: SectionCategory::from($data['category']),
            priceCents: (int) $data['price_cents'],
            currency: strtoupper((string) ($data['currency'] ?? 'USD')),
            rowsCount: (int) $data['rows_count'],
            seatsPerRow: (int) $data['seats_per_row'],
        );
    }
}
