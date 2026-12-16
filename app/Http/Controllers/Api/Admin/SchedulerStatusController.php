<?php

namespace App\Http\Controllers\Api\Admin;

use App\Console\Commands\SchedulerHeartbeat;
use App\Http\Controllers\Api\BaseController;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class SchedulerStatusController extends BaseController
{
    /**
     * Whether the cron-driven scheduler is running, from its heartbeat.
     *
     * @tags Admin - System
     *
     * @authenticated
     */
    public function show(): JsonResponse
    {
        $lastRun = Cache::get(SchedulerHeartbeat::CACHE_KEY);
        $lastRunAt = $lastRun ? Carbon::parse($lastRun) : null;
        $staleAfter = (int) config('lcp.scheduler.heartbeat_stale_after_minutes', 5);

        $running = $lastRunAt !== null && $lastRunAt->greaterThan(now()->subMinutes($staleAfter));

        return $this->sendResponse([
            'running' => $running,
            'last_run_at' => $lastRunAt?->toIso8601String(),
            'stale_after_minutes' => $staleAfter,
            'hint' => $running
                ? null
                : 'Le planificateur ne tourne pas : ajoutez la tâche cron "* * * * * cd <chemin-api> && php artisan schedule:run >> /dev/null 2>&1" (voir deploy/cron/).',
        ], 'Statut du planificateur.');
    }
}
