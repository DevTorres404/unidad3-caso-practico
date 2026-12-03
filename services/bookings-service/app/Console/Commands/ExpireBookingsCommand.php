<?php

namespace App\Console\Commands;

use App\Services\BookingService;
use Illuminate\Console\Command;

class ExpireBookingsCommand extends Command
{
    protected $signature = 'bookings:expire {--limit=100}';

    protected $description = 'Expire overdue PENDING bookings using SELECT FOR UPDATE SKIP LOCKED';

    public function handle(BookingService $bookingService): int
    {
        $count = $bookingService->expireOverdueBookings(max(1, (int) $this->option('limit')));
        $this->info("Expired {$count} overdue bookings.");

        return self::SUCCESS;
    }
}
