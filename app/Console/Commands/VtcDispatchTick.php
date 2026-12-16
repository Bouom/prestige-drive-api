<?php

namespace App\Console\Commands;

use App\Models\VtcProviderProfile;
use App\Services\VtcDispatchService;
use Illuminate\Console\Command;

/**
 * Every 15 s: move immediate-ride offers that expired without an answer to
 * the next driver (polls do it too; this covers quiet moments), and put
 * offline drivers whose browser stopped sending its position (no ping for 2 min, §5.7bis).
 */
class VtcDispatchTick extends Command
{
    protected $signature = 'vtc:dispatch-tick';

    protected $description = 'VTC: advance expired dispatch offers, set silent drivers offline';

    public function handle(VtcDispatchService $dispatch): int
    {
        $moved = $dispatch->tick();

        $offline = VtcProviderProfile::where('is_online', true)
            ->where(fn ($q) => $q->whereNull('location_updated_at')->orWhere('location_updated_at', '<', now()->subSeconds((int) config('lcp.vtc.dispatch.location_ttl_seconds', 120))))
            ->update(['is_online' => false]);

        if ($moved || $offline) {
            $this->info("Offers moved: {$moved} · Drivers set offline: {$offline}");
        }

        return self::SUCCESS;
    }
}
