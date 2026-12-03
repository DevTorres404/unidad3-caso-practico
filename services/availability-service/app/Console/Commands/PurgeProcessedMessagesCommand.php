<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeProcessedMessagesCommand extends Command
{
    protected $signature = 'availability:purge-processed-messages {--days=7}';

    protected $description = 'Purge processed_messages older than 7 days (REQ-COM-05)';

    public function handle(): int
    {
        $days = max(7, (int) $this->option('days'));
        $cutoff = now()->utc()->subDays($days);

        $deleted = DB::table('processed_messages')
            ->where('processed_at', '<', $cutoff)
            ->delete();

        $this->info("Purged {$deleted} processed_messages older than {$days} days.");

        return self::SUCCESS;
    }
}
