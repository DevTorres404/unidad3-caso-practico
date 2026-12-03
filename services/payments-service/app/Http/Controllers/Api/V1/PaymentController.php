<?php
namespace App\Http\Controllers\Api\V1;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreatePaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Services\PaymentService;
class PaymentController extends Controller {
    public function __construct(private readonly PaymentService $payments) {}
    public function store(CreatePaymentRequest $request) {
        $payment = $this->payments->create($request->validated(), $request->attributes->get('auth_user_id'),
            $request->attributes->get('auth_user_role'), $request->attributes->get('idempotency_key'), $request->attributes->get('correlation_id'));
        return (new PaymentResource($payment))->response()->setStatusCode(201);
    }
    public function show(string $paymentId) { return new PaymentResource($this->payments->find($paymentId)); }
    public function byBooking(string $bookingId) { return PaymentResource::collection($this->payments->listForBooking($bookingId)); }
}
