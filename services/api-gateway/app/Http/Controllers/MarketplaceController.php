<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainException;
use App\Services\TenantRegistryService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class MarketplaceController extends Controller
{
    public function __construct(
        private readonly TenantRegistryService $tenants,
        private readonly ProxyController $proxy,
    ) {}

    public function events(Request $request): JsonResponse|Response
    {
        if ($request->attributes->has('resolved_tenant_id')) {
            $response = $this->proxy->__invoke($request, 'events');
            $resolvedTenant = $request->attributes->get('resolved_tenant');

            if (
                $request->isMethod('GET')
                && $response->getStatusCode() === 200
                && is_array($resolvedTenant)
            ) {
                $decoded = json_decode((string) $response->getContent(), true);
                if (is_array($decoded) && is_array($decoded['data'] ?? null)) {
                    $tenantSummary = $this->tenants->publicView($resolvedTenant);
                    foreach ($decoded['data'] as &$item) {
                        if (is_array($item)) {
                            $item['tenant'] = $tenantSummary;
                            $item['tenant_slug'] = $tenantSummary['slug'];
                            $item['tenant_name'] = $tenantSummary['name'];
                        }
                    }
                    unset($item);

                    return response()->json($decoded, 200);
                }
            }

            return $response;
        }

        if ($request->isMethod('HEAD')) {
            return response('', 200, ['Content-Type' => 'application/json']);
        }

        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(1, (int) $request->query('per_page', 12)));

        $activeTenants = $this->tenants->active();
        $tenantsById = [];
        foreach ($activeTenants as $tenant) {
            $tenantsById[(string) $tenant['id']] = $tenant;
        }

        $targetTenantIds = array_keys($tenantsById);

        $tenantSlugFilter = strtolower(trim((string) $request->query('tenant_slug', '')));
        if ($tenantSlugFilter !== '') {
            $filteredTenant = $this->tenants->findBySlug($tenantSlugFilter);
            if ($filteredTenant === null) {
                throw new DomainException(
                    message: 'The requested tenant does not exist.',
                    statusCode: 404,
                    errorType: 'https://ticketing.local/errors/tenant-not-found',
                    title: 'Tenant Not Found',
                );
            }

            if (($filteredTenant['status'] ?? null) !== TenantRegistryService::STATUS_ACTIVE) {
                throw new DomainException(
                    message: 'The requested tenant is currently suspended.',
                    statusCode: 403,
                    errorType: 'https://ticketing.local/errors/tenant-suspended',
                    title: 'Tenant Suspended',
                );
            }

            $targetTenantIds = [(string) $filteredTenant['id']];
        }

        if ($targetTenantIds === []) {
            return response()->json([
                'data' => [],
                'meta' => [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total' => 0,
                    'last_page' => 1,
                ],
            ]);
        }

        $query = [
            'tenant_ids' => $targetTenantIds,
            'page' => $page,
            'per_page' => $perPage,
        ];

        $category = trim((string) $request->query('category', ''));
        if ($category !== '') {
            $query['category'] = $category;
        }

        $search = trim((string) $request->query('search', $request->query('q', '')));
        if ($search !== '') {
            $query['search'] = $search;
        }

        $url = rtrim((string) config('gateway.services.events'), '/').'/api/v1/internal/marketplace/events';

        try {
            $response = Http::connectTimeout(2)
                ->timeout(10)
                ->withoutRedirecting()
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-Internal-Service-Token' => (string) config('services_internal.internal_token', ''),
                    'X-Correlation-Id' => (string) $request->attributes->get('correlation_id'),
                ])
                ->get($url, $query);
        } catch (ConnectionException) {
            throw $this->serviceUnavailableException();
        }

        if (! $response->successful()) {
            throw $this->serviceUnavailableException();
        }

        $payload = $response->json();
        if (! is_array($payload) || ! is_array($payload['data'] ?? null)) {
            throw $this->serviceUnavailableException();
        }

        $enriched = [];
        foreach ($payload['data'] as $event) {
            if (! is_array($event)) {
                continue;
            }
            $tid = (string) ($event['tenant_id'] ?? '');
            $tenant = $tenantsById[$tid] ?? $this->tenants->findById($tid);
            if ($tenant === null || ($tenant['status'] ?? null) !== TenantRegistryService::STATUS_ACTIVE) {
                continue;
            }

            $summary = $this->tenants->publicView($tenant);
            $event['tenant'] = $summary;
            $event['tenant_slug'] = $summary['slug'];
            $event['tenant_name'] = $summary['name'];
            $enriched[] = $event;
        }

        return response()->json([
            'data' => $enriched,
            'meta' => $payload['meta'] ?? [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => count($enriched),
                'last_page' => 1,
            ],
        ]);
    }

    public function userBookings(Request $request, string $userId): JsonResponse|Response
    {
        $authRole = strtoupper((string) $request->attributes->get('auth_user_role', ''));
        $authUserId = (string) $request->attributes->get('auth_user_id', '');

        if ($authRole !== 'USER') {
            throw new DomainException(
                message: 'Only global USER accounts may access consolidated buyer booking history.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/role-forbidden',
                title: 'Role Forbidden',
            );
        }

        if (strtolower($authUserId) !== strtolower($userId)) {
            throw new DomainException(
                message: 'You are not authorized to access another user\'s bookings.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/forbidden',
                title: 'Forbidden',
            );
        }

        if ($request->attributes->has('resolved_tenant_id')) {
            $response = $this->proxy->__invoke($request, "users/{$userId}/bookings");
            $resolvedTenant = $request->attributes->get('resolved_tenant');

            if ($response->getStatusCode() === 200 && is_array($resolvedTenant)) {
                $decoded = json_decode((string) $response->getContent(), true);
                if (is_array($decoded) && is_array($decoded['data'] ?? null)) {
                    $decoded['data'] = $this->enrichBookingsWithTenantsAndEvents(
                        $decoded['data'],
                        (string) $request->attributes->get('correlation_id'),
                    );

                    return response()->json($decoded, 200);
                }
            }

            return $response;
        }

        $url = rtrim((string) config('gateway.services.bookings'), '/')
            ."/api/v1/internal/marketplace/users/{$userId}/bookings";

        try {
            $response = Http::connectTimeout(2)
                ->timeout(10)
                ->withoutRedirecting()
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-Internal-Service-Token' => (string) config('services_internal.internal_token', ''),
                    'X-Correlation-Id' => (string) $request->attributes->get('correlation_id'),
                ])
                ->get($url);
        } catch (ConnectionException) {
            throw $this->serviceUnavailableException();
        }

        if (! $response->successful()) {
            throw $this->serviceUnavailableException();
        }

        $payload = $response->json();
        if (! is_array($payload) || ! is_array($payload['data'] ?? null)) {
            throw $this->serviceUnavailableException();
        }

        return response()->json([
            'data' => $this->enrichBookingsWithTenantsAndEvents(
                $payload['data'],
                (string) $request->attributes->get('correlation_id'),
            ),
        ]);
    }

    /**
     * @param  list<mixed>  $bookings
     * @return list<array<string, mixed>>
     */
    private function enrichBookingsWithTenantsAndEvents(array $bookings, string $correlationId): array
    {
        $eventsById = $this->fetchEventSummariesSafely($bookings, $correlationId);

        $enriched = [];
        foreach ($bookings as $booking) {
            if (! is_array($booking)) {
                continue;
            }

            $tid = (string) ($booking['tenant_id'] ?? '');
            $tenant = $tid !== '' ? $this->tenants->findById($tid) : null;

            if ($tenant !== null) {
                $summary = $this->tenants->publicView($tenant);
                $booking['tenant'] = $summary;
                $booking['tenant_slug'] = $summary['slug'];
                $booking['tenant_name'] = $summary['name'];
            } else {
                $booking['tenant'] = null;
                $booking['tenant_slug'] = null;
                $booking['tenant_name'] = null;
            }

            $eventId = (string) ($booking['event_id'] ?? '');
            if ($eventId !== '' && isset($eventsById[$eventId])) {
                $booking['event_title'] = $eventsById[$eventId]['title'];
                $booking['event'] = $eventsById[$eventId];
            }

            $enriched[] = $booking;
        }

        return $enriched;
    }

    /**
     * Best-effort enrichment for event metadata in /mis-reservas; degrades cleanly if events-service fails.
     *
     * @param  list<mixed>  $bookings
     * @return array<string, array<string, mixed>>
     */
    private function fetchEventSummariesSafely(array $bookings, string $correlationId): array
    {
        if ($bookings === []) {
            return [];
        }

        try {
            $url = rtrim((string) config('gateway.services.events'), '/').'/api/v1/internal/marketplace/events';
            $response = Http::connectTimeout(1)
                ->timeout(2)
                ->withoutRedirecting()
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-Internal-Service-Token' => (string) config('services_internal.internal_token', ''),
                    'X-Correlation-Id' => $correlationId,
                ])
                ->get($url, ['per_page' => 100]);

            if (! $response->successful()) {
                return [];
            }

            $items = $response->json('data');
            if (! is_array($items)) {
                return [];
            }

            $map = [];
            foreach ($items as $event) {
                if (! is_array($event) || empty($event['id'])) {
                    continue;
                }
                $map[(string) $event['id']] = [
                    'id' => (string) $event['id'],
                    'title' => (string) ($event['title'] ?? ''),
                    'starts_at' => $event['starts_at'] ?? null,
                    'venue_name' => $event['venue_name'] ?? null,
                    'category' => $event['category'] ?? null,
                ];
            }

            return $map;
        } catch (Throwable) {
            return [];
        }
    }

    private function serviceUnavailableException(): DomainException
    {
        return new DomainException(
            message: 'Downstream service is temporarily unavailable.',
            statusCode: 503,
            errorType: 'https://ticketing.local/errors/service-unavailable',
            title: 'Service Unavailable',
            headers: ['Retry-After' => '2'],
        );
    }
}
