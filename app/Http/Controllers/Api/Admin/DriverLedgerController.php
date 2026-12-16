<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Http\Requests\Admin\StoreDriverLedgerEntryRequest;
use App\Http\Resources\DriverLedgerEntryResource;
use App\Models\DriverLedgerEntry;
use App\Models\DriverProfile;
use App\Services\DriverLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Running account between LCP and each driver.
 *
 * The money itself moves outside the application (virement, prélèvement,
 * cash handed over). These endpoints give the admin the exact amounts to
 * key into Stripe or the bank, and record the movement once it is done.
 */
class DriverLedgerController extends BaseController
{
    public function __construct(
        private DriverLedgerService $driverLedgerService,
    ) {}

    /**
     * List drivers with their balance.
     *
     * Positive balance means LCP owes the driver, negative means the driver
     * owes LCP.
     *
     * @tags Admin - Driver Ledger
     *
     * @authenticated
     */
    public function index(Request $request): JsonResponse
    {
        $confirmed = fn ($query) => $query->where('status', 'confirmed');

        $query = DriverProfile::query()
            ->with(['user.paymentMethods', 'company'])
            ->withSum(['ledgerEntries as balance' => $confirmed], 'amount')
            ->withSum(['ledgerEntries as owed_to_driver' => fn ($q) => $confirmed($q)->where('amount', '>', 0)], 'amount')
            ->withSum(['ledgerEntries as owed_to_platform' => fn ($q) => $confirmed($q)->where('amount', '<', 0)], 'amount')
            ->withSum([
                'ledgerEntries as collected_direct' => fn ($q) => $confirmed($q)
                    ->whereIn('type', ['cash_collected', 'cheque_collected']),
            ], 'amount');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        // 'to_pay'   => LCP owes them (feeds "Payer les chauffeurs")
        // 'to_debit' => they owe LCP  (feeds "Prélèvement des chauffeurs")
        match ($request->input('filter')) {
            'to_pay' => $query->having('balance', '>', 0),
            'to_debit' => $query->having('balance', '<', 0),
            default => null,
        };

        $drivers = $query->paginate($request->input('per_page', 15));

        $drivers->getCollection()->transform(fn (DriverProfile $driver) => [
            'uuid' => $driver->user->uuid,
            'full_name' => $driver->user->full_name,
            'email' => $driver->user->email,
            'balance' => round((float) $driver->balance, 2),
            'owed_to_driver' => round((float) $driver->owed_to_driver, 2),
            'owed_to_platform' => round(abs((float) $driver->owed_to_platform), 2),
            'collected_direct' => round(abs((float) $driver->collected_direct), 2),

            // Whom the balance is actually settled with. A company_employed
            // driver is paid and debited through his company account; an
            // independent one settles personally even if affiliated to a
            // company.
            'settles_with' => $driver->settlementAccount(),

            // A prélèvement is only quick when a card is on file.
            'has_payment_method' => $driver->user->paymentMethods->isNotEmpty(),
        ]);

        return $this->sendResponse($drivers, 'Soldes chauffeurs récupérés avec succès.');
    }

