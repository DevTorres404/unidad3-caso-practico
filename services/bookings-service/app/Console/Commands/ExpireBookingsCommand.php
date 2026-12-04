<?php

namespace App\Console\Commands;

use App\Services\BookingService;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

class ExpireBookingsCommand extends Command
{
    protected $signature = 'bookings:expire {--limit=100}';

    protected $description = 'Expire overdue PENDING bookings using SELECT FOR UPDATE SKIP LOCKED per tenant';

    public function handle(BookingService $bookingService, TenantContext $tenantContext): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $count = $tenantContext->id() !== null
            ? $tenantContext->runAs($tenantContext->idOrFail(), static fn (): int => $bookingService->expireOverdueBookings($limit))
            : $bookingService->expireOverdueBookingsAcrossTenants($limit);

        $this->info("Expired {$count} overdue bookings.");

        return self::SUCCESS;
    }
}
