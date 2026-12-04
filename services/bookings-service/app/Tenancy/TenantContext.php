<?php

namespace App\Tenancy;

use App\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TenantContext
{
    private ?string $tenantId = null;

    private ?string $tenantSlug = null;

    public function set(string $tenantId, ?string $tenantSlug = null): void
    {
        $normalizedId = strtolower(trim($tenantId));
        if ($normalizedId === '' || ! Str::isUuid($normalizedId)) {
            throw new DomainException(
                message: 'Missing or invalid tenant context (X-Tenant-Id).',
                statusCode: 400,
                errorType: 'https://ticketing.local/errors/tenant-required',
                title: 'Tenant Required',
            );
        }

        $normalizedSlug = $tenantSlug !== null ? strtolower(trim($tenantSlug)) : null;

        $this->tenantId = $normalizedId;
        $this->tenantSlug = ($normalizedSlug !== null && $normalizedSlug !== '') ? $normalizedSlug : null;
    }

    public function id(): ?string
    {
        return $this->tenantId;
    }

    public function idOrFail(): string
    {
        if ($this->tenantId === null) {
            throw new DomainException(
                message: 'Tenant context is required for this operation.',
                statusCode: 400,
                errorType: 'https://ticketing.local/errors/tenant-required',
                title: 'Tenant Required',
            );
        }

        return $this->tenantId;
    }

    public function slug(): ?string
    {
        return $this->tenantSlug;
    }

    public function hasTenant(): bool
    {
        return $this->tenantId !== null;
    }

    public function clear(): void
    {
        $this->tenantId = null;
        $this->tenantSlug = null;
    }

    /**
     * Execute a callback within an isolated tenant context and PostgreSQL RLS transaction.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function runAs(string $tenantId, callable $callback, ?string $tenantSlug = null): mixed
    {
        $previousId = $this->tenantId;
        $previousSlug = $this->tenantSlug;

        $this->set($tenantId, $tenantSlug);
        $activeTenantId = $this->idOrFail();

        try {
            return DB::transaction(function () use ($callback, $activeTenantId) {
                if (DB::connection()->getDriverName() === 'pgsql') {
                    DB::select("SELECT set_config('app.current_tenant_id', ?, true)", [$activeTenantId]);
                }

                return $callback();
            });
        } finally {
            if ($previousId !== null) {
                $this->tenantId = $previousId;
                $this->tenantSlug = $previousSlug;

                if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
                    DB::select("SELECT set_config('app.current_tenant_id', ?, true)", [$previousId]);
                }
            } else {
                $this->clear();

                if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
                    DB::select("SELECT set_config('app.current_tenant_id', '', true)");
                }
            }
        }
    }
}
