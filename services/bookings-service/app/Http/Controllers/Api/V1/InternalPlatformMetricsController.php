<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InternalPlatformMetricsController extends Controller
{
    private const BOOKING_STATUSES = ['PENDING', 'CONFIRMED', 'CANCELLED', 'EXPIRED'];

    private const TICKET_STATUSES = ['ISSUED', 'VOIDED'];

    public function __invoke(Request $request): JsonResponse
    {
        $tenantIdParam = $request->query('tenant_id');
        $tenantId = null;

        if ($tenantIdParam !== null && $tenantIdParam !== '') {
            if (! is_string($tenantIdParam) || ! Str::isUuid($tenantIdParam)) {
                throw new DomainException(
                    message: 'The tenant_id query parameter must be a valid UUID.',
                    statusCode: 422,
                    errorType: 'https://ticketing.local/errors/validation-failed',
                    title: 'Validation Failed',
                    errors: ['tenant_id' => ['The tenant_id field must be a valid UUID.']],
                );
            }
            $tenantId = strtolower($tenantIdParam);
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            $bookingRows = DB::select('SELECT tenant_id, status, total FROM public.platform_bookings_metrics(?::uuid)', [$tenantId]);
            $ticketRows = DB::select('SELECT tenant_id, status, total FROM public.platform_tickets_metrics(?::uuid)', [$tenantId]);
        } else {
            $bookingRows = DB::table('bookings')
                ->selectRaw('tenant_id, status, COUNT(*) AS total')
                ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
                ->groupBy('tenant_id', 'status')
                ->get()
                ->all();

            $ticketRows = DB::table('tickets')
                ->selectRaw('tenant_id, status, COUNT(*) AS total')
                ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
                ->groupBy('tenant_id', 'status')
                ->get()
                ->all();
        }

        $tenants = [];

        foreach ($bookingRows as $row) {
            $tid = strtolower((string) $row->tenant_id);
            if (! isset($tenants[$tid])) {
                $tenants[$tid] = $this->emptyTenantBucket();
            }

            $status = strtoupper((string) $row->status);
            $count = (int) $row->total;

            if (in_array($status, self::BOOKING_STATUSES, true)) {
                $tenants[$tid]['bookings'][$status] = $count;
                $tenants[$tid]['bookings']['total'] += $count;
            }
        }

        foreach ($ticketRows as $row) {
            $tid = strtolower((string) $row->tenant_id);
            if (! isset($tenants[$tid])) {
                $tenants[$tid] = $this->emptyTenantBucket();
            }

            $status = strtoupper((string) $row->status);
            $count = (int) $row->total;

            if (in_array($status, self::TICKET_STATUSES, true)) {
                $tenants[$tid]['tickets'][$status] = $count;
                $tenants[$tid]['tickets']['total'] += $count;
            }
        }

        return response()->json([
            'tenants' => $tenants === [] ? (object) [] : $tenants,
        ]);
    }

    /**
     * @return array{bookings: array<string, int>, tickets: array<string, int>}
     */
    private function emptyTenantBucket(): array
    {
        return [
            'bookings' => $this->emptyCounters(self::BOOKING_STATUSES),
            'tickets' => $this->emptyCounters(self::TICKET_STATUSES),
        ];
    }

    /**
     * @param  list<string>  $statuses
     * @return array<string, int>
     */
    private function emptyCounters(array $statuses): array
    {
        $counters = [];
        foreach ($statuses as $status) {
            $counters[$status] = 0;
        }
        $counters['total'] = 0;

        return $counters;
    }
}
