<?php

namespace App\Console\Commands;

use App\Services\NotificationService;
use App\Services\PayoutBatchService;
use DomainException;
use Illuminate\Console\Command;

/**
 * Weekly check; a new batch is drafted once the last one is two weeks old.
 * Accounting then validates and pays it from the admin "Versements" page.
 */
class GeneratePayoutBatch extends Command
{
    protected $signature = 'payouts:generate-batch {--force : Draft a batch even if the last one is under two weeks old}';

    protected $description = 'Draft the bi-weekly driver / société payout batch (LCP + VTC)';

    public function handle(PayoutBatchService $payouts, NotificationService $notifications): int
    {
        if (! $this->option('force') && ! $payouts->isDue()) {
            $this->info('No batch due yet.');

            return self::SUCCESS;
        }

        try {
            $batch = $payouts->generate();
        } catch (DomainException $e) {
            $this->warn($e->getMessage());

            return self::SUCCESS;
        }

        $notifications->notifyAdmin('payout_batch_drafted', 'Lot de versements à valider', [
            'Période' => $batch->period_start->format('d/m/Y').' → '.$batch->period_end->format('d/m/Y'),
            'Comptes' => (string) $batch->items->count(),
            'Total' => number_format((float) $batch->total, 2, ',', ' ').' €',
        ]);

        $this->info("Batch {$batch->uuid} drafted: {$batch->items->count()} accounts, {$batch->total} €.");

        return self::SUCCESS;
    }
}
