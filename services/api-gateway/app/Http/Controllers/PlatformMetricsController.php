<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainException;
use App\Services\TenantRegistryService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class PlatformMetricsController extends Controller
{
    private const EVENT_STATUSES = ['DRAFT', 'PUBLISHED', 'COMPLETED', 'CANCELLED'];

    private const SEAT_STATUSES = ['AVAILABLE', 'RESERVED', 'SOLD'];

    private const BOOKING_STATUSES = ['PENDING', 'CONFIRMED', 'CANCELLED', 'EXPIRED'];

    private const TICKET_STATUSES = ['ISSUED', 'VOIDED'];

    private const PAYMENT_STATUSES = ['APPROVED', 'REJECTED'];

    public function __construct(
        private readonly TenantRegistryService $tenants,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $downstream = $this->fetchDownstreamMetrics($request, null);
        $registeredTenants = $this->tenants->all();

        $summary = [
            'tenants' => [
                'total' => count($registeredTenants),
                'active' => 0,
                'suspended' => 0,
            ],
            'events' => $this->emptyStatusCounters(self::EVENT_STATUSES),
            'seats' => $this->emptyStatusCounters(self::SEAT_STATUSES),
            'bookings' => $this->emptyStatusCounters(self::BOOKING_STATUSES),
            'tickets' => $this->emptyStatusCounters(self::TICKET_STATUSES),
            'payments' => $this->emptyPaymentsCounters(),
        ];

        $tenantBreakdown = [];

        foreach ($registeredTenants as $tenant) {
            $tenantId = (string) $tenant['id'];
            if (($tenant['status'] ?? null) === TenantRegistryService::STATUS_ACTIVE) {
                $summary['tenants']['active']++;
            } else {
                $summary['tenants']['suspended']++;
            }

            $metrics = $this->buildTenantMetrics($tenantId, $downstream);

            $this->accumulateStatusCounters($summary['events'], $metrics['events'], self::EVENT_STATUSES);
            $this->accumulateStatusCounters($summary['seats'], $metrics['seats'], self::SEAT_STATUSES);
            $this->accumulateStatusCounters($summary['bookings'], $metrics['bookings'], self::BOOKING_STATUSES);
            $this->accumulateStatusCounters($summary['tickets'], $metrics['tickets'], self::TICKET_STATUSES);
            $this->accumulatePaymentCounters($summary['payments'], $metrics['payments']);

            $tenantBreakdown[] = [
                'tenant' => [
                    'id' => $tenant['id'],
                    'slug' => $tenant['slug'],
                    'name' => $tenant['name'],
                    'status' => $tenant['status'],
                ],
                'events' => $metrics['events'],
                'seats' => $metrics['seats'],
                'bookings' => $metrics['bookings'],
                'tickets' => $metrics['tickets'],
                'payments' => $this->formatPayments($metrics['payments']),
            ];
        }

        $summary['payments'] = $this->formatPayments($summary['payments']);

        return response()->json([
            'generated_at' => CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            'summary' => $summary,
            'tenants' => $tenantBreakdown,
        ]);
    }

    public function tenant(Request $request, string $tenantId): JsonResponse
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

        $downstream = $this->fetchDownstreamMetrics($request, (string) $tenant['id']);
        $metrics = $this->buildTenantMetrics((string) $tenant['id'], $downstream);

        return response()->json([
            'generated_at' => CarbonImmutable::now('UTC')->toIso8601ZuluString(),
            'tenant' => $this->tenants->publicView($tenant),
            'events' => $metrics['events'],
            'seats' => $metrics['seats'],
            'bookings' => $metrics['bookings'],
            'tickets' => $metrics['tickets'],
            'payments' => $this->formatPayments($metrics['payments']),
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function fetchDownstreamMetrics(Request $request, ?string $tenantId): array
    {
        $correlationId = (string) ($request->attributes->get('correlation_id') ?? $request->header('X-Correlation-Id', ''));
        $headers = [
            'Accept' => 'application/json',
            'X-Internal-Service-Token' => (string) config('services_internal.internal_token', ''),
            'X-Correlation-Id' => $correlationId,
        ];

        $query = $tenantId !== null ? ['tenant_id' => $tenantId] : [];
        $services = [
            'events' => rtrim((string) config('gateway.services.events'), '/').'/api/v1/internal/platform/metrics',
            'availability' => rtrim((string) config('gateway.services.availability'), '/').'/api/v1/internal/platform/metrics',
            'bookings' => rtrim((string) config('gateway.services.bookings'), '/').'/api/v1/internal/platform/metrics',
            'payments' => rtrim((string) config('gateway.services.payments'), '/').'/api/v1/internal/platform/metrics',
        ];

        try {
            $responses = Http::pool(function (Pool $pool) use ($services, $headers, $query): array {
                $pending = [];
                foreach ($services as $name => $url) {
                    $pending[] = $pool->as($name)
                        ->connectTimeout(2)
                        ->timeout(3)
                        ->withoutRedirecting()
                        ->withHeaders($headers)
                        ->get($url, $query);
                }

                return $pending;
            });
        } catch (Throwable $exception) {
            Log::warning('Platform metrics pool request failed', [
                'correlation_id' => $correlationId,
                'error' => $exception->getMessage(),
            ]);

            throw $this->metricsUnavailableException();
        }

        $parsed = [];
        foreach (array_keys($services) as $serviceName) {
            $response = $responses[$serviceName] ?? null;

            if ($response instanceof Throwable) {
                Log::warning('Platform metrics downstream service threw exception', [
                    'service' => $serviceName,
                    'correlation_id' => $correlationId,
                    'error' => $response->getMessage(),
                ]);

                throw $this->metricsUnavailableException();
            }

            if (! ($response instanceof Response) || ! $response->successful()) {
                Log::warning('Platform metrics downstream service returned unsuccessful response', [
                    'service' => $serviceName,
                    'correlation_id' => $correlationId,
                    'status' => $response instanceof Response ? $response->status() : null,
                ]);

                throw $this->metricsUnavailableException();
            }

            $body = $response->json();
            if (! is_array($body) || ! array_key_exists('tenants', $body) || ! is_array($body['tenants'])) {
                Log::warning('Platform metrics downstream service returned malformed payload', [
                    'service' => $serviceName,
                    'correlation_id' => $correlationId,
                    'status' => $response->status(),
                ]);

                throw $this->metricsUnavailableException();
            }

            $parsed[$serviceName] = $body['tenants'];
        }

        return $parsed;
    }

    private function metricsUnavailableException(): DomainException
    {
        return new DomainException(
            message: 'Platform metrics are temporarily unavailable because one or more internal services failed to respond.',
            statusCode: 503,
            errorType: 'https://ticketing.local/errors/service-unavailable',
            title: 'Service Unavailable',
            headers: ['Retry-After' => '2'],
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $downstream
     * @return array<string, array<string, mixed>>
     */
    private function buildTenantMetrics(string $tenantId, array $downstream): array
    {
        $eventsRow = is_array($downstream['events'][$tenantId]['events'] ?? null)
            ? $downstream['events'][$tenantId]['events']
            : [];
        $seatsRow = is_array($downstream['availability'][$tenantId]['seats'] ?? null)
            ? $downstream['availability'][$tenantId]['seats']
            : [];
        $bookingsRow = is_array($downstream['bookings'][$tenantId]['bookings'] ?? null)
            ? $downstream['bookings'][$tenantId]['bookings']
            : [];
        $ticketsRow = is_array($downstream['bookings'][$tenantId]['tickets'] ?? null)
            ? $downstream['bookings'][$tenantId]['tickets']
            : [];
        $paymentsRow = is_array($downstream['payments'][$tenantId]['payments'] ?? null)
            ? $downstream['payments'][$tenantId]['payments']
            : [];

        $payments = $this->normalizeStatusCounters($paymentsRow, self::PAYMENT_STATUSES);
        $revenue = [];
        if (is_array($paymentsRow['revenue_by_currency'] ?? null)) {
            foreach ($paymentsRow['revenue_by_currency'] as $currency => $amountCents) {
                $code = strtoupper(trim((string) $currency));
                if ($code !== '') {
                    $revenue[$code] = (int) $amountCents;
                }
            }
            ksort($revenue);
        }
        $payments['revenue_by_currency'] = $revenue;

        return [
            'events' => $this->normalizeStatusCounters($eventsRow, self::EVENT_STATUSES),
            'seats' => $this->normalizeStatusCounters($seatsRow, self::SEAT_STATUSES),
            'bookings' => $this->normalizeStatusCounters($bookingsRow, self::BOOKING_STATUSES),
            'tickets' => $this->normalizeStatusCounters($ticketsRow, self::TICKET_STATUSES),
            'payments' => $payments,
        ];
    }

    /**
     * @param  list<string>  $statuses
     * @return array<string, int>
     */
    private function emptyStatusCounters(array $statuses): array
    {
        $counters = [];
        foreach ($statuses as $status) {
            $counters[$status] = 0;
        }
        $counters['total'] = 0;

        return $counters;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyPaymentsCounters(): array
    {
        $counters = $this->emptyStatusCounters(self::PAYMENT_STATUSES);
        $counters['revenue_by_currency'] = [];

        return $counters;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $statuses
     * @return array<string, int>
     */
    private function normalizeStatusCounters(array $raw, array $statuses): array
    {
        $counters = [];
        $total = 0;
        foreach ($statuses as $status) {
            $count = max(0, (int) ($raw[$status] ?? 0));
            $counters[$status] = $count;
            $total += $count;
        }
        $counters['total'] = $total;

        return $counters;
    }

    /**
     * @param  array<string, int>  $target
     * @param  array<string, int>  $source
     * @param  list<string>  $statuses
     */
    private function accumulateStatusCounters(array &$target, array $source, array $statuses): void
    {
        foreach ($statuses as $status) {
            $target[$status] += (int) ($source[$status] ?? 0);
        }
        $target['total'] += (int) ($source['total'] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $source
     */
    private function accumulatePaymentCounters(array &$target, array $source): void
    {
        foreach (self::PAYMENT_STATUSES as $status) {
            $target[$status] += (int) ($source[$status] ?? 0);
        }
        $target['total'] += (int) ($source['total'] ?? 0);

        $sourceRevenue = is_array($source['revenue_by_currency'] ?? null) ? $source['revenue_by_currency'] : [];
        foreach ($sourceRevenue as $currency => $amountCents) {
            $target['revenue_by_currency'][$currency] = ($target['revenue_by_currency'][$currency] ?? 0) + (int) $amountCents;
        }
        ksort($target['revenue_by_currency']);
    }

    /**
     * @param  array<string, mixed>  $payments
     * @return array<string, mixed>
     */
    private function formatPayments(array $payments): array
    {
        $revenue = is_array($payments['revenue_by_currency'] ?? null) ? $payments['revenue_by_currency'] : [];
        $payments['revenue_by_currency'] = $revenue === [] ? (object) [] : $revenue;

        return $payments;
    }
}
