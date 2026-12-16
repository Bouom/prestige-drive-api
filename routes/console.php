<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

/*
|--------------------------------------------------------------------------
| Scheduled tasks
|--------------------------------------------------------------------------
|
| Run by the cron entry in deploy/cron/lcp-scheduler (every minute):
|
|   * * * * * cd /path/to/louer-chauffeur-prestige-api && php artisan schedule:run >> /dev/null 2>&1
|
| Locally: `php artisan schedule:work` (started by `composer dev`).
| Time-based business jobs (VTC reminders T-24h/T-12h, document expiry,
| 11-day ride unlock, bi-weekly payouts) are registered here as their
| phases are built.
|
*/

// Cron health check — read by GET /api/admin/system/scheduler.
Schedule::command('lcp:scheduler-heartbeat')->everyMinute();

// VTC: unpaid release, T-24h contact details, T-12h reminders / no-driver alerts.
// Harmless while the module is off: it only acts on existing vtc_rides.
Schedule::command('vtc:process-rides')->everyFiveMinutes()->withoutOverlapping();

// VTC immediate rides: expired offers → next driver; silent drivers → offline.
Schedule::command('vtc:dispatch-tick')->everyFifteenSeconds()->withoutOverlapping();

// Documents (LCP + VTC): expiry warnings, then blocking in `enforce` mode.
Schedule::command('documents:check-expiry')->dailyAt('06:00')->withoutOverlapping();

// Bi-weekly payout batch (LCP + VTC) — drafted on Mondays once due.
Schedule::command('payouts:generate-batch')->weeklyOn(1, '07:00')->withoutOverlapping();

// Client / visitor activity retention.
Schedule::command('activity:prune')->dailyAt('03:30')->withoutOverlapping();

// Housekeeping
Schedule::command('passport:purge')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=720')->dailyAt('03:15')->withoutOverlapping();
