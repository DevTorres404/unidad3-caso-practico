<?php

namespace App\Tenancy;

use App\Exceptions\DomainException;
use Illuminate\Database\Eloquent\Model;

trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            $activeTenantId = app(TenantContext::class)->idOrFail();
            $currentValue = $model->getAttribute('tenant_id');

            if ($currentValue === null || $currentValue === '') {
                $model->setAttribute('tenant_id', $activeTenantId);

                return;
            }

            if (strtolower((string) $currentValue) !== strtolower($activeTenantId)) {
                throw new DomainException(
                    message: 'Cannot create a record belonging to a different tenant.',
                    statusCode: 403,
                    errorType: 'https://ticketing.local/errors/tenant-mismatch',
                    title: 'Tenant Mismatch',
                );
            }
        });
    }
}
