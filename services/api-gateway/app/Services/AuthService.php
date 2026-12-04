<?php

namespace App\Services;

use App\Exceptions\DomainException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthService
{
    private const USER_TTL_SECONDS = 315360000;

    public function __construct(
        private readonly TenantRegistryService $tenants,
    ) {}

    public function seedDefaultUsers(?TenantRegistryService $tenants = null): void
    {
        $registry = $tenants ?? $this->tenants;
        $registry->seedDefaults();

        $tenantUsers = config('gateway.tenant_users', []);
        if (is_array($tenantUsers)) {
            foreach ($tenantUsers as $tenantSlug => $users) {
                $tenant = $registry->findBySlug((string) $tenantSlug);
                if ($tenant === null || ! is_array($users)) {
                    continue;
                }

                foreach ($users as $user) {
                    if (! is_array($user) || empty($user['email']) || empty($user['id'])) {
                        continue;
                    }

                    $normalizedEmail = strtolower(trim((string) $user['email']));
                    $role = strtoupper((string) ($user['role'] ?? 'USER'));
                    $isTenantAdmin = $role === 'ADMIN';

                    $record = [
                        'id' => (string) $user['id'],
                        'name' => trim((string) ($user['name'] ?? $normalizedEmail)),
                        'email' => $normalizedEmail,
                        'role' => $role,
                        'tenant_id' => $isTenantAdmin ? (string) $tenant['id'] : null,
                        'tenant_slug' => $isTenantAdmin ? (string) $tenant['slug'] : null,
                        'tenant_name' => $isTenantAdmin ? (string) $tenant['name'] : null,
                        'created_at' => (string) ($user['created_at'] ?? $tenant['created_at'] ?? CarbonImmutable::now('UTC')->toIso8601ZuluString()),
                        'password_hash' => Hash::make((string) ($user['password'] ?? 'password')),
                    ];

                    Cache::forever($this->userKey($normalizedEmail), $record);

                    if ($isTenantAdmin) {
                        $this->registerTenantAdminEmail((string) $tenant['id'], $normalizedEmail);
                    }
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
                    'tenant_name' => null,
                    'password_hash' => Hash::make((string) ($user['password'] ?? 'password')),
                ];

                Cache::forever($this->userKey($normalizedEmail), $record);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function loginUnified(string $email, string $password): array
    {
        $normalizedEmail = strtolower(trim($email));
        $record = Cache::get($this->userKey($normalizedEmail));

        if (! is_array($record) || ! isset($record['password_hash']) || ! Hash::check($password, (string) $record['password_hash'])) {
            throw new DomainException(
                message: 'Invalid credentials.',
                statusCode: 401,
                errorType: 'https://ticketing.local/errors/unauthorized',
                title: 'Unauthorized',
            );
        }

        $role = strtoupper((string) ($record['role'] ?? 'USER'));
        $record['role'] = $role;

        if ($role === 'ADMIN') {
            $tenantId = is_string($record['tenant_id'] ?? null) ? $record['tenant_id'] : '';
            $tenant = $tenantId !== '' ? $this->tenants->findById($tenantId) : null;

            if ($tenant === null) {
                throw new DomainException(
                    message: 'The tenant associated with this account does not exist.',
                    statusCode: 404,
                    errorType: 'https://ticketing.local/errors/tenant-not-found',
                    title: 'Tenant Not Found',
                );
            }

            if (($tenant['status'] ?? null) !== TenantRegistryService::STATUS_ACTIVE) {
                throw new DomainException(
                    message: 'The requested tenant is currently suspended.',
                    statusCode: 403,
                    errorType: 'https://ticketing.local/errors/tenant-suspended',
                    title: 'Tenant Suspended',
                );
            }

            $record['tenant_id'] = (string) $tenant['id'];
            $record['tenant_slug'] = (string) $tenant['slug'];
            $record['tenant_name'] = (string) $tenant['name'];
        } else {
            $record['tenant_id'] = null;
            $record['tenant_slug'] = null;
            $record['tenant_name'] = null;
        }

        return $this->issueToken($record);
    }

    /**
     * @return array<string, mixed>
     */
    public function registerGlobalUser(string $name, string $email, string $password): array
    {
        $normalizedEmail = strtolower(trim($email));
        $record = [
            'id' => (string) Str::uuid(),
            'name' => trim($name),
            'email' => $normalizedEmail,
            'role' => 'USER',
            'tenant_id' => null,
            'tenant_slug' => null,
            'tenant_name' => null,
            'password_hash' => Hash::make($password),
        ];

        if (! Cache::add($this->userKey($normalizedEmail), $record, self::USER_TTL_SECONDS)) {
            throw new DomainException(
                message: 'An account with this email is already registered.',
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/email-already-registered',
                title: 'Email Already Registered',
            );
        }

        return $this->issueToken($record);
    }

    /**
     * @return array<string, mixed>
     */
    public function loginPlatform(string $email, string $password): array
    {
        $normalizedEmail = strtolower(trim($email));
        $record = Cache::get($this->userKey($normalizedEmail));

        if (
            ! is_array($record)
            || strtoupper((string) ($record['role'] ?? '')) !== 'SUPER_ADMIN'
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

        $record['role'] = 'SUPER_ADMIN';
        $record['tenant_id'] = null;
        $record['tenant_slug'] = null;
        $record['tenant_name'] = null;

        return $this->issueToken($record);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveToken(?string $token): array
    {
        $record = $this->resolveOptionalToken($token);

        if ($record === null) {
            throw new DomainException(
                message: 'Missing, invalid, or expired session token.',
                statusCode: 401,
                errorType: 'https://ticketing.local/errors/unauthorized',
                title: 'Unauthorized',
            );
        }

        return $record;
    }

    /**
     * Non-throwing token lookup for optional tenant resolution in gateway middleware.
     *
     * @return array<string, mixed>|null
     */
    public function resolveOptionalToken(?string $token): ?array
    {
        if (! is_string($token) || trim($token) === '') {
            return null;
        }

        $tokenHash = hash('sha256', trim($token));
        $record = Cache::get($this->tokenKey($tokenHash));

        return is_array($record) ? $record : null;
    }

    public function emailExists(string $email): bool
    {
        $normalizedEmail = $this->normalizeEmail($email);

        return $normalizedEmail !== '' && is_array(Cache::get($this->userKey($normalizedEmail)));
    }

    /**
     * @param  array<string, mixed>  $tenant
     * @return array<string, mixed>
     */
    public function createTenantAdmin(array $tenant, string $name, string $email, string $password): array
    {
        $normalizedEmail = $this->normalizeEmail($email);
        $tenantId = (string) ($tenant['id'] ?? '');
        $createdAt = CarbonImmutable::now('UTC')->toIso8601ZuluString();

        $record = [
            'id' => (string) Str::uuid(),
            'name' => trim($name),
            'email' => $normalizedEmail,
            'role' => 'ADMIN',
            'tenant_id' => $tenantId,
            'tenant_slug' => (string) ($tenant['slug'] ?? ''),
            'tenant_name' => (string) ($tenant['name'] ?? ''),
            'created_at' => $createdAt,
            'password_hash' => Hash::make($password),
        ];

        if (! Cache::add($this->userKey($normalizedEmail), $record, self::USER_TTL_SECONDS)) {
            throw new DomainException(
                message: 'An account with this email is already registered.',
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/email-already-registered',
                title: 'Email Already Registered',
            );
        }

        $this->registerTenantAdminEmail($tenantId, $normalizedEmail);

        return $this->publicAdminView($record);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listTenantAdmins(string $tenantId): array
    {
        $normalizedTenantId = trim($tenantId);
        $emails = Cache::get($this->tenantAdminsKey($normalizedTenantId));
        if (! is_array($emails)) {
            return [];
        }

        $admins = [];
        foreach ($emails as $email) {
            if (! is_string($email) || trim($email) === '') {
                continue;
            }

            $record = Cache::get($this->userKey($email));
            if (! is_array($record)) {
                continue;
            }

            if (
                strtoupper((string) ($record['role'] ?? '')) !== 'ADMIN'
                || (string) ($record['tenant_id'] ?? '') !== $normalizedTenantId
            ) {
                continue;
            }

            $admins[] = $this->publicAdminView($record);
        }

        return $admins;
    }

    public function userKey(string $email): string
    {
        return sprintf('gateway:user:%s', $this->normalizeEmail($email));
    }

    public function tokenKey(string $tokenHash): string
    {
        return sprintf('gateway:token:%s', $tokenHash);
    }

    public function tenantAdminsKey(string $tenantId): string
    {
        return sprintf('gateway:tenants:admins:%s', trim($tenantId));
    }

    private function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    private function registerTenantAdminEmail(string $tenantId, string $normalizedEmail): void
    {
        $normalizedTenantId = trim($tenantId);
        if ($normalizedTenantId === '' || $normalizedEmail === '') {
            return;
        }

        $lockKey = sprintf('gateway:tenants:admins:lock:%s', $normalizedTenantId);
        Cache::lock($lockKey, 5)->block(3, function () use ($normalizedTenantId, $normalizedEmail): void {
            $key = $this->tenantAdminsKey($normalizedTenantId);
            $existing = Cache::get($key);
            $list = is_array($existing) ? $existing : [];
            $normalizedList = [];

            foreach ($list as $item) {
                if (is_string($item)) {
                    $clean = $this->normalizeEmail($item);
                    if ($clean !== '' && ! in_array($clean, $normalizedList, true)) {
                        $normalizedList[] = $clean;
                    }
                }
            }

            if (! in_array($normalizedEmail, $normalizedList, true)) {
                $normalizedList[] = $normalizedEmail;
            }

            Cache::forever($key, $normalizedList);
        });
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function publicAdminView(array $record): array
    {
        return [
            'id' => (string) $record['id'],
            'name' => (string) $record['name'],
            'email' => (string) $record['email'],
            'role' => 'ADMIN',
            'tenant_id' => $record['tenant_id'] ?? null,
            'tenant_slug' => $record['tenant_slug'] ?? null,
            'tenant_name' => $record['tenant_name'] ?? null,
            'created_at' => $record['created_at'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function issueToken(array $record): array
    {
        unset($record['password_hash']);

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $ttl = (int) config('gateway.token_ttl', 3600);

        Cache::put($this->tokenKey($tokenHash), $record, $ttl);

        return [
            'token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => $ttl,
            'user' => $record,
        ];
    }
}
