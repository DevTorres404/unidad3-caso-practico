<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainException;
use App\Models\Booking;
use App\Models\Ticket;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureResourceOwnerMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $authUserId = (string) $request->attributes->get('auth_user_id', '');
        $authUserRole = strtoupper((string) $request->attributes->get('auth_user_role', 'USER'));

        if ($authUserRole === 'ADMIN') {
            return $next($request);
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
            $booking = Booking::query()->find($bookingId);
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
            $ticket = Ticket::query()->where('ticket_code', $ticketCode)->first();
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
