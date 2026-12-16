<?php

namespace App\Services;

use App\Models\DriverLedgerEntry;
use App\Models\DriverProfile;
use App\Models\Ride;
use App\Models\User;
use App\Models\VtcRide;

/**
 * Keeps the running account between LCP and each driver.
 *
 * Callers always pass a positive magnitude; this service decides the sign,
 * so the convention lives in one place:
 *
 *   positive => LCP owes the driver
 *   negative => the driver owes LCP
 *
 * A ride paid online by the client gives the driver a positive `payout_due`.
 * A ride the client paid to the driver directly gives him the same positive
 * `payout_due` plus a negative `cash_collected` for the full fare, leaving
 * him negative by LCP's commission — the amount to recover from him.
 */
class DriverLedgerService
{
    /**
     * Sign applied to each entry type.
     *
     * @var array<string, int>
     */
    private const SIGNS = [
        'payout_due' => 1,
        'cash_collected' => -1,
        'cheque_collected' => -1,
        'payout_paid' => -1,
        'driver_refund' => 1,
        'driver_debit' => 1,
        'adjustment' => 1,
    ];

    /**
     * Record what a completed ride earns the driver.
     *
     * Uses the ride's stored `driver_earnings` rather than recomputing, so
     * the ledger always agrees with what was shown on the ride itself.
     */
    public function recordRideEarnings(Ride $ride): ?DriverLedgerEntry
    {
        if (! $ride->driver_id || ! $ride->driver_earnings) {
            return null;
        }

        return $this->recordForRide($ride, 'payout_due', (float) $ride->driver_earnings);
    }

    /**
     * Record a fare the client handed straight to the driver.
     *
     * @param  string  $channel  'cash' or 'cheque'
     */
    public function recordDirectCollection(Ride $ride, string $channel, float $amount): ?DriverLedgerEntry
    {
        if (! $ride->driver_id) {
            return null;
        }

        $type = $channel === 'cheque' ? 'cheque_collected' : 'cash_collected';

        return $this->recordForRide($ride, $type, $amount);
    }

    /**
     * Record that LCP settled a completed ride's earnings with the driver.
     */
    public function recordPayoutPaid(Ride $ride, ?User $admin = null, ?string $reference = null): ?DriverLedgerEntry
    {
        if (! $ride->driver_id || ! $ride->driver_earnings) {
            return null;
        }

        return $this->recordForRide($ride, 'payout_paid', (float) $ride->driver_earnings, [
            'recorded_by' => $admin?->id,
            'external_reference' => $reference,
        ]);
    }

    /**
     * Record a movement an admin executed outside the application
     * (virement, prélèvement, manual correction).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function recordManual(
        DriverProfile $driver,
        string $type,
        float $amount,
        ?User $admin = null,
        array $attributes = []
    ): DriverLedgerEntry {
        return DriverLedgerEntry::create(array_merge([
            'driver_profile_id' => $driver->id,
            'type' => $type,
            'amount' => $this->signed($type, $amount),
            'status' => 'confirmed',
            'recorded_by' => $admin?->id,
            'occurred_at' => now(),
        ], $attributes));
    }

    /**
     * Balance broken down for the admin screens.
     *
     * `collected_direct` is what the driver took straight from clients in
     * cash or by cheque — the figure Thierry wants next to the balance when
     * deciding what to recover from him.
     *
     * @return array{balance: float, owed_to_driver: float, owed_to_platform: float, collected_direct: float}
     */
    public function summaryFor(DriverProfile $driver, ?string $serviceLine = null): array
    {
        $entries = $driver->ledgerEntries()->confirmed()
            ->when($serviceLine, fn ($q) => $q->where('service_line', $serviceLine));

        $owedToDriver = round((float) (clone $entries)->owedToDriver()->sum('amount'), 2);
        $owedToPlatform = round(abs((float) (clone $entries)->owedToPlatform()->sum('amount')), 2);
        $collectedDirect = round(abs((float) (clone $entries)
            ->whereIn('type', ['cash_collected', 'cheque_collected'])
            ->sum('amount')), 2);

        return [
            'balance' => round($owedToDriver - $owedToPlatform, 2),
            'owed_to_driver' => $owedToDriver,
            'owed_to_platform' => $owedToPlatform,
            'collected_direct' => $collectedDirect,
        ];
    }

    /**
     * VTC ride entry, on the same account (decision Q9), tagged
     * service_line = vtc. Idempotent per (vtc_ride_id, type), like LCP rides.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function recordForVtcRide(VtcRide $ride, string $type, float $amount, array $attributes = []): ?DriverLedgerEntry
    {
        if (! $ride->driver_id || $amount <= 0) {
            return null;
        }

        return DriverLedgerEntry::firstOrCreate(
            ['vtc_ride_id' => $ride->id, 'type' => $type],
            array_merge([
                'driver_profile_id' => $ride->driver_id,
                'service_line' => 'vtc',
                'amount' => $this->signed($type, $amount),
                'currency' => 'EUR',
                'status' => 'confirmed',
                'occurred_at' => now(),
            ], $attributes)
        );
    }

    /**
     * Write a ride-bound entry, or return the existing one.
     *
     * The (ride_id, type) unique index makes this idempotent: replaying
     * complete() or mark-driver-paid cannot double the balance.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function recordForRide(Ride $ride, string $type, float $amount, array $attributes = []): DriverLedgerEntry
    {
        return DriverLedgerEntry::firstOrCreate(
            ['ride_id' => $ride->id, 'type' => $type],
            array_merge([
                'driver_profile_id' => $ride->driver_id,
                'amount' => $this->signed($type, $amount),
                'currency' => 'EUR',
                'status' => 'confirmed',
                'occurred_at' => now(),
            ], $attributes)
        );
    }

    /**
     * Apply the type's sign to a magnitude. `adjustment` keeps the sign it
     * was given so an admin can correct in either direction.
     */
    private function signed(string $type, float $amount): float
    {
        if ($type === 'adjustment') {
            return round($amount, 2);
        }

        return round(abs($amount) * (self::SIGNS[$type] ?? 1), 2);
    }
}
