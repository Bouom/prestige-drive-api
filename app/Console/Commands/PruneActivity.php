<?php

namespace App\Console\Commands;

use App\Models\ActivityEvent;
use Illuminate\Console\Command;

/**
 * Activity is kept lcp.activity.retention_months (13, CNIL guidance), then deleted.
 */
class PruneActivity extends Command
{
    protected $signature = 'activity:prune';

    protected $description = 'Delete client / visitor activity older than the retention period';

    public function handle(): int
    {
        $months = (int) config('lcp.activity.retention_months', 13);
        $deleted = ActivityEvent::where('created_at', '<', now()->subMonths($months))->delete();

        $this->info("Deleted {$deleted} activity events older than {$months} months.");

        return self::SUCCESS;
    }
}
