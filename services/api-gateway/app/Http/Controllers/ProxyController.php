<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainException;
use App\Services\TenantRegistryService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;

class ProxyController extends Controller
{
    private const UUID_PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    private const RFC4122_UUID_REGEX = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

    public function __construct(
        private readonly TenantRegistryService $tenants,
    ) {}

    public function proxyBookings(Request $request): Response
    {
        return $this->__invoke($request, 'bookings');
    }

    public function proxyBookingCancel(Request $request, string $bookingId): Response
    {
        return $this->__invoke($request, "bookings/{$bookingId}/cancel");
    }

    public function proxyPayments(Request $request): Response
    {
        return $this->__invoke($request, 'payments');
    }

    public function proxyOrganizers(Request $request): Response
    {
        return $this->__invoke($request, 'organizers');
    }

    public function __invoke(Request $request, string $path): Response
    {
        $service = match (true) {
            ($path === 'organizers' && in_array($request->method(), ['GET', 'HEAD'], true)) => 'events',
            (bool) preg_match('#^events/'.self::UUID_PATTERN.'/(seats|availability/summary)$#D', $path) => 'availability',
            (bool) preg_match('#^events(?:/'.self::UUID_PATTERN.'(?:/sections(?:/'.self::UUID_PATTERN.')?)?)?$#D', $path) => 'events',
            (bool) preg_match('#^(payments(?:/'.self::UUID_PATTERN.')?|bookings/'.self::UUID_PATTERN.'/payments)$#D', $path) => 'payments',
            (bool) preg_match('#^(bookings(?:/'.self::UUID_PATTERN.'(?:/(cancel|tickets))?)?|users/'.self::UUID_PATTERN.'/bookings|tickets/TKT-[0-9]{4}-[A-Z0-9]{8}|admin/bookings|admin/events/'.self::UUID_PATTERN.'/tickets)$#D', $path) => 'bookings',
            default => null,
        };

        if ($service === null) {
            abort(404);
        }

        if (! $request->attributes->has('resolved_tenant_id')) {
            $tenant = $this->autoResolveTenantForPath($request, $path);
            $this->bindResolvedTenant($request, $tenant);
        }

        $headers = [
            'Accept' => 'application/json',
            'X-Correlation-Id' => (string) $request->attributes->get('correlation_id'),
        ];

        foreach (['Content-Type', 'X-User-Id', 'X-User-Role', 'X-Tenant-Id', 'X-Tenant-Slug', 'Idempotency-Key'] as $name) {
            if ($request->headers->has($name)) {
                $headers[$name] = (string) $request->header($name);
            }
        }

        $url = rtrim((string) config('gateway.services.'.$service), '/').'/api/v1/'.$path;
        if ($request->getQueryString()) {
            $url .= '?'.$request->getQueryString();
        }

        try {
            $response = Http::connectTimeout(2)
                ->timeout(15)
                ->withoutRedirecting()
                ->withHeaders($headers)
                ->withBody($request->getContent(), (string) $request->header('Content-Type', 'application/json'))
                ->send($request->method(), $url);
        } catch (ConnectionException) {
            throw $this->serviceUnavailableException();
        }

        $outgoing = ['Content-Type' => $response->header('Content-Type') ?: 'application/json'];
        if ($response->header('Retry-After')) {
            $outgoing['Retry-After'] = $response->header('Retry-After');
        }

        $body = $response->body();
        $resolvedTenant = $request->attributes->get('resolved_tenant');
        if (is_array($resolvedTenant) && $response->successful() && $request->isMethod('GET')) {
            $body = $this->maybeEnrichSingleResource($path, $body, $resolvedTenant);
        }

        return response($body, $response->status(), $outgoing);
    }

