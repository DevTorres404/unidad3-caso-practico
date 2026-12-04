<?php

namespace App\Http\Middleware;

use App\Clients\BookingClientInterface;
use App\Exceptions\DomainException;
use App\Models\PaymentTransaction;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureResourceOwnerMiddleware
{
    public function __construct(
        private readonly BookingClientInterface $bookings,
        private readonly TenantContext $tenantContext,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = $this->tenantContext->idOrFail();
        $authUserId = (string) $request->attributes->get('auth_user_id', '');
        $authUserRole = strtoupper((string) $request->attributes->get('auth_user_role', 'USER'));

        // Tenant ADMIN may read resources within their active tenant (TenantScope + RLS isolate foreign tenants to 404).
        if ($authUserRole === 'ADMIN') {
            return $next($request);
        }

        if ($authUserRole !== 'USER') {
            throw new DomainException(
                message: 'Your role is not authorized to access tenant customer resources.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/role-forbidden',
                title: 'Role Forbidden',
            );
        }

        $paymentId = $request->route('paymentId');
        if (is_string($paymentId)) {
            $owner = PaymentTransaction::query()
                ->where('tenant_id', $tenantId)
                ->findOrFail($paymentId)
                ->user_id;
        } else {
            $bookingId = (string) $request->route('bookingId');
            $correlationId = $request->attributes->get('correlation_id');
            $owner = $this->bookings->find($bookingId, is_string($correlationId) ? $correlationId : null)['user_id'];
        }

        if ($owner !== $authUserId) {
            throw new DomainException(
                message: 'You are not authorized to access this payment.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/forbidden',
                title: 'Forbidden',
            );
        }

        return $next($request);
    }
}
