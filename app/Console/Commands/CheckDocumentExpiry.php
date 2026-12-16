<?php

namespace App\Console\Commands;

use App\Services\DocumentComplianceService;
use Illuminate\Console\Command;

/**
 * Daily: expiry warnings, expired documents, automatic blocking / unblocking
 * (LCP and VTC). In `report` mode nothing is blocked — see
 * lcp.documents.enforcement and the admin "Conformité" page.
 */
class CheckDocumentExpiry extends Command
{
    protected $signature = 'documents:check-expiry';

    protected $description = 'Warn on expiring documents and block / unblock accounts and vehicles with expired ones';

    public function handle(DocumentComplianceService $compliance): int
    {
        $stats = $compliance->run();

        $this->info(sprintf(
            'Mode: %s · Alerts: %d · Documents expired: %d · Blocked: %d · Unblocked: %d',
            $stats['mode'], $stats['alerts'], $stats['expired'], $stats['blocked'], $stats['unblocked']
        ));

        return self::SUCCESS;
    }
}
