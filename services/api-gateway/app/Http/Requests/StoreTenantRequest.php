<?php

namespace App\Http\Requests;

use App\Services\TenantRegistryService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTenantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('slug'))) {
            $this->merge([
                'slug' => trim($this->input('slug')),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $reserved = config('gateway.reserved_subdomains', ['www', 'api', 'admin', 'localhost']);
        if (! is_array($reserved)) {
            $reserved = ['www', 'api', 'admin', 'localhost'];
        }
        $reserved = array_values(array_unique([...$reserved, 'platform']));

        return [
            'slug' => [
                'required',
                'string',
                'min:3',
                'max:63',
                'regex:/^[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])$/',
                Rule::notIn($reserved),
            ],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'status' => ['sometimes', 'string', Rule::in([
                TenantRegistryService::STATUS_ACTIVE,
                TenantRegistryService::STATUS_SUSPENDED,
            ])],
            'branding' => ['sometimes', 'array'],
            'branding.primary_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'branding.logo_url' => ['sometimes', 'nullable', 'url:http,https', 'max:500'],
            'branding.tagline' => ['sometimes', 'nullable', 'string', 'max:200'],
            'admin' => ['sometimes', 'nullable', 'array'],
            'admin.name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'admin.email' => ['required_with:admin', 'email', 'max:180'],
            'admin.password' => ['required_with:admin', 'string', 'min:8', 'max:128'],
        ];
    }
}
