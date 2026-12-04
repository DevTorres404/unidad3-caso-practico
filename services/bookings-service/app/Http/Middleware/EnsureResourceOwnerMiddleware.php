<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use App\Models\Booking;
use App\Models\Ticket;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureResourceOwnerMiddleware
{
    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = $this->tenantContext->idOrFail();
        $authUserId = (string) $request->attributes->get('auth_user_id', '');
        $authUserRole = strtoupper((string) $request->attributes->get('auth_user_role', 'USER'));

        // Tenant ADMIN may read resources within their active tenant (TenantScope + RLS still isolate foreign tenants to 404).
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

        $routeUserId = $request->route('userId');
        if (is_string($routeUserId) && $routeUserId !== $authUserId) {
            throw new DomainException(
                message: 'You are not authorized to access another user\'s bookings.',
                statusCode: 403,
                errorType: 'https://ticketing.local/errors/forbidden',
                title: 'Forbidden',
            );
        }

        $bookingId = $request->route('bookingId');
        if (is_string($bookingId)) {
            $booking = Booking::query()
                ->where('tenant_id', $tenantId)
                ->find($bookingId);
            if ($booking !== null && $booking->user_id !== $authUserId) {
                throw new DomainException(
                    message: 'You are not authorized to access this booking.',
                    statusCode: 403,
                    errorType: 'https://ticketing.local/errors/forbidden',
                    title: 'Forbidden',
                );
            }
        }

        $ticketCode = $request->route('ticketCode');
        if (is_string($ticketCode)) {
            $ticket = Ticket::query()
                ->where('tenant_id', $tenantId)
                ->where('ticket_code', $ticketCode)
                ->first();
            if ($ticket !== null && $ticket->user_id !== $authUserId) {
                throw new DomainException(
                    message: 'You are not authorized to access this ticket.',
                    statusCode: 403,
                    errorType: 'https://ticketing.local/errors/forbidden',
                    title: 'Forbidden',
                );
            }
        }

        return $next($request);
    }
}
