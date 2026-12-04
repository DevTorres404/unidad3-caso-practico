<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTenantRequest;
use App\Http\Requests\UpdateTenantRequest;
use App\Services\TenantRegistryService;
use Illuminate\Http\JsonResponse;

class PlatformTenantController extends Controller
{
    public function __construct(
        private readonly TenantRegistryService $tenants,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => $this->tenants->all(),
        ]);
    }

    public function store(StoreTenantRequest $request): JsonResponse
    {
        $tenant = $this->tenants->create($request->validated());

        return response()->json([
            'data' => $tenant,
        ], 201);
    }

    public function update(UpdateTenantRequest $request, string $tenantId): JsonResponse
    {
        $tenant = $this->tenants->update($tenantId, $request->validated());

        return response()->json([
            'data' => $tenant,
        ]);
    }
}
