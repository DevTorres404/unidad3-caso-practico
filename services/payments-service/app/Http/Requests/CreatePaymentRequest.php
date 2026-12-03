<?php
namespace App\Http\Requests;
use Illuminate\Foundation\Http\FormRequest;
class CreatePaymentRequest extends FormRequest {
    public function authorize(): bool { return true; }
    public function rules(): array { return [
        'booking_id' => ['required','uuid'], 'amount_cents' => ['required','integer','min:1','max:2147483647'],
        'currency' => ['required','in:USD'], 'payment_method' => ['required','in:SIMULATED_CARD,SIMULATED_WALLET,SIMULATED_TRANSFER'],
        'simulation_mode' => ['sometimes','in:AUTO,APPROVE,REJECT'],
    ]; }
}
