<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Models\Company;
use App\Models\DriverLedgerEntry;
use App\Models\DriverProfile;
use App\Models\Payment;
use App\Models\Ride;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The admin "Paiements" screens.
 *
 * LCP moves the money by hand — a virement, a prélèvement, or a refund
 * keyed into Stripe. These endpoints only work out the exact amounts and
 * list who is concerned; recording a movement once it is done goes through
 * the driver ledger (drivers) or the payment/refund records (clients).
 *
 * Six lists, matching the tiles:
 *   drivers  — to-pay, to-refund, to-debit, collected
 *   clients  — to-charge, to-refund
 */
class PaymentDashboardController extends BaseController
{
    /**
     * Cancelled ride statuses. There is no bare 'cancelled' value.
     */
    private const CANCELLED_STATUSES = [
        'cancelled_by_customer',
        'cancelled_by_driver',
        'cancelled_by_admin',
        'no_show',
    ];

    /**
     * Headline figures for the six tiles.
     *
     * @tags Admin - Payments
     *
     * @authenticated
     */
    public function summary(): JsonResponse
    {
        $accounts = $this->settlementAccounts();

        $toPay = $accounts->filter(fn (array $a) => $a['balance'] > 0);
        $toDebit = $accounts->filter(fn (array $a) => $a['balance'] < 0);

        $pendingRefunds = DriverLedgerEntry::where('type', 'driver_refund')
            ->where('status', 'pending');

        $collected = DriverLedgerEntry::confirmed()
            ->whereIn('type', ['cash_collected', 'cheque_collected']);

        $clientsToCharge = $this->clientsToChargeQuery();
        $clientRefunds = $this->refundablePayments();

        return $this->sendResponse([
            'drivers' => [
                'to_pay' => [
                    'count' => $toPay->count(),
                    'total' => round((float) $toPay->sum('balance'), 2),
                ],
                'to_refund' => [
                    'count' => (clone $pendingRefunds)->count(),
                    'total' => round((float) (clone $pendingRefunds)->sum('amount'), 2),
                ],
                'to_debit' => [
                    'count' => $toDebit->count(),
                    'total' => round(abs((float) $toDebit->sum('balance')), 2),
                ],
                'collected' => [
                    'count' => (clone $collected)->count(),
                    'total' => round(abs((float) (clone $collected)->sum('amount')), 2),
                ],
            ],
            'clients' => [
                'to_charge' => [
                    'count' => (clone $clientsToCharge)->count(),
                    'total' => round((float) (clone $clientsToCharge)->get()
                        ->sum(fn (Ride $r) => (float) $r->final_price - (float) $r->amount_paid), 2),
                ],
                'to_refund' => [
                    'count' => $clientRefunds->count(),
                    'total' => round((float) $clientRefunds->sum('refundable'), 2),
                ],
            ],
        ], 'Tableau de bord des paiements récupéré avec succès.');
    }

    /**
     * "Payer les chauffeurs" — LCP owes them their share.
     *
     * @tags Admin - Payments
     *
     * @authenticated
     */
    public function driversToPay(Request $request): JsonResponse
    {
        $accounts = $this->settlementAccounts()
            ->filter(fn (array $account) => $account['balance'] > 0)
            ->map(fn (array $account) => array_merge($account, [
                'amount_to_pay' => $account['balance'],
            ]))
            ->sortByDesc('amount_to_pay')
            ->values();

        return $this->sendResponse($accounts, 'Paiements à effectuer récupérés avec succès.');
    }

    /**
     * "Prélèvement des chauffeurs" — they owe LCP its commission, typically
     * because the client paid them in cash or by cheque.
     *
     * @tags Admin - Payments
     *
     * @authenticated
     */
    public function driversToDebit(Request $request): JsonResponse
    {
        $accounts = $this->settlementAccounts()
            ->filter(fn (array $account) => $account['balance'] < 0)
            ->map(fn (array $account) => array_merge($account, [
                'amount_to_debit' => round(abs($account['balance']), 2),
            ]))
            ->sortByDesc('amount_to_debit')
            ->values();

        return $this->sendResponse($accounts, 'Prélèvements à effectuer récupérés avec succès.');
    }