    /**
     * Every ledger movement across every driver — paid or not, confirmed
     * or pending, everyone. "À régler" only ever shows what's outstanding
     * right now (a paid driver drops off "Payer les chauffeurs" the moment
     * his balance nets to zero); this is the full trail behind it, so
     * "did we already pay this driver last month" has an answer.
     *
     * @tags Admin - Driver Ledger
     *
     * @authenticated
     */
    public function transactions(Request $request): JsonResponse
    {
        $entries = DriverLedgerEntry::query()
            ->with(['driverProfile.user', 'driverProfile.company', 'ride', 'recordedBy'])
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('driver_uuid'), fn ($q) => $q->whereHas(
                'driverProfile.user',
                fn ($uq) => $uq->where('uuid', $request->driver_uuid)
            ))
            ->when($request->filled('from'), fn ($q) => $q->where('occurred_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->where('occurred_at', '<=', $request->to))
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = $request->search;
                $q->whereHas('driverProfile.user', function ($uq) use ($search) {
                    $uq->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('occurred_at')
            ->paginate($request->input('per_page', 25));

        return $this->sendResponse(
            DriverLedgerEntryResource::collection($entries)->response()->getData(true),
            'Transactions récupérées avec succès.'
        );
    }

    /**
     * Show one driver's ledger: balance plus the movements behind it.
     *
     * @tags Admin - Driver Ledger
     *
     * @authenticated
     */
    public function show(Request $request, string $uuid): JsonResponse
    {
        $driver = $this->resolveDriver($uuid);

        $serviceLine = in_array($request->service_line, ['lcp', 'vtc'], true) ? $request->service_line : null;

        $entries = $driver->ledgerEntries()
            ->with(['ride', 'recordedBy'])
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->when($serviceLine, fn ($q) => $q->where('service_line', $serviceLine))
            ->orderByDesc('occurred_at')
            ->paginate($request->input('per_page', 25));

        return $this->sendResponse([
            'driver' => [
                'uuid' => $driver->user->uuid,
                'full_name' => $driver->user->full_name,
                'email' => $driver->user->email,
                'iban' => $driver->iban,
            ],
            'settles_with' => $driver->settlementAccount(),
            'summary' => $this->driverLedgerService->summaryFor($driver, $serviceLine),
            'entries' => DriverLedgerEntryResource::collection($entries)->response()->getData(true),
        ], 'Compte chauffeur récupéré avec succès.');
    }

    /**
     * Record a movement executed outside the application.
     *
     * @tags Admin - Driver Ledger
     *
     * @authenticated
     */
    public function store(StoreDriverLedgerEntryRequest $request, string $uuid): JsonResponse
    {
        $driver = $this->resolveDriver($uuid);

        $entry = $this->driverLedgerService->recordManual(
            $driver,
            $request->type,
            (float) $request->amount,
            $request->user(),
            [
                'status' => $request->input('status', 'confirmed'),
                'external_reference' => $request->external_reference,
                'notes' => $request->notes,
                'occurred_at' => $request->input('occurred_at', now()),
            ]
        );

        \App\Services\AuditLogger::log(
            'payment.driver_ledger_entry',
            "Enregistrement d'un mouvement financier ({$request->type}) de ".number_format((float) $request->amount, 2, ',', ' ')." € pour le chauffeur {$driver->user->full_name}",
            $entry,
            tags: ['paiement', 'chauffeur', 'comptabilite']
        );

        return $this->sendResponse([
            'entry' => new DriverLedgerEntryResource($entry->load('recordedBy')),
            'summary' => $this->driverLedgerService->summaryFor($driver->fresh()),
        ], 'Mouvement enregistré avec succès.');
    }

    /**
     * Confirm a movement that was booked as pending, once the virement or
     * prélèvement has actually gone through. Only then does it count
     * towards the balance.
     *
     * @tags Admin - Driver Ledger
     *
     * @authenticated
     */
    public function confirm(Request $request, string $uuid, int $entryId): JsonResponse
    {
        $request->validate([
            'external_reference' => 'sometimes|nullable|string|max:255',
        ]);

        $driver = $this->resolveDriver($uuid);
        $entry = $driver->ledgerEntries()->findOrFail($entryId);

        if ($entry->status === 'confirmed') {
            return $this->sendError('Ce mouvement est déjà confirmé.', [], 422);
        }

        $entry->update([
            'status' => 'confirmed',
            'external_reference' => $request->input('external_reference', $entry->external_reference),
            'recorded_by' => $request->user()->id,
        ]);

        \App\Services\AuditLogger::log(
            'payment.driver_ledger_confirmed',
            "Confirmation du mouvement #{$entry->id} de ".number_format((float) $entry->amount, 2, ',', ' ')." € pour le chauffeur {$driver->user->full_name}",
            $entry,
            tags: ['paiement', 'chauffeur', 'confirmation']
        );

        return $this->sendResponse([
            'entry' => new DriverLedgerEntryResource($entry->fresh('recordedBy')),
            'summary' => $this->driverLedgerService->summaryFor($driver->fresh()),
        ], 'Mouvement confirmé avec succès.');
    }

    /**
     * Delete a manually recorded movement.
     *
     * Automatic entries are tied to a ride and cannot be removed here —
     * correct them with an `adjustment` instead, so the trail stays intact.
     *
     * @tags Admin - Driver Ledger
     *
     * @authenticated
     */
    public function destroy(string $uuid, int $entryId): JsonResponse
    {
        $driver = $this->resolveDriver($uuid);

        $entry = $driver->ledgerEntries()->findOrFail($entryId);

        if (! in_array($entry->type, DriverLedgerEntry::MANUAL_TYPES, true)) {
            return $this->sendError(
                'Ce mouvement est généré automatiquement et ne peut pas être supprimé. Enregistrez un ajustement.',
                [],
                422
            );
        }

        \App\Services\AuditLogger::log(
            'payment.driver_ledger_deleted',
            "Suppression du mouvement #{$entry->id} ({$entry->type}) de ".number_format((float) $entry->amount, 2, ',', ' ')." € pour le chauffeur {$driver->user->full_name}",
            null,
            tags: ['paiement', 'chauffeur', 'suppression']
        );

        $entry->delete();

        return $this->sendResponse(
            ['summary' => $this->driverLedgerService->summaryFor($driver->fresh())],
            'Mouvement supprimé avec succès.'
        );
    }

    /**
     * Drivers are addressed by their user UUID everywhere in the admin API.
     */
    private function resolveDriver(string $uuid): DriverProfile
    {
        return DriverProfile::whereHas('user', fn ($q) => $q->where('uuid', $uuid))
            ->with('user')
            ->firstOrFail();
    }
}
