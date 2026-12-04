<?php

namespace Database\Seeders;

use App\Tenancy\TenantContext;
use Database\Seeders\Support\DemoDataset as Demo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PaymentsDemoSeeder extends Seeder
{
    public function run(): void
    {
        $tenantContext = app(TenantContext::class);

        foreach (Demo::tenants() as $tenant) {
            $tenantKey = (string) $tenant['key'];
            $tenantId = (string) $tenant['id'];
            $tenantSlug = (string) $tenant['slug'];

            $tenantContext->runAs($tenantId, function () use ($tenantKey, $tenantId): void {
                foreach (Demo::bookingsForTenant($tenantKey) as $booking) {
                    if ($booking['payment_status'] === null) {
                        continue;
                    }

                    $payment = Demo::paymentRow($booking);
                    if (DB::table('payment_transactions')->where('tenant_id', $tenantId)->where('id', $payment['id'])->exists()) {
                        continue;
                    }

                    DB::table('payment_booking_locks')->insertOrIgnore([
                        'tenant_id' => $tenantId,
                        'booking_id' => $payment['booking_id'],
                    ]);
                    DB::table('payment_transactions')->insert($payment);

                    $response = $payment;
                    unset($response['idempotency_key'], $response['updated_at']);
                    $response['processed_at'] = $payment['processed_at']?->toIso8601String();
                    $response['created_at'] = $payment['created_at']->toIso8601String();

                    DB::table('idempotency_records')->insertOrIgnore(Demo::receipt(
                        $tenantId,
                        $payment['idempotency_key'],
                        $payment['user_id'],
                        'api/v1/payments',
                        [
                            'booking_id' => $payment['booking_id'],
                            'amount_cents' => $payment['amount_cents'],
                            'currency' => 'USD',
                            'payment_method' => $payment['payment_method'],
                            'simulation_mode' => match ($payment['status']) {
                                'APPROVED' => 'APPROVE',
                                'REJECTED' => 'REJECT',
                                default => 'AUTO',
                            },
                        ],
                        ['data' => $response],
                    ));

                    if ($payment['status'] === 'PENDING') {
                        continue;
                    }

                    $type = $payment['status'] === 'APPROVED' ? 'payment.approved' : 'payment.rejected';
                    $payload = [
                        'payment_id' => $payment['id'],
                        'booking_id' => $payment['booking_id'],
                        'user_id' => $payment['user_id'],
                        'amount_cents' => $payment['amount_cents'],
                        'provider_reference' => $payment['provider_reference'],
                        'processed_at' => $payment['processed_at']->toIso8601String(),
                    ];
                    if ($payment['failure_reason']) {
                        $payload['failure_reason'] = $payment['failure_reason'];
                    }

                    DB::table('outbox_messages')->insertOrIgnore(Demo::outbox(
                        $tenantId,
                        $type,
                        $booking['key'],
                        $payload,
                        $payment['processed_at'],
                    ));
                }
            }, $tenantSlug);
        }
    }
}
