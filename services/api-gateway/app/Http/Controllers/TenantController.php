<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainException;
use App\Services\TenantRegistryService;
use Illuminate\Http\JsonResponse;

class TenantController extends Controller
{
    public function __construct(
        private readonly TenantRegistryService $tenants,
    ) {}

    public function index(): JsonResponse
    {
        $activeTenants = array_map(
            fn (array $tenant): array => $this->tenants->publicView($tenant),
            $this->tenants->active(),
        );

        return response()->json([
            'data' => $activeTenants,
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        $tenant = $this->tenants->findBySlug($slug);
        if ($tenant === null) {
            throw new DomainException(
                message: 'The requested tenant does not exist.',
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

        return response()->json([
            'data' => $this->tenants->publicView($tenant),
        ]);
    }
}
