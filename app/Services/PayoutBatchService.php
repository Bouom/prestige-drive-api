<?php

namespace App\Services;

use App\Models\Company;
use App\Models\DriverLedgerEntry;
use App\Models\DriverProfile;
use App\Models\PayoutBatch;
use App\Models\PayoutBatchItem;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Every two weeks (vtc_spec.md §7.5): what LCP owes each settlement account,
 * from the shared driver ledger, split LCP / VTC.
 *
 * The amount is the account's net balance at the end of the period, so it
 * already nets card rides owed to the driver against cash he collected and
 * accepted claims. A société is paid for its company_employed drivers
 * (DriverProfile::settlesWithCompany()), with a per-driver breakdown.
 *
 * draft → validated (accounting) → paid: paying writes the ledger entries
 * that bring each settled (driver, service) balance back to zero.
 */
class PayoutBatchService
{
    public function __construct(
        private DriverLedgerService $ledger,
        private NotificationService $notifications,
    ) {}

    public function isDue(): bool
    {
        $last = PayoutBatch::where('status', '!=', 'cancelled')->latest('period_end')->first();

        return ! $last || $last->period_end->lte(now()->subDays(14)->startOfDay());
    }

    /**
     * @throws DomainException
     */
    public function generate(?User $by = null, ?Carbon $periodEnd = null): PayoutBatch
    {
        if (PayoutBatch::whereIn('status', ['draft', 'validated'])->exists()) {
            throw new DomainException('Un lot de versements est déjà en cours : validez-le ou annulez-le d\'abord.');
        }

        $periodEnd = ($periodEnd ?? now())->copy()->endOfDay();
        $last = PayoutBatch::where('status', 'paid')->latest('period_end')->first();
        $periodStart = $last ? $last->period_end->copy()->addDay() : $periodEnd->copy()->subDays(13)->startOfDay();

        $rows = DriverLedgerEntry::query()
            ->join('driver_profiles', 'driver_profiles.id', '=', 'driver_ledger_entries.driver_profile_id')
            ->where('driver_ledger_entries.status', 'confirmed')
            ->where('driver_ledger_entries.occurred_at', '<=', $periodEnd)
            ->groupBy('driver_ledger_entries.driver_profile_id', 'driver_ledger_entries.service_line', 'driver_profiles.company_id', 'driver_profiles.employment_type')
            ->selectRaw('driver_ledger_entries.driver_profile_id as driver_profile_id,
                driver_ledger_entries.service_line as service_line,
                driver_profiles.company_id as company_id,
                driver_profiles.employment_type as employment_type,
                SUM(driver_ledger_entries.amount) as balance')
            ->get()
            ->filter(fn ($row) => abs((float) $row->balance) >= 0.01);

        $drivers = DriverProfile::with('user')->whereIn('id', $rows->pluck('driver_profile_id'))->get()->keyBy('id');

        $accounts = $rows->groupBy(fn ($row) => $row->employment_type === 'company_employed' && $row->company_id
            ? 'company:'.$row->company_id
            : 'driver:'.$row->driver_profile_id);

        return DB::transaction(function () use ($accounts, $drivers, $periodStart, $periodEnd, $by) {
            $batch = PayoutBatch::create([
                'period_start' => $periodStart->toDateString(),
                'period_end' => $periodEnd->toDateString(),
                'status' => 'draft',
                'created_by' => $by?->id,
            ]);

            foreach ($accounts as $key => $accountRows) {
                $lcp = round((float) $accountRows->where('service_line', 'lcp')->sum('balance'), 2);
                $vtc = round((float) $accountRows->where('service_line', 'vtc')->sum('balance'), 2);
                $total = round($lcp + $vtc, 2);

                // Only what LCP owes. A negative account is recovered by
                // prélèvement from the payments dashboard, not here.
                if ($total < 0.01) {
                    continue;
                }

                [$type, $id] = explode(':', $key);
                $company = $type === 'company' ? Company::find($id) : null;
                $driver = $type === 'driver' ? $drivers->get((int) $id) : null;

                PayoutBatchItem::create([
                    'payout_batch_id' => $batch->id,
                    'account_type' => $type,
                    'driver_profile_id' => $driver?->id,
                    'company_id' => $company?->id,
                    'name' => $company?->legal_name ?? $driver?->user?->full_name ?? '—',
                    'iban' => $company?->iban ?? $driver?->iban,
                    'amount_lcp' => $lcp,
                    'amount_vtc' => $vtc,
                    'total' => $total,
                    'breakdown' => $accountRows->map(fn ($row) => [
                        'driver_profile_id' => (int) $row->driver_profile_id,
                        'driver' => $drivers->get($row->driver_profile_id)?->user?->full_name,
                        'service_line' => $row->service_line,
                        'amount' => round((float) $row->balance, 2),
                    ])->values()->all(),
                ]);
            }

            $items = $batch->items();
            $batch->update([
                'total_lcp' => (float) (clone $items)->sum('amount_lcp'),
                'total_vtc' => (float) (clone $items)->sum('amount_vtc'),
                'total' => (float) (clone $items)->sum('total'),
            ]);

            return $batch->fresh('items');
        });
    }

    /**
     * @throws DomainException
     */
    public function validate(PayoutBatch $batch, User $by): void
    {
        if ($batch->status !== 'draft') {
            throw new DomainException('Seul un lot en brouillon peut être validé.');
        }

        $batch->update(['status' => 'validated', 'validated_by' => $by->id, 'validated_at' => now()]);
    }

    /**
     * Record the virements as done.
     *
     * @param  array<int, string>  $references  item id => bank reference
     *
     * @throws DomainException
     */
    public function markPaid(PayoutBatch $batch, User $by, array $references = []): void
    {
        if ($batch->status !== 'validated') {
            throw new DomainException('Le lot doit être validé par la comptabilité avant d\'être payé.');
        }

        DB::transaction(function () use ($batch, $by, $references) {
            foreach ($batch->items()->where('status', 'pending')->get() as $item) {
                $reference = $references[$item->id] ?? null;

                foreach ($item->breakdown as $line) {
                    $driver = DriverProfile::find($line['driver_profile_id']);
                    if (! $driver || abs($line['amount']) < 0.01) {
                        continue;
                    }

                    $attributes = [
                        'service_line' => $line['service_line'],
                        'external_reference' => $reference,
                        'notes' => "Versement du {$batch->period_end->format('d/m/Y')}",
                    ];

                    // A positive part is paid out; a negative part was netted
                    // inside this transfer, so it is cleared by an adjustment.
                    $line['amount'] > 0
                        ? $this->ledger->recordManual($driver, 'payout_paid', $line['amount'], $by, $attributes)
                        : $this->ledger->recordManual($driver, 'adjustment', abs($line['amount']), $by, $attributes);
                }

                $item->update(['status' => 'paid', 'external_reference' => $reference]);
                $this->notifyAccount($item);
            }

            $batch->update(['status' => 'paid', 'paid_by' => $by->id, 'paid_at' => now()]);
        });
    }

    /**
     * @throws DomainException
     */
    public function cancel(PayoutBatch $batch): void
    {
        if ($batch->status === 'paid') {
            throw new DomainException('Un lot payé ne peut pas être annulé.');
        }

        $batch->update(['status' => 'cancelled']);
    }

    private function notifyAccount(PayoutBatchItem $item): void
    {
        $user = $item->account_type === 'company'
            ? $item->company?->users()->first()
            : $item->driverProfile?->user;

        if ($user) {
            $this->notifications->sendComplianceNotice(
                $user,
                'Versement effectué',
                'Un virement de '.number_format((float) $item->total, 2, ',', ' ').' € vient d\'être effectué'
                    .' (LCP : '.number_format((float) $item->amount_lcp, 2, ',', ' ').' €, VTC : '.number_format((float) $item->amount_vtc, 2, ',', ' ').' €).'
            );
        }
    }
}
