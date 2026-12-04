<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class InternalMarketplaceController extends Controller
{
    public function paymentTenant(string $paymentId): JsonResponse
    {
        $normalizedId = strtolower($paymentId);

        $row = DB::connection()->getDriverName() === 'pgsql'
            ? (DB::select('SELECT payment_id, booking_id, tenant_id, user_id, status FROM public.marketplace_payment_owner_tenant(?::uuid)', [$normalizedId])[0] ?? null)
            : DB::table('payment_transactions')
                ->selectRaw('id AS payment_id, booking_id, tenant_id, user_id, status')
                ->where('id', $normalizedId)
                ->first();

        if ($row === null) {
            throw new DomainException(
                message: 'Payment not found.',
                statusCode: 404,
                errorType: 'https://ticketing.local/errors/payment-not-found',
                title: 'Payment Not Found',
            );
        }

        return response()->json([
            'payment_id' => (string) $row->payment_id,
            'booking_id' => strtolower((string) $row->booking_id),
            'tenant_id' => strtolower((string) $row->tenant_id),
            'user_id' => strtolower((string) $row->user_id),
            'status' => (string) $row->status,
        ]);
    }
}
