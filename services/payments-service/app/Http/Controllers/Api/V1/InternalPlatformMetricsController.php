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
    private const PAYMENT_STATUSES = ['APPROVED', 'REJECTED'];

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
            ? DB::select(
                'SELECT tenant_id, status, currency, total_count, approved_amount_cents FROM public.platform_payments_metrics(?::uuid)',
                [$tenantId],
            )
            : DB::table('payment_transactions')
                ->selectRaw("tenant_id, status, currency, COUNT(*) AS total_count, COALESCE(SUM(CASE WHEN status = 'APPROVED' THEN amount_cents ELSE 0 END), 0) AS approved_amount_cents")
                ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
                ->groupBy('tenant_id', 'status', 'currency')
                ->get()
                ->all();

        $tenants = [];
        foreach ($rows as $row) {
            $tid = strtolower((string) $row->tenant_id);
            if (! isset($tenants[$tid])) {
                $tenants[$tid] = [
                    'payments' => [
                        'APPROVED' => 0,
                        'REJECTED' => 0,
                        'total' => 0,
                        'revenue_by_currency' => [],
                    ],
                ];
            }

            $status = strtoupper((string) $row->status);
            $count = (int) $row->total_count;

            if (in_array($status, self::PAYMENT_STATUSES, true)) {
                $tenants[$tid]['payments'][$status] += $count;
                $tenants[$tid]['payments']['total'] += $count;
            }

            $approvedAmount = (int) $row->approved_amount_cents;
            if ($status === 'APPROVED' && $approvedAmount > 0) {
                $currency = strtoupper(trim((string) $row->currency));
                if ($currency !== '') {
                    $tenants[$tid]['payments']['revenue_by_currency'][$currency] =
                        ($tenants[$tid]['payments']['revenue_by_currency'][$currency] ?? 0) + $approvedAmount;
                }
            }
        }

        foreach ($tenants as $tid => $bucket) {
            $revenue = $bucket['payments']['revenue_by_currency'];
            ksort($revenue);
            $tenants[$tid]['payments']['revenue_by_currency'] = $revenue === [] ? (object) [] : $revenue;
        }

        return response()->json([
            'tenants' => $tenants === [] ? (object) [] : $tenants,
        ]);
    }
}
