<?php

namespace App\Services;

use App\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class TenantRegistryService
{
    public const INDEX_KEY = 'gateway:tenants:index';

    public const WRITE_LOCK_KEY = 'gateway:tenants:write-lock';

    public const STATUS_ACTIVE = 'ACTIVE';

    public const STATUS_SUSPENDED = 'SUSPENDED';

    private const TENANT_TTL_SECONDS = 315360000;

    public function seedDefaults(): void
    {
        $this->withWriteLock(function (): void {
            $this->seedDefaultsUnlocked();
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBySlug(string $slug): ?array
    {
        $this->ensureSeeded();

        $normalized = strtolower(trim($slug));
        if ($normalized === '') {
            return null;
        }

        $tenant = Cache::get($this->slugKey($normalized));

        return is_array($tenant) ? $tenant : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(string $tenantId): ?array
    {
        $this->ensureSeeded();

        $normalized = trim($tenantId);
        if ($normalized === '' || ! Str::isUuid($normalized)) {
            return null;
        }

        $tenant = Cache::get($this->idKey($normalized));

        return is_array($tenant) ? $tenant : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $this->ensureSeeded();

        $tenants = [];
        foreach ($this->readIndex() as $tenantId) {
            $tenant = Cache::get($this->idKey($tenantId));
            if (is_array($tenant)) {
                $tenants[] = $tenant;
            }
        }

        return $tenants;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function active(): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (array $tenant): bool => ($tenant['status'] ?? null) === self::STATUS_ACTIVE,
        ));
    }

    /**
     * @param  array<string, mixed>  $tenant
     * @return array<string, mixed>
     */
    public function publicView(array $tenant): array
    {
        return [
            'id' => $tenant['id'],
            'slug' => $tenant['slug'],
            'name' => $tenant['name'],
            'status' => $tenant['status'],
            'branding' => $tenant['branding'] ?? $this->normalizeBranding([]),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function create(array $attributes): array
    {
        /** @var array<string, mixed> $tenant */
        $tenant = $this->withWriteLock(function () use ($attributes): array {
            $this->ensureSeededUnlocked();

            $slug = strtolower(trim((string) ($attributes['slug'] ?? '')));
            $id = isset($attributes['id']) && is_string($attributes['id']) && Str::isUuid($attributes['id'])
                ? $attributes['id']
                : (string) Str::uuid();

            $status = strtoupper((string) ($attributes['status'] ?? self::STATUS_ACTIVE));
            $now = CarbonImmutable::now('UTC')->toIso8601ZuluString();

            $tenant = [
                'id' => $id,
                'slug' => $slug,
                'name' => trim((string) ($attributes['name'] ?? $slug)),
                'status' => $status,
                'branding' => $this->normalizeBranding(is_array($attributes['branding'] ?? null) ? $attributes['branding'] : []),
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (! Cache::add($this->slugKey($slug), $tenant, self::TENANT_TTL_SECONDS)) {
                throw new DomainException(
                    message: 'A tenant with this slug already exists.',
                    statusCode: 409,
                    errorType: 'https://ticketing.local/errors/tenant-already-exists',
                    title: 'Tenant Already Exists',
                );
            }

            Cache::forever($this->slugKey($slug), $tenant);
            Cache::forever($this->idKey($id), $tenant);

            $index = $this->readIndex();
            if (! in_array($id, $index, true)) {
                $index[] = $id;
            }
            Cache::forever(self::INDEX_KEY, array_values(array_unique($index)));

            return $tenant;
        });

        return $tenant;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function update(string $tenantId, array $attributes): array
    {
        /** @var array<string, mixed> $updated */
        $updated = $this->withWriteLock(function () use ($tenantId, $attributes): array {
            $this->ensureSeededUnlocked();

            $normalizedId = trim($tenantId);
            $tenant = ($normalizedId !== '' && Str::isUuid($normalizedId))
                ? Cache::get($this->idKey($normalizedId))
                : null;

            if (! is_array($tenant)) {
                throw new DomainException(
                    message: 'The requested tenant does not exist.',
                    statusCode: 404,
                    errorType: 'https://ticketing.local/errors/tenant-not-found',
                    title: 'Tenant Not Found',
                );
            }

            if (array_key_exists('name', $attributes) && is_string($attributes['name'])) {
                $tenant['name'] = trim($attributes['name']);
            }

            if (array_key_exists('status', $attributes) && is_string($attributes['status'])) {
                $tenant['status'] = strtoupper($attributes['status']);
            }

            if (array_key_exists('branding', $attributes) && is_array($attributes['branding'])) {
                $existingBranding = is_array($tenant['branding'] ?? null) ? $tenant['branding'] : [];
                $tenant['branding'] = $this->normalizeBranding(array_merge($existingBranding, $attributes['branding']));
            }

            $tenant['updated_at'] = CarbonImmutable::now('UTC')->toIso8601ZuluString();

            Cache::forever($this->slugKey((string) $tenant['slug']), $tenant);
            Cache::forever($this->idKey((string) $tenant['id']), $tenant);

            return $tenant;
        });

        return $updated;
    }

    /**
     * @return array<string, mixed>
     */
    public function setStatus(string $tenantId, string $status): array
    {
        return $this->update($tenantId, ['status' => $status]);
    }

    public function delete(string $tenantId): void
    {
        $this->withWriteLock(function () use ($tenantId): void {
            $normalizedId = trim($tenantId);
            if ($normalizedId === '' || ! Str::isUuid($normalizedId)) {
                return;
            }

            $tenant = Cache::get($this->idKey($normalizedId));
            if (is_array($tenant) && isset($tenant['slug']) && is_string($tenant['slug'])) {
                Cache::forget($this->slugKey($tenant['slug']));
            }

            Cache::forget($this->idKey($normalizedId));

            $index = array_values(array_filter(
                $this->readIndex(),
                static fn (string $id): bool => $id !== $normalizedId,
            ));
            Cache::forever(self::INDEX_KEY, $index);
        });
    }

    public function slugKey(string $slug): string
    {
        return 'gateway:tenants:slug:'.strtolower(trim($slug));
    }

    public function idKey(string $tenantId): string
    {
        return 'gateway:tenants:id:'.trim($tenantId);
    }

    private function ensureSeeded(): void
    {
        if (Cache::get(self::INDEX_KEY) === null) {
            $this->seedDefaults();
        }
    }

    private function ensureSeededUnlocked(): void
    {
        if (Cache::get(self::INDEX_KEY) === null) {
            $this->seedDefaultsUnlocked();
        }
    }

    private function seedDefaultsUnlocked(): void
    {
        $configured = config('gateway.tenants', []);
        if (! is_array($configured)) {
            return;
        }

        $index = $this->readIndex();

        foreach ($configured as $item) {
            if (! is_array($item) || empty($item['id']) || empty($item['slug'])) {
                continue;
            }

            $slug = strtolower(trim((string) $item['slug']));
            $id = (string) $item['id'];

            if (is_array(Cache::get($this->idKey($id))) && is_array(Cache::get($this->slugKey($slug)))) {
                if (! in_array($id, $index, true)) {
                    $index[] = $id;
                }
                continue;
            }

            $now = CarbonImmutable::now('UTC')->toIso8601ZuluString();
            $tenant = [
                'id' => $id,
                'slug' => $slug,
                'name' => trim((string) ($item['name'] ?? $slug)),
                'status' => strtoupper((string) ($item['status'] ?? self::STATUS_ACTIVE)),
                'branding' => $this->normalizeBranding(is_array($item['branding'] ?? null) ? $item['branding'] : []),
                'created_at' => (string) ($item['created_at'] ?? $now),
                'updated_at' => (string) ($item['updated_at'] ?? $now),
            ];

            Cache::add($this->slugKey($slug), $tenant, self::TENANT_TTL_SECONDS);
            Cache::forever($this->slugKey($slug), $tenant);
            Cache::forever($this->idKey($id), $tenant);

            if (! in_array($id, $index, true)) {
                $index[] = $id;
            }
        }

        Cache::forever(self::INDEX_KEY, array_values(array_unique($index)));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withWriteLock(callable $callback): mixed
    {
        return Cache::lock(self::WRITE_LOCK_KEY, 5)->block(3, $callback);
    }

    /**
     * @return list<string>
     */
    private function readIndex(): array
    {
        $index = Cache::get(self::INDEX_KEY);

        if (! is_array($index)) {
            return [];
        }

        return array_values(array_filter($index, static fn (mixed $id): bool => is_string($id) && $id !== ''));
    }

    /**
     * @param  array<string, mixed>  $branding
     * @return array{primary_color: ?string, logo_url: ?string, tagline: ?string}
     */
    private function normalizeBranding(array $branding): array
    {
        return [
            'primary_color' => isset($branding['primary_color']) && is_string($branding['primary_color'])
                ? trim($branding['primary_color'])
                : null,
            'logo_url' => isset($branding['logo_url']) && is_string($branding['logo_url'])
                ? trim($branding['logo_url'])
                : null,
            'tagline' => isset($branding['tagline']) && is_string($branding['tagline'])
                ? trim($branding['tagline'])
                : null,
        ];
    }
}