    /**
     * "Rembourser les chauffeurs" — refunds recorded as pending, waiting to
     * be executed by virement.
     *
     * @tags Admin - Payments
     *
     * @authenticated
     */
    public function driversToRefund(Request $request): JsonResponse
    {
        $entries = DriverLedgerEntry::with(['driverProfile.user', 'ride'])
            ->where('type', 'driver_refund')
            ->where('status', 'pending')
            ->orderBy('occurred_at')
            ->paginate($request->input('per_page', 25));

        $entries->getCollection()->transform(fn (DriverLedgerEntry $entry) => [
            'entry_id' => $entry->id,
            'driver_uuid' => $entry->driverProfile?->user->uuid,
            'driver_name' => $entry->driverProfile?->user->full_name,
            'iban' => $entry->driverProfile?->iban,
            'amount_to_refund' => round(abs((float) $entry->amount), 2),
            'booking_reference' => $entry->ride?->booking_reference,
            'notes' => $entry->notes,
            'recorded_at' => $entry->occurred_at?->toIso8601String(),
        ]);

        return $this->sendResponse($entries, 'Remboursements chauffeurs récupérés avec succès.');
    }

    /**
     * "Payé par le client aux chauffeurs" — fares collected in cash or by
     * cheque, with LCP's share on each.
     *
     * @tags Admin - Payments
     *
     * @authenticated
     */
    public function driversCollected(Request $request): JsonResponse
    {
        $entries = DriverLedgerEntry::with(['driverProfile.user', 'driverProfile.company', 'ride.customer'])
            ->confirmed()
            ->whereIn('type', ['cash_collected', 'cheque_collected'])
            ->when($request->filled('from'), fn ($q) => $q->where('occurred_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->where('occurred_at', '<=', $request->to))
            ->orderByDesc('occurred_at')
            ->paginate($request->input('per_page', 25));

        $entries->getCollection()->transform(fn (DriverLedgerEntry $entry) => [
            'entry_id' => $entry->id,
            'driver_uuid' => $entry->driverProfile?->user->uuid,
            'driver_name' => $entry->driverProfile?->user->full_name,

            // Who LCP recovers from: the company for a company_employed
            // driver, otherwise the driver himself.
            'settles_with' => $entry->driverProfile?->settlesWithCompany()
                ? ['type' => 'company', 'name' => $entry->driverProfile->company->legal_name]
                : ['type' => 'driver', 'name' => $entry->driverProfile?->user->full_name],

            'client_name' => $entry->ride?->customer?->full_name,
            'booking_reference' => $entry->ride?->booking_reference,
            'channel' => $entry->type === 'cheque_collected' ? 'cheque' : 'cash',
            'amount_collected' => round(abs((float) $entry->amount), 2),
            'platform_share' => round((float) ($entry->ride?->platform_fee ?? 0), 2),
            'reference' => $entry->external_reference,
            'collected_at' => $entry->occurred_at?->toIso8601String(),
        ]);

        return $this->sendResponse($entries, 'Encaissements chauffeurs récupérés avec succès.');
    }

    /**
     * "Prélever le client" — rides with a balance still due.
     *
     * @tags Admin - Payments
     *
     * @authenticated
     */
    public function clientsToCharge(Request $request): JsonResponse
    {
        $rides = $this->clientsToChargeQuery()
            ->with('customer')
            ->orderBy('scheduled_at')
            ->paginate($request->input('per_page', 25));

        $rides->getCollection()->transform(fn (Ride $ride) => [
            'ride_uuid' => $ride->uuid,
            'booking_reference' => $ride->booking_reference,
            'client_uuid' => $ride->customer?->uuid,
            'client_name' => $ride->customer?->full_name,
            'client_email' => $ride->customer?->email,
            'final_price' => round((float) $ride->final_price, 2),
            'amount_paid' => round((float) $ride->amount_paid, 2),
            'amount_to_charge' => round((float) $ride->final_price - (float) $ride->amount_paid, 2),
            'status' => $ride->status,
            'scheduled_at' => $ride->scheduled_at?->toIso8601String(),
        ]);

        return $this->sendResponse($rides, 'Prélèvements clients récupérés avec succès.');
    }

    /**
     * "Rembourser le client" — money LCP still holds on a cancelled ride.
     *
     * The refund itself is executed through POST /api/refunds, which calls
     * Stripe and records the result.
     *
     * @tags Admin - Payments
     *
     * @authenticated
     */
    public function clientsToRefund(Request $request): JsonResponse
    {
        $payments = $this->refundablePayments()
            ->map(fn (Payment $payment) => [
                'payment_uuid' => $payment->uuid,
                'client_uuid' => $payment->user?->uuid,
                'client_name' => $payment->user?->full_name,
                'client_email' => $payment->user?->email,
                'booking_reference' => $payment->payable instanceof Ride
                    ? $payment->payable->booking_reference
                    : null,
                'ride_status' => $payment->payable instanceof Ride
                    ? $payment->payable->status
                    : null,
                'amount_paid' => round((float) $payment->amount, 2),
                'already_refunded' => round((float) $payment->amount - (float) $payment->refundable, 2),
                'amount_to_refund' => round((float) $payment->refundable, 2),
                'paid_at' => $payment->captured_at?->toIso8601String(),
            ])
            ->values();

        return $this->sendResponse($payments, 'Remboursements clients récupérés avec succès.');
    }

    /**
     * Who LCP actually settles with, and for how much.
     *
     * Ledger entries stay attached to the driver who earned or collected
     * the money — that detail is what the admin screens show. But a driver
     * employed by a company is not paid or debited personally: his earnings
     * go to the company account and LCP recovers its share from the company.
     * So balances are rolled up per company, and independent drivers settle
     * for themselves.
     *
     * `has_payment_method` reports whether a card is on file for that
     * counterparty, since a prélèvement is only quick when one is.
     *
     * @return \Illuminate\Support\Collection
     */
    private function settlementAccounts()
    {
        // One grouped pass over the ledger: a balance and a ride count per
        // driver, tagged with the company he belongs to.
        $perDriver = DriverLedgerEntry::query()
            ->join('driver_profiles', 'driver_profiles.id', '=', 'driver_ledger_entries.driver_profile_id')
            ->where('driver_ledger_entries.status', 'confirmed')
            ->groupBy(
                'driver_ledger_entries.driver_profile_id',
                'driver_profiles.company_id',
                'driver_profiles.employment_type'
            )
            ->selectRaw(
                'driver_ledger_entries.driver_profile_id as driver_profile_id,
                 driver_profiles.company_id as company_id,
                 driver_profiles.employment_type as employment_type,
                 SUM(driver_ledger_entries.amount) as balance,
                 COUNT(DISTINCT driver_ledger_entries.ride_id) + COUNT(DISTINCT driver_ledger_entries.vtc_ride_id) as ride_count'
            )
            ->get()
            // Only a company_employed driver settles through his company;
            // see DriverProfile::settlesWithCompany().
            ->map(function ($row) {
                $row->settlement_company_id = $row->employment_type === 'company_employed'
                    ? $row->company_id
                    : null;

                return $row;
            });

        $drivers = DriverProfile::with('user.paymentMethods')
            ->whereIn('id', $perDriver->pluck('driver_profile_id'))
            ->get()
            ->keyBy('id');

        $companies = Company::with([
            'users' => fn ($q) => $q->wherePivot('role', 'admin')->with('paymentMethods'),
        ])->whereIn('id', $perDriver->pluck('settlement_company_id')->filter())->get()->keyBy('id');

        // Drivers who settle personally: independents, plus anyone whose
        // company is unknown.
        $independent = $perDriver
            ->whereNull('settlement_company_id')
            ->map(function ($row) use ($drivers) {
                $driver = $drivers[$row->driver_profile_id] ?? null;

                if (! $driver) {
                    return null;
                }

                return [
                    'type' => 'driver',
                    'uuid' => $driver->user->uuid,
                    'name' => $driver->user->full_name,
                    'email' => $driver->user->email,
                    'iban' => $driver->iban,
                    'balance' => round((float) $row->balance, 2),
                    'has_payment_method' => $driver->user->paymentMethods->isNotEmpty(),
                    'ride_count' => (int) $row->ride_count,
                    'drivers' => [],
                ];
            })
            ->filter()
            ->values();

        // A company settles for every driver it employs, but the amount is
        // always broken down per driver: LCP and the company both need to
        // see which driver and how many rides a balance came from before
        // moving money.
        $companyAccounts = $perDriver
            ->filter(fn ($row) => $row->settlement_company_id !== null)
            ->groupBy('settlement_company_id')
            ->map(function ($rows, $companyId) use ($drivers, $companies) {
                $company = $companies[$companyId] ?? null;

                if (! $company) {
                    return null;
                }

                $breakdown = $rows->map(function ($row) use ($drivers) {
                    $driver = $drivers[$row->driver_profile_id] ?? null;

                    return [
                        'uuid' => $driver?->user->uuid,
                        'name' => $driver?->user->full_name,
                        'balance' => round((float) $row->balance, 2),
                        'ride_count' => (int) $row->ride_count,
                    ];
                })->sortByDesc(fn ($d) => abs($d['balance']))->values();

                return [
                    'type' => 'company',
                    'uuid' => $company->uuid,
                    'name' => $company->legal_name,
                    'email' => $company->billing_email ?: $company->email,
                    'iban' => $company->iban,
                    'balance' => round((float) $rows->sum('balance'), 2),
                    'has_payment_method' => $company->users
                        ->contains(fn ($user) => $user->paymentMethods->isNotEmpty()),
                    'ride_count' => (int) $rows->sum('ride_count'),

                    // Which of the company's drivers the amount came from.
                    'drivers' => $breakdown->all(),
                ];
            })
            ->filter()
            ->values();

        return $independent->concat($companyAccounts)->values();
    }

    /**
     * Rides where the client still owes money.
     *
     * Card fares, plus any cash or cheque fare the driver has already
     * declared for less than the full amount: the driver can only declare
     * once, so the shortfall is charged to the client's card — Stripe
     * covers supplementary and unpaid amounts.
     *
     * A cash fare not yet collected is excluded: the driver is going to
     * collect it, LCP has nothing to charge.
     */
    private function clientsToChargeQuery()
    {
        return Ride::query()
            ->whereNotIn('status', self::CANCELLED_STATUSES)
            ->whereColumn('amount_paid', '<', 'final_price')
            ->where(function ($query) {
                $query->where('payment_channel', 'card')
                    ->orWhereNotNull('driver_collected_at');
            });
    }

    /**
     * Successful payments on cancelled rides that still hold money, with
     * the refundable balance worked out per payment.
     */
    private function refundablePayments()
    {
        return Payment::with(['user', 'payable'])
            ->where('status', 'succeeded')
            ->where('payable_type', Ride::class)
            ->whereHasMorph('payable', [Ride::class], function ($query) {
                $query->whereIn('status', self::CANCELLED_STATUSES);
            })
            ->withSum(['refunds as refunded_total' => fn ($q) => $q->where('status', 'succeeded')], 'amount')
            ->get()
            ->map(function (Payment $payment) {
                $payment->refundable = round(
                    (float) $payment->amount - (float) $payment->refunded_total,
                    2
                );

                return $payment;
            })
            ->filter(fn (Payment $payment) => $payment->refundable > 0);
    }
}
