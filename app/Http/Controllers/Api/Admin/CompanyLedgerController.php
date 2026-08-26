<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\DriverLedgerEntryResource;
use App\Models\Company;
use App\Models\DriverLedgerEntry;
use App\Models\DriverProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Running account between LCP and each société — the same idea as
 * "Comptes chauffeurs", one level up.
 *
 * A société never settles for itself as a person: it settles for every
 * company_employed driver it has (DriverProfile::settlesWithCompany()).
 * An independent driver merely affiliated to a company keeps settling
 * personally, so his entries never appear here. The money still moves
 * outside the application (virement, prélèvement) — recording it goes
 * through the driver ledger endpoints, on the driver whose entry it is.
 */
class CompanyLedgerController extends BaseController
{
    /**
     * List companies with their settlement balance.
     *
     * Field names deliberately match DriverBalanceRow (owed_to_driver /
     * owed_to_platform) so the frontend can reuse the same ledger
     * components built for "Comptes chauffeurs" — a société's account
     * works exactly the same way, just aggregated over several drivers.
     *
     * @tags Admin - Company Ledger
     *
     * @authenticated
     */
    public function index(Request $request): JsonResponse
    {
        $confirmed = fn ($query) => $query->where('status', 'confirmed');

        $query = Company::query()
            ->with(['users' => fn ($q) => $q->wherePivot('role', 'admin')->with('paymentMethods')])
            ->withSum(['ledgerEntries as balance' => $confirmed], 'amount')
            ->withSum(['ledgerEntries as owed_to_driver' => fn ($q) => $confirmed($q)->where('amount', '>', 0)], 'amount')
            ->withSum(['ledgerEntries as owed_to_platform' => fn ($q) => $confirmed($q)->where('amount', '<', 0)], 'amount')
            ->withSum([
                'ledgerEntries as collected_direct' => fn ($q) => $confirmed($q)
                    ->whereIn('type', ['cash_collected', 'cheque_collected']),
            ], 'amount')
            ->withCount(['driverProfiles as employed_drivers_count' => fn ($q) => $q->where('employment_type', 'company_employed')]);

        if ($request->filled('search')) {
            $query->where('legal_name', 'like', '%'.$request->search.'%');
        }

        // 'to_pay'   => LCP owes the company
        // 'to_debit' => the company owes LCP
        match ($request->input('filter')) {
            'to_pay' => $query->having('balance', '>', 0),
            'to_debit' => $query->having('balance', '<', 0),
            default => null,
        };

        $companies = $query->paginate($request->input('per_page', 15));

        $companies->getCollection()->transform(fn (Company $company) => [
            'uuid' => $company->uuid,
            'legal_name' => $company->legal_name,
            'email' => $company->billing_email ?: $company->email,
            'iban' => $company->iban,
            'is_verified' => $company->is_verified,
            'total_drivers' => $company->total_drivers,
            'employed_drivers_count' => (int) $company->employed_drivers_count,
            'balance' => round((float) $company->balance, 2),
            'owed_to_driver' => round((float) $company->owed_to_driver, 2),
            'owed_to_platform' => round(abs((float) $company->owed_to_platform), 2),
            'collected_direct' => round(abs((float) $company->collected_direct), 2),
            'has_payment_method' => $company->users->contains(fn ($user) => $user->paymentMethods->isNotEmpty()),
        ]);

        return $this->sendResponse($companies, 'Comptes sociétés récupérés avec succès.');
    }

    /**
     * Show one company's ledger: balance, its per-driver breakdown, and
     * the movements behind it (only from company_employed drivers).
     *
     * @tags Admin - Company Ledger
     *
     * @authenticated
     */
    public function show(Request $request, string $uuid): JsonResponse
    {
        $company = Company::where('uuid', $uuid)->firstOrFail();

        // A fresh query builder per call — ledgerEntries() builds one from
        // scratch each time, nothing here is shared/mutated between calls.
        $confirmedEntries = fn () => $company->ledgerEntries()->where('status', 'confirmed');

        $summary = [
            'balance' => round((float) $confirmedEntries()->sum('amount'), 2),
            'owed_to_driver' => round((float) $confirmedEntries()->where('amount', '>', 0)->sum('amount'), 2),
            'owed_to_platform' => round(abs((float) $confirmedEntries()->where('amount', '<', 0)->sum('amount')), 2),
            'collected_direct' => round(abs((float) $confirmedEntries()
                ->whereIn('type', ['cash_collected', 'cheque_collected'])->sum('amount')), 2),
        ];

        // Which of the company's drivers the balance actually came from —
        // a lump sum means nothing to either LCP or the company without it.
        $perDriver = DriverLedgerEntry::query()
            ->join('driver_profiles', 'driver_profiles.id', '=', 'driver_ledger_entries.driver_profile_id')
            ->where('driver_profiles.company_id', $company->id)
            ->where('driver_profiles.employment_type', 'company_employed')
            ->where('driver_ledger_entries.status', 'confirmed')
            ->groupBy('driver_ledger_entries.driver_profile_id')
            ->selectRaw(
                'driver_ledger_entries.driver_profile_id as driver_profile_id,
                 SUM(driver_ledger_entries.amount) as balance,
                 COUNT(DISTINCT driver_ledger_entries.ride_id) as ride_count'
            )
            ->get();

        $drivers = DriverProfile::with('user')
            ->whereIn('id', $perDriver->pluck('driver_profile_id'))
            ->get()
            ->keyBy('id');

        $breakdown = $perDriver
            ->map(function ($row) use ($drivers) {
                $driver = $drivers[$row->driver_profile_id] ?? null;

                return [
                    'uuid' => $driver?->user->uuid,
                    'name' => $driver?->user->full_name,
                    'balance' => round((float) $row->balance, 2),
                    'ride_count' => (int) $row->ride_count,
                ];
            })
            ->sortByDesc(fn ($d) => abs($d['balance']))
            ->values();

        $entries = $company->ledgerEntries()
            ->with(['driverProfile.user', 'ride', 'recordedBy'])
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->orderByDesc('occurred_at')
            ->paginate($request->input('per_page', 25));

        return $this->sendResponse([
            'company' => [
                'uuid' => $company->uuid,
                'legal_name' => $company->legal_name,
                'email' => $company->billing_email ?: $company->email,
                'iban' => $company->iban,
                'is_verified' => $company->is_verified,
                'total_drivers' => $company->total_drivers,
            ],
            'summary' => $summary,
            'drivers' => $breakdown->all(),
            'entries' => DriverLedgerEntryResource::collection($entries)->response()->getData(true),
        ], 'Compte société récupéré avec succès.');
    }
}
