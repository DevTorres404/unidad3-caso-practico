<?php
namespace App\Http\Middleware;
use App\Clients\BookingClientInterface;
use App\Exceptions\DomainException;
use App\Models\PaymentTransaction;
use Closure;
use Illuminate\Http\Request;
class EnsureResourceOwnerMiddleware {
    public function __construct(private readonly BookingClientInterface $bookings) {}
    public function handle(Request $request, Closure $next) {
        if ($request->attributes->get('auth_user_role') === 'ADMIN') return $next($request);
        $paymentId = $request->route('paymentId');
        $owner = $paymentId ? PaymentTransaction::query()->findOrFail($paymentId)->user_id
            : $this->bookings->find($request->route('bookingId'), $request->attributes->get('correlation_id'))['user_id'];
        if ($owner !== $request->attributes->get('auth_user_id')) throw new DomainException('No tiene acceso a este pago.', 403);
        return $next($request);
    }
}
