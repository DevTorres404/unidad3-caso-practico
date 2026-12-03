<?php
namespace App\Services;

use App\Clients\BookingClientInterface;
use App\Exceptions\DomainException;
use App\Models\{PaymentTransaction, OutboxMessage};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Cache, DB, Log};
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;
use Throwable;

class PaymentService {
    public function __construct(private readonly BookingClientInterface $bookings) {}

    public function create(array $input, string $userId, string $role, string $key, ?string $correlationId): PaymentTransaction {
        $lock = null;
        try {
            $lock = Cache::lock('lock:payment:booking:'.$input['booking_id'], 30);
            if (! $lock->get()) throw new DomainException('Otro pago está procesándose.', 503, headers: ['Retry-After' => '2']);
        } catch (DomainException $e) { throw $e; }
        catch (Throwable) { $lock = null; Log::warning('Redis no disponible; se conserva el bloqueo transaccional de pagos.'); }

        try {
            $payment = DB::transaction(function () use ($input, $userId, $role, $key, $correlationId) {
                if (DB::getDriverName() === 'pgsql') DB::statement("SET LOCAL lock_timeout = '3s'");
                DB::table('payment_booking_locks')->insertOrIgnore(['booking_id' => $input['booking_id']]);
                DB::table('payment_booking_locks')->where('booking_id', $input['booking_id'])->lockForUpdate()->first();
                if (PaymentTransaction::query()->where('booking_id', $input['booking_id'])->where('status', 'APPROVED')->exists()) {
                    throw new DomainException('La reserva ya tiene un pago aprobado.', 409);
                }
                $booking = $this->bookings->find($input['booking_id'], $correlationId);
                if ($booking['user_id'] !== $userId && $role !== 'ADMIN') throw new DomainException('La reserva pertenece a otro usuario.', 403);
                if ($booking['status'] !== 'PENDING' || CarbonImmutable::parse($booking['expires_at'])->isPast()) throw new DomainException('La reserva no está vigente.', 409);
                if ((int) $booking['total_amount_cents'] !== (int) $input['amount_cents'] || $booking['currency'] !== $input['currency']) throw new DomainException('El importe no coincide con la reserva.', 422);
                $mode = $input['simulation_mode'] ?? 'AUTO';
                $delay = max(0, min(2000, (int) config('payments.latency_ms')));
                if ($delay) usleep($delay * 1000);
                // Recheck expiration after simulated latency, before recording a charge.
                if (CarbonImmutable::parse($booking['expires_at'])->isPast()) throw new DomainException('La reserva ha expirado.', 409);
                $approved = $mode === 'APPROVE' || ($mode === 'AUTO' && random_int(1, 1000000) <= max(0, min(1, (float) config('payments.approval_rate'))) * 1000000);
                $payment = PaymentTransaction::query()->create([
                    'booking_id' => $input['booking_id'], 'user_id' => $booking['user_id'],
                    'amount_cents' => $input['amount_cents'], 'currency' => $input['currency'],
                    'payment_method' => $input['payment_method'], 'status' => $approved ? 'APPROVED' : 'REJECTED',
                    'provider_reference' => 'SIM-TXN-'.Str::uuid(), 'failure_reason' => $approved ? null : 'SIMULATED_REJECTION',
                    'idempotency_key' => $key, 'processed_at' => now()->utc(),
                ]);
                $type = $approved ? 'payment.approved' : 'payment.rejected';
                $payload = ['payment_id' => $payment->id, 'booking_id' => $payment->booking_id, 'user_id' => $payment->user_id,
                    'amount_cents' => $payment->amount_cents, 'provider_reference' => $payment->provider_reference,
                    'processed_at' => $payment->processed_at->toIso8601String()];
                if (! $approved) $payload['failure_reason'] = $payment->failure_reason;
                OutboxMessage::query()->create(['message_id' => (string) Str::uuid(), 'event_type' => $type, 'routing_key' => $type,
                    'correlation_id' => $correlationId ?: (string) Str::uuid(), 'payload' => $payload, 'created_at' => now()->utc(), 'attempts' => 0]);
                return $payment;
            });

            // Best-effort eager outbox dispatch right after commit on HTTP requests; scheduler remains the durability fallback (REQ-COM-09)
            if (PHP_SAPI !== 'cli') {
                try {
                    app(OutboxRelayService::class)->dispatchPending(10);
                } catch (Throwable $e) {
                    Log::warning('Eager payment outbox dispatch failed; scheduler will retry', ['error' => $e->getMessage()]);
                }
            }

            return $payment;
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['55P03', '57014', '40P01'], true)) throw new DomainException('Tiempo de bloqueo agotado.', 503, headers: ['Retry-After' => '2']);
            if ($e->getCode() === '23505') throw new DomainException('El pago ya fue registrado.', 409);
            throw $e;
        } finally {
            if ($lock !== null) { try { $lock->release(); } catch (Throwable) { Log::warning('No se pudo liberar lock de Redis; vencerá por TTL.'); } }
        }
    }

    public function find(string $id): PaymentTransaction { return PaymentTransaction::query()->findOrFail($id); }
    public function listForBooking(string $id) { return PaymentTransaction::query()->where('booking_id', $id)->orderByDesc('created_at')->get(); }
}
