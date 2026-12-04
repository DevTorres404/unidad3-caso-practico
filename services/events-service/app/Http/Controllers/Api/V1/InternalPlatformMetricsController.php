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
    private const EVENT_STATUSES = ['DRAFT', 'PUBLISHED', 'COMPLETED', 'CANCELLED'];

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

        $rows = DB::connection()->getDriverName() === 'pgsql'
            ? DB::select('SELECT tenant_id, status, total FROM public.platform_events_metrics(?::uuid)', [$tenantId])
            : DB::table('events')
                ->selectRaw('tenant_id, status, COUNT(*) AS total')
                ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
                ->groupBy('tenant_id', 'status')
                ->get()
                ->all();

        $tenants = [];
        foreach ($rows as $row) {
            $tid = strtolower((string) $row->tenant_id);
            if (! isset($tenants[$tid])) {
                $tenants[$tid] = [
                    'events' => $this->emptyCounters(),
                ];
            }

            $status = strtoupper((string) $row->status);
            $count = (int) $row->total;

            if (in_array($status, self::EVENT_STATUSES, true)) {
                $tenants[$tid]['events'][$status] = $count;
                $tenants[$tid]['events']['total'] += $count;
            }
        }

        return response()->json([
            'tenants' => $tenants === [] ? (object) [] : $tenants,
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function emptyCounters(): array
    {
        $counters = [];
        foreach (self::EVENT_STATUSES as $status) {
            $counters[$status] = 0;
        }
        $counters['total'] = 0;

        return $counters;
    }
}