    /**
     * @return array<string, mixed>
     */
    private function autoResolveTenantForPath(Request $request, string $path): array
    {
        $tenantId = null;

        if (preg_match('#^events/('.self::UUID_PATTERN.')(?:/(?:sections|seats|availability/summary))?$#D', $path, $m)) {
            $eventId = $this->requireRfc4122Uuid($m[1], 'event_id');
            $tenantId = $this->lookupTenantId(
                service: 'events',
                internalPath: "/api/v1/internal/marketplace/events/{$eventId}/tenant",
                notFoundType: 'https://ticketing.local/errors/event-not-found',
                notFoundTitle: 'Event Not Found',
                notFoundMessage: 'Event not found.',
                correlationId: (string) $request->attributes->get('correlation_id'),
            );
        } elseif ($path === 'bookings' && $request->isMethod('POST')) {
            $eventId = $this->requireRfc4122Uuid($request->input('event_id'), 'event_id');
            $tenantId = $this->lookupTenantId(
                service: 'events',
                internalPath: "/api/v1/internal/marketplace/events/{$eventId}/tenant",
                notFoundType: 'https://ticketing.local/errors/event-not-found',
                notFoundTitle: 'Event Not Found',
                notFoundMessage: 'Event not found.',
                correlationId: (string) $request->attributes->get('correlation_id'),
            );
        } elseif (preg_match('#^bookings/('.self::UUID_PATTERN.')(?:/(?:cancel|tickets|payments))?$#D', $path, $m)) {
            $bookingId = $this->requireRfc4122Uuid($m[1], 'booking_id');
            $tenantId = $this->lookupTenantId(
                service: 'bookings',
                internalPath: "/api/v1/internal/marketplace/bookings/{$bookingId}/tenant",
                notFoundType: 'https://ticketing.local/errors/booking-not-found',
                notFoundTitle: 'Booking Not Found',
                notFoundMessage: 'Booking not found.',
                correlationId: (string) $request->attributes->get('correlation_id'),
            );
        } elseif ($path === 'payments' && $request->isMethod('POST')) {
            $bookingId = $this->requireRfc4122Uuid($request->input('booking_id'), 'booking_id');
            $tenantId = $this->lookupTenantId(
                service: 'bookings',
                internalPath: "/api/v1/internal/marketplace/bookings/{$bookingId}/tenant",
                notFoundType: 'https://ticketing.local/errors/booking-not-found',
                notFoundTitle: 'Booking Not Found',
                notFoundMessage: 'Booking not found.',
                correlationId: (string) $request->attributes->get('correlation_id'),
            );
        } elseif (preg_match('#^payments/('.self::UUID_PATTERN.')$#D', $path, $m)) {
            $paymentId = $this->requireRfc4122Uuid($m[1], 'payment_id');
            $tenantId = $this->lookupTenantId(
                service: 'payments',
                internalPath: "/api/v1/internal/marketplace/payments/{$paymentId}/tenant",
                notFoundType: 'https://ticketing.local/errors/payment-not-found',
                notFoundTitle: 'Payment Not Found',
                notFoundMessage: 'Payment not found.',
                correlationId: (string) $request->attributes->get('correlation_id'),
            );
        } elseif (preg_match('#^tickets/(TKT-[0-9]{4}-[A-Z0-9]{8})$#D', $path, $m)) {
            $ticketCode = $m[1];
            $tenantId = $this->lookupTenantId(
                service: 'bookings',
                internalPath: "/api/v1/internal/marketplace/tickets/{$ticketCode}/tenant",
                notFoundType: 'https://ticketing.local/errors/ticket-not-found',
                notFoundTitle: 'Ticket Not Found',
                notFoundMessage: 'Ticket not found.',
                correlationId: (string) $request->attributes->get('correlation_id'),
            );
        }

        if ($tenantId === null) {
            throw new DomainException(
                message: 'A valid tenant must be specified via X-Tenant-Slug header or host subdomain.',
                statusCode: 400,
                errorType: 'https://ticketing.local/errors/tenant-required',
                title: 'Tenant Required',
            );
        }

        $tenant = $this->tenants->findById($tenantId);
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

        // Enforce ADMIN tenant scoping after auto-resolving a resource's owning tenant.
        $authRole = strtoupper((string) $request->attributes->get('auth_user_role', ''));
        if ($authRole === 'ADMIN') {
            $authUser = $request->attributes->get('auth_user');
            $userTenantId = is_array($authUser) ? ($authUser['tenant_id'] ?? null) : null;
            if ($userTenantId !== $tenant['id']) {
                throw new DomainException(
                    message: 'The authentication token does not belong to the requested tenant.',
                    statusCode: 403,
                    errorType: 'https://ticketing.local/errors/tenant-mismatch',
                    title: 'Tenant Mismatch',
                );
            }
        }

        return $tenant;
    }

    private function requireRfc4122Uuid(mixed $value, string $field): string
    {
        if (! is_string($value) || ! preg_match(self::RFC4122_UUID_REGEX, trim($value))) {
            throw new DomainException(
                message: "The {$field} field must be a valid UUID.",
                statusCode: 422,
                errorType: 'https://ticketing.local/errors/validation-failed',
                title: 'Validation Failed',
                errors: [$field => ["The {$field} field must be a valid UUID."]],
            );
        }

        return strtolower(trim($value));
    }

    private function lookupTenantId(
        string $service,
        string $internalPath,
        string $notFoundType,
        string $notFoundTitle,
        string $notFoundMessage,
        string $correlationId,
    ): string {
        $url = rtrim((string) config('gateway.services.'.$service), '/').$internalPath;

        try {
            $response = Http::connectTimeout(2)
                ->timeout(5)
                ->withoutRedirecting()
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-Internal-Service-Token' => (string) config('services_internal.internal_token', ''),
                    'X-Correlation-Id' => $correlationId,
                ])
                ->get($url);
        } catch (ConnectionException) {
            throw $this->serviceUnavailableException();
        }

        if ($response->status() === 404) {
            throw new DomainException(
                message: $notFoundMessage,
                statusCode: 404,
                errorType: $notFoundType,
                title: $notFoundTitle,
            );
        }

        if (! $response->successful()) {
            throw $this->serviceUnavailableException();
        }

        $tenantId = $response->json('tenant_id');
        if (! is_string($tenantId) || $tenantId === '') {
            throw $this->serviceUnavailableException();
        }

        return strtolower($tenantId);
    }

    /**
     * @param  array<string, mixed>  $tenant
     */
    private function bindResolvedTenant(Request $request, array $tenant): void
    {
        $request->attributes->set('resolved_tenant', $tenant);
        $request->attributes->set('resolved_tenant_id', (string) $tenant['id']);
        $request->attributes->set('resolved_tenant_slug', (string) $tenant['slug']);
        $request->headers->set('X-Tenant-Id', (string) $tenant['id']);
        $request->headers->set('X-Tenant-Slug', (string) $tenant['slug']);
    }

    /**
     * @param  array<string, mixed>  $tenant
     */
    private function maybeEnrichSingleResource(string $path, string $body, array $tenant): string
    {
        $shouldEnrich = (bool) preg_match('#^(?:events|bookings)/'.self::UUID_PATTERN.'$#D', $path);
        if (! $shouldEnrich || $body === '') {
            return $body;
        }

        $decoded = json_decode($body, true);
        if (! is_array($decoded) || ! is_array($decoded['data'] ?? null) || array_is_list($decoded['data'])) {
            return $body;
        }

        $decoded['data']['tenant'] = $this->tenants->publicView($tenant);

        return json_encode($decoded, JSON_THROW_ON_ERROR);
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
