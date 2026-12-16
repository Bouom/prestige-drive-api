<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Stamps the time of the latest scheduler run. Scheduled every minute: if the
 * stamp gets old, the `schedule:run` cron entry is missing or broken, and
 * every time-based job (reminders, document expiry, payouts) silently stops.
 */
class SchedulerHeartbeat extends Command
{
    public const CACHE_KEY = 'lcp:scheduler:last_run_at';

    protected $signature = 'lcp:scheduler-heartbeat';

    protected $description = 'Record that the scheduler ran (cron health check)';

    public function handle(): int
    {
        Cache::forever(self::CACHE_KEY, now()->toIso8601String());

        return self::SUCCESS;
    }
}
