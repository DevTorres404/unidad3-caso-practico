<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainException;
use App\Http\Requests\StoreTenantAdminRequest;
use App\Http\Requests\StoreTenantRequest;
use App\Http\Requests\UpdateTenantRequest;
use App\Services\AuthService;
use App\Services\TenantRegistryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class PlatformTenantController extends Controller
{
    public function __construct(
        private readonly TenantRegistryService $tenants,
        private readonly AuthService $auth,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => $this->tenants->all(),
        ]);
    }

    public function store(StoreTenantRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $adminPayload = is_array($validated['admin'] ?? null) && $validated['admin'] !== []
            ? $validated['admin']
            : null;

        // Pre-validate global email uniqueness before creating the tenant to prevent orphan tenants.
        if ($adminPayload !== null && $this->auth->emailExists((string) $adminPayload['email'])) {
            throw new DomainException(
                message: 'An account with this email is already registered.',
                statusCode: 409,
                errorType: 'https://ticketing.local/errors/email-already-registered',
                title: 'Email Already Registered',
            );
        }

        $tenant = $this->tenants->create(Arr::except($validated, ['admin']));
        $createdAdmin = null;

        if ($adminPayload !== null) {
            $adminName = trim((string) ($adminPayload['name'] ?? ''));
            if ($adminName === '') {
                $adminName = $tenant['name'].' Admin';
            }

            try {
                $createdAdmin = $this->auth->createTenantAdmin(
                    tenant: $tenant,
                    name: $adminName,
                    email: (string) $adminPayload['email'],
                    password: (string) $adminPayload['password'],
                );
            } catch (Throwable $exception) {
                $this->tenants->delete((string) $tenant['id']);

                throw $exception;
            }
        }

        $contactEmail = is_array($adminPayload) && ! empty($adminPayload['email'])
            ? strtolower(trim((string) $adminPayload['email']))
            : sprintf('contacto@%s.test', $tenant['slug']);

        $this->bootstrapTenantOrganizer($request, $tenant, $contactEmail);

        return response()->json([
            'data' => $tenant,
            'admin' => $createdAdmin,
        ], 201);
    }

    public function update(UpdateTenantRequest $request, string $tenantId): JsonResponse
    {
        $tenant = $this->tenants->update($tenantId, $request->validated());

        return response()->json([
            'data' => $tenant,
        ]);
    }

    public function admins(string $tenantId): JsonResponse
    {
        $tenant = $this->findTenantOrFail($tenantId);

        return response()->json([
            'data' => $this->auth->listTenantAdmins((string) $tenant['id']),
        ]);
    }

    public function storeAdmin(StoreTenantAdminRequest $request, string $tenantId): JsonResponse
    {
        $tenant = $this->findTenantOrFail($tenantId);
        $validated = $request->validated();

        $createdAdmin = $this->auth->createTenantAdmin(
            tenant: $tenant,
            name: (string) $validated['name'],
            email: (string) $validated['email'],
            password: (string) $validated['password'],
        );

        $this->bootstrapTenantOrganizer(
            $request,
            $tenant,
            strtolower(trim((string) $validated['email'])),
        );

        return response()->json([
            'data' => $createdAdmin,
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function findTenantOrFail(string $tenantId): array
    {
        $tenant = $this->tenants->findById($tenantId);
        if ($tenant === null) {
            throw new DomainException(
                message: 'The requested tenant does not exist.',
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/tenant-not-found',
                title: 'Tenant Not Found',
            );
        }

        return $tenant;
    }

    /**
     * @param  array<string, mixed>  $tenant
     */
    private function bootstrapTenantOrganizer(Request $request, array $tenant, string $contactEmail): void
    {
        $correlationId = (string) ($request->attributes->get('correlation_id') ?? $request->header('X-Correlation-Id', ''));
        $url = rtrim((string) config('gateway.services.events'), '/').'/api/v1/internal/tenants/bootstrap';

        try {
            $response = Http::connectTimeout(2)
                ->timeout(4)
                ->withoutRedirecting()
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-Internal-Service-Token' => (string) config('services_internal.internal_token', ''),
                    'X-Tenant-Id' => (string) $tenant['id'],
                    'X-Tenant-Slug' => (string) $tenant['slug'],
                    'X-Correlation-Id' => $correlationId,
                ])
                ->post($url, [
                    'name' => (string) $tenant['name'],
                    'contact_email' => $contactEmail,
                ]);

            if (! $response->successful()) {
                Log::warning('Tenant organizer bootstrap returned non-successful status', [
                    'tenant_id' => $tenant['id'],
                    'tenant_slug' => $tenant['slug'],
                    'status' => $response->status(),
                    'correlation_id' => $correlationId,
                ]);
            }
        } catch (Throwable $exception) {
            Log::warning('Tenant organizer bootstrap request failed', [
                'tenant_id' => $tenant['id'],
                'tenant_slug' => $tenant['slug'],
                'error' => $exception->getMessage(),
                'correlation_id' => $correlationId,
            ]);
        }
    }
}
