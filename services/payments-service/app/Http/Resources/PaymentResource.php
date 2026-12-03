<?php
namespace App\Http\Resources;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
class PaymentResource extends JsonResource {
    public function toArray(Request $request): array { return [
        'id' => $this->id, 'booking_id' => $this->booking_id, 'user_id' => $this->user_id,
        'amount_cents' => $this->amount_cents, 'currency' => $this->currency,
        'payment_method' => $this->payment_method, 'status' => $this->status,
        'provider_reference' => $this->provider_reference, 'failure_reason' => $this->failure_reason,
        'processed_at' => $this->processed_at?->toIso8601String(), 'created_at' => $this->created_at?->toIso8601String(),
    ]; }
}
