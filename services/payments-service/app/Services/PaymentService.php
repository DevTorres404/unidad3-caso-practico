<?php

namespace App\Services;

use App\Clients\BookingClientInterface;
use App\Exceptions\DomainException;
use App\Models\OutboxMessage;
use App\Models\PaymentTransaction;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class PaymentService
{
    private const LOCK_TTL_SECONDS = 10;

    public function __construct(
        private readonly BookingClientInterface $bookings,
        private readonly TenantContext $tenantContext,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input, string $userId, string $role, string $key, ?string $correlationId): PaymentTransaction
    {
        $tenantId = $this->tenantContext->idOrFail();
        $bookingId = (string) $input['booking_id'];

        $lock = null;
        try {
            $lock = Cache::lock("payment:lock:{$tenantId}:{$bookingId}", self::LOCK_TTL_SECONDS);
            if (! $lock->get()) {
                throw new DomainException(
                    message: 'Another payment for this booking is currently being processed. Please retry.',
                    statusCode: 503,
                    errorType: 'https://ticketing.local/errors/lock-timeout',
                    title: 'Service Temporarily Unavailable',
                    headers: ['Retry-After' => '2'],
                );
            }
        } catch (DomainException $e) {
            throw $e;
        } catch (Throwable) {
            $lock = null;
            Log::warning('Redis unavailable; preserving PostgreSQL transactional payment lock.', [
                'tenant_id' => $tenantId,
                'booking_id' => $bookingId,
                'correlation_id' => $correlationId,
            ]);
        }

        try {
            $payment = DB::transaction(function () use ($tenantId, $bookingId, $input, $userId, $role, $key, $correlationId): PaymentTransaction {
                if (DB::getDriverName() === 'pgsql') {
                    DB::select("SELECT set_config('app.current_tenant_id', ?, true)", [$tenantId]);
                    DB::statement("SET LOCAL lock_timeout = '3s'");
                }

                DB::table('payment_booking_locks')->insertOrIgnore([
                    'tenant_id' => $tenantId,
                    'booking_id' => $bookingId,
                ]);
                DB::table('payment_booking_locks')
                    ->where('tenant_id', $tenantId)
                    ->where('booking_id', $bookingId)
                    ->lockForUpdate()
                    ->first();

                if (
                    PaymentTransaction::query()
                        ->where('tenant_id', $tenantId)
                        ->where('booking_id', $bookingId)
                        ->where('status', 'APPROVED')
                        ->exists()
                ) {
                    throw new DomainException(
                        message: 'This booking already has an approved payment.',
                        statusCode: 409,
                        errorType: 'https://ticketing.local/errors/payment-already-approved',
                        title: 'Payment Already Approved',
                    );
                }

                $booking = $this->bookings->find($bookingId, $correlationId);

                if (isset($booking['tenant_id']) && strtolower((string) $booking['tenant_id']) !== strtolower($tenantId)) {
                    throw new DomainException(
                        message: 'The requested booking does not belong to the active tenant.',
                        statusCode: 403,
                        errorType: 'https://ticketing.local/errors/tenant-mismatch',
                        title: 'Tenant Mismatch',
                    );
                }

                if (strtoupper($role) !== 'USER') {
                    throw new DomainException(
                        message: 'Accounts with ADMIN or SUPER_ADMIN roles are not permitted to purchase or pay for tickets.',
                        statusCode: 403,
                        errorType: 'https://ticketing.local/errors/role-forbidden-purchase',
                        title: 'Role Forbidden Purchase',
                    );
                }

                if ($booking['user_id'] !== $userId) {
                    throw new DomainException(
                        message: 'This booking belongs to another user.',
                        statusCode: 403,
                        errorType: 'https://ticketing.local/errors/forbidden',
                        title: 'Forbidden',
                    );
                }

                if ($booking['status'] !== 'PENDING' || CarbonImmutable::parse($booking['expires_at'])->isPast()) {
                    throw new DomainException(
                        message: 'The booking is no longer eligible for payment.',
                        statusCode: 409,
                        errorType: 'https://ticketing.local/errors/booking-not-payable',
                        title: 'Booking Not Payable',
                    );
                }

                if ((int) $booking['total_amount_cents'] !== (int) $input['amount_cents'] || $booking['currency'] !== $input['currency']) {
                    throw new DomainException(
                        message: 'The payment amount or currency does not match the booking total.',
                        statusCode: 422,
                        errorType: 'https://ticketing.local/errors/payment-amount-mismatch',
                        title: 'Payment Amount Mismatch',
                    );
                }

                $mode = $input['simulation_mode'] ?? 'AUTO';
                $delay = max(0, min(2000, (int) config('payments.latency_ms')));
                if ($delay) {
                    usleep($delay * 1000);
                }

                // Recheck expiration after simulated latency, before recording a charge.
                if (CarbonImmutable::parse($booking['expires_at'])->isPast()) {
                    throw new DomainException(
                        message: 'The booking expired before payment could be finalized.',
                        statusCode: 409,
                        errorType: 'https://ticketing.local/errors/booking-expired',
                        title: 'Booking Expired',
                    );
                }

                $approved = $mode === 'APPROVE'
                    || ($mode === 'AUTO' && random_int(1, 1000000) <= max(0, min(1, (float) config('payments.approval_rate'))) * 1000000);

                $payment = PaymentTransaction::query()->create([
                    'tenant_id' => $tenantId,
                    'booking_id' => $bookingId,
                    'user_id' => $booking['user_id'],
                    'amount_cents' => $input['amount_cents'],
                    'currency' => $input['currency'],
                    'payment_method' => $input['payment_method'],
                    'status' => $approved ? 'APPROVED' : 'REJECTED',
                    'provider_reference' => 'SIM-TXN-'.Str::uuid(),
                    'failure_reason' => $approved ? null : 'SIMULATED_REJECTION',
                    'idempotency_key' => $key,
                    'processed_at' => now()->utc(),
                ]);

                $type = $approved ? 'payment.approved' : 'payment.rejected';
                $payload = [
                    'payment_id' => $payment->id,
                    'booking_id' => $payment->booking_id,
                    'user_id' => $payment->user_id,
                    'amount_cents' => $payment->amount_cents,
                    'provider_reference' => $payment->provider_reference,
                    'processed_at' => $payment->processed_at->toIso8601String(),
                ];
                if (! $approved) {
                    $payload['failure_reason'] = $payment->failure_reason;
                }

                OutboxMessage::query()->create([
                    'tenant_id' => $tenantId,
                    'message_id' => (string) Str::uuid(),
                    'event_type' => $type,
                    'routing_key' => $type,
                    'correlation_id' => $correlationId ?: (string) Str::uuid(),
                    'payload' => $payload,
                    'created_at' => now()->utc(),
                    'attempts' => 0,
                ]);

                return $payment;
            });

            // Best-effort eager outbox dispatch right after commit on HTTP requests; scheduler remains the durability fallback (REQ-COM-09)
            if (PHP_SAPI !== 'cli') {
                try {
                    app(OutboxRelayService::class)->dispatchPending(10);
                } catch (Throwable $e) {
                    Log::warning('Eager payment outbox dispatch failed; scheduler will retry', [
                        'tenant_id' => $tenantId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return $payment;
        } catch (QueryException $e) {
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            if (in_array($sqlState, ['55P03', '57014', '40P01'], true)) {
                throw new DomainException(
                    message: 'Payment lock acquisition timed out due to contention. Please retry.',
                    statusCode: 503,
                    errorType: 'https://ticketing.local/errors/lock-timeout',
                    title: 'Service Temporarily Unavailable',
                    headers: ['Retry-After' => '2'],
                );
            }
            if ($sqlState === '23505') {
                throw new DomainException(
                    message: 'This payment has already been recorded.',
                    statusCode: 409,
                    errorType: 'https://ticketing.local/errors/payment-duplicate',
                    title: 'Duplicate Payment',
                );
            }

            throw $e;
        } finally {
            if ($lock !== null) {
                try {
                    $lock->release();
                } catch (Throwable) {
                    Log::warning('Failed to release Redis payment lock; it will expire by TTL.');
                }
            }
        }
    }

    public function find(string $id): PaymentTransaction
    {
        $tenantId = $this->tenantContext->idOrFail();

        return PaymentTransaction::query()
            ->where('tenant_id', $tenantId)
            ->findOrFail($id);
    }

    /**
     * @return Collection<int, PaymentTransaction>
     */
    public function listForBooking(string $id): Collection
    {
        $tenantId = $this->tenantContext->idOrFail();

        return PaymentTransaction::query()
            ->where('tenant_id', $tenantId)
            ->where('booking_id', $id)
            ->orderByDesc('created_at')
            ->get();
    }
}
