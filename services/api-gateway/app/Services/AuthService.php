<?php

namespace App\Services;

use App\Exceptions\DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthService
{
    private const USER_TTL_SECONDS = 315360000;

    public function seedDefaultUsers(TenantRegistryService $tenants): void
    {
        $tenants->seedDefaults();

        $tenantUsers = config('gateway.tenant_users', []);
        if (is_array($tenantUsers)) {
            foreach ($tenantUsers as $tenantSlug => $users) {
                $tenant = $tenants->findBySlug((string) $tenantSlug);
                if ($tenant === null || ! is_array($users)) {
                    continue;
                }

                foreach ($users as $user) {
                    if (! is_array($user) || empty($user['email']) || empty($user['id'])) {
                        continue;
                    }

                    $normalizedEmail = strtolower(trim((string) $user['email']));
                    $record = [
                        'id' => (string) $user['id'],
                        'name' => trim((string) ($user['name'] ?? $normalizedEmail)),
                        'email' => $normalizedEmail,
                        'role' => strtoupper((string) ($user['role'] ?? 'USER')),
                        'tenant_id' => $tenant['id'],
                        'tenant_slug' => $tenant['slug'],
                        'password_hash' => Hash::make((string) ($user['password'] ?? 'password')),
                    ];

                    Cache::forever($this->tenantUserKey($tenant['id'], $normalizedEmail), $record);
                }
            }
        }

        $platformUsers = config('gateway.platform_users', []);
        if (is_array($platformUsers)) {
            foreach ($platformUsers as $user) {
                if (! is_array($user) || empty($user['email']) || empty($user['id'])) {
                    continue;
                }

                $normalizedEmail = strtolower(trim((string) $user['email']));
                $record = [
                    'id' => (string) $user['id'],
                    'name' => trim((string) ($user['name'] ?? 'Platform Super Admin')),
                    'email' => $normalizedEmail,
                    'role' => 'SUPER_ADMIN',
                    'tenant_id' => null,
                    'tenant_slug' => null,
                    'password_hash' => Hash::make((string) ($user['password'] ?? 'password')),
                ];

                Cache::forever($this->platformUserKey($normalizedEmail), $record);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $tenant
     * @return array<string, mixed>
     */
    public function loginForTenant(array $tenant, string $email, string $password): array
    {
        $normalizedEmail = strtolower(trim($email));
        $record = Cache::get($this->tenantUserKey((string) $tenant['id'], $normalizedEmail));

        if (! is_array($record) || ! isset($record['password_hash']) || ! Hash::check($password, (string) $record['password_hash'])) {
            throw new DomainException(
                message: 'Invalid credentials.',
                statusCode: 401,
                errorType: 'https://ticketing.local/errors/unauthorized',
                title: 'Unauthorized',
            );
        }

        $record['tenant_id'] = (string) $tenant['id'];
        $record['tenant_slug'] = (string) $tenant['slug'];

        return $this->issueTenantToken($record);
    }

    /**
     * @param  array<string, mixed>  $tenant
     * @return array<string, mixed>
     */
    public function registerForTenant(array $tenant, string $name, string $email, string $password): array
    {
        $normalizedEmail = strtolower(trim($email));
        $record = [
            'id' => (string) Str::uuid(),
            'name' => trim($name),
            'email' => $normalizedEmail,
            'role' => 'USER',
            'tenant_id' => (string) $tenant['id'],
            'tenant_slug' => (string) $tenant['slug'],
            'password_hash' => Hash::make($password),
        ];

        $key = $this->tenantUserKey((string) $tenant['id'], $normalizedEmail);
        if (! Cache::add($key, $record, self::USER_TTL_SECONDS)) {
            throw new DomainException(
                message: 'An account with this email is already registered for this tenant.',
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/email-already-registered',
                title: 'Email Already Registered',
            );
        }

        return $this->issueTenantToken($record);
    }

    /**
     * @return array<string, mixed>
     */
    public function loginPlatform(string $email, string $password): array
    {
        $normalizedEmail = strtolower(trim($email));
        $record = Cache::get($this->platformUserKey($normalizedEmail));

        if (
            ! is_array($record)
            || ($record['role'] ?? null) !== 'SUPER_ADMIN'
            || ! isset($record['password_hash'])
            || ! Hash::check($password, (string) $record['password_hash'])
        ) {
            throw new DomainException(
                message: 'Invalid platform credentials.',
                statusCode: 401,
                errorType: 'https://ticketing.local/errors/unauthorized',
                title: 'Unauthorized',
            );
        }

        $record['tenant_id'] = null;
        $record['tenant_slug'] = null;

        return $this->issuePlatformToken($record);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveToken(?string $token): array
    {
        if (! is_string($token) || trim($token) === '') {
            throw new DomainException(
                message: 'Missing, invalid, or expired session token.',
                statusCode: 401,
                errorType: 'https://ticketing.local/errors/unauthorized',
                title: 'Unauthorized',
            );
        }

        $tokenHash = hash('sha256', $token);
        $owner = Cache::get($this->tokenOwnerKey($tokenHash));

        if (! is_array($owner) || ! isset($owner['scope'])) {
            throw new DomainException(
                message: 'Missing, invalid, or expired session token.',
                statusCode: 401,
                errorType: 'https://ticketing.local/errors/unauthorized',
                title: 'Unauthorized',
            );
        }

        if ($owner['scope'] === 'platform') {
            $record = Cache::get($this->platformTokenKey($tokenHash));
        } else {
            $tenantId = (string) ($owner['tenant_id'] ?? '');
            $record = $tenantId !== '' ? Cache::get($this->tenantTokenKey($tenantId, $tokenHash)) : null;
        }

        if (! is_array($record)) {
            throw new DomainException(
                message: 'Missing, invalid, or expired session token.',
                statusCode: 401,
                errorType: 'https://ticketing.local/errors/unauthorized',
                title: 'Unauthorized',
            );
        }

        return $record;
    }

    public function tenantUserKey(string $tenantId, string $email): string
    {
        return sprintf('gateway:tenant:%s:user:%s', $tenantId, strtolower(trim($email)));
    }

    public function platformUserKey(string $email): string
    {
        return sprintf('gateway:platform:user:%s', strtolower(trim($email)));
    }

    public function tenantTokenKey(string $tenantId, string $tokenHash): string
    {
        return sprintf('gateway:tenant:%s:token:%s', $tenantId, $tokenHash);
    }

    public function platformTokenKey(string $tokenHash): string
    {
        return sprintf('gateway:platform:token:%s', $tokenHash);
    }

    public function tokenOwnerKey(string $tokenHash): string
    {
        return sprintf('gateway:token-owner:%s', $tokenHash);
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function issueTenantToken(array $record): array
    {
        unset($record['password_hash']);

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $ttl = (int) config('gateway.token_ttl', 3600);
        $tenantId = (string) $record['tenant_id'];

        Cache::put($this->tenantTokenKey($tenantId, $tokenHash), $record, $ttl);
        Cache::put($this->tokenOwnerKey($tokenHash), [
            'scope' => 'tenant',
            'tenant_id' => $tenantId,
            'tenant_slug' => (string) $record['tenant_slug'],
            'role' => (string) $record['role'],
        ], $ttl);

        return [
            'token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => $ttl,
            'user' => $record,
        ];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function issuePlatformToken(array $record): array
    {
        unset($record['password_hash']);

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $ttl = (int) config('gateway.token_ttl', 3600);

        Cache::put($this->platformTokenKey($tokenHash), $record, $ttl);
        Cache::put($this->tokenOwnerKey($tokenHash), [
            'scope' => 'platform',
            'tenant_id' => null,
            'tenant_slug' => null,
            'role' => 'SUPER_ADMIN',
        ], $ttl);

        return [
            'token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => $ttl,
            'user' => $record,
        ];
    }
}
