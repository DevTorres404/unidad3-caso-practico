<?php

namespace App\Http\Requests;

use App\Services\TenantRegistryService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTenantRequest extends FormRequest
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
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'status' => ['sometimes', 'string', Rule::in([
                TenantRegistryService::STATUS_ACTIVE,
                TenantRegistryService::STATUS_SUSPENDED,
            ])],
            'branding' => ['sometimes', 'array'],
            'branding.primary_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'branding.logo_url' => ['sometimes', 'nullable', 'url:http,https', 'max:500'],
            'branding.tagline' => ['sometimes', 'nullable', 'string', 'max:200'],
        ];
    }
}
