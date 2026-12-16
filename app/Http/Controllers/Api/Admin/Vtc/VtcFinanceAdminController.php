<?php

namespace App\Http\Controllers\Api\Admin\Vtc;

use App\Http\Controllers\Api\BaseController;
use App\Models\VtcClientCharge;
use App\Models\VtcDriverClaim;
use App\Services\AuditLogger;
use App\Services\FileStorageService;
use App\Services\NotificationService;
use App\Services\VtcAccountingService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Drivers' claims and the amounts to take from clients' cards.
 */
class VtcFinanceAdminController extends BaseController
{
    public function __construct(
        private VtcAccountingService $accounting,
        private NotificationService $notifications,
    ) {}

    /**
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function claims(Request $request): JsonResponse
    {
        $files = app(FileStorageService::class);

        $claims = VtcDriverClaim::with(['ride.customer', 'provider.driverProfile.user', 'media', 'decider'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->orderByRaw("FIELD(status, 'submitted', 'accepted', 'rejected')")
            ->latest()
            ->limit(200)
            ->get()
            ->map(fn (VtcDriverClaim $c) => [
                'id' => $c->uuid,
                'type' => $c->type,
                'type_label' => VtcDriverClaim::TYPE_LABELS[$c->type],
                'description' => $c->description,
                'amount_claimed' => $c->amount_claimed !== null ? (float) $c->amount_claimed : null,
                'status' => $c->status,
                'amount_granted' => $c->amount_granted !== null ? (float) $c->amount_granted : null,
                'admin_response' => $c->admin_response,
                'driver' => $c->provider?->displayName(),
                'ride' => [
                    'id' => $c->ride?->uuid,
                    'booking_reference' => $c->ride?->booking_reference,
                    'scheduled_at' => $c->ride?->scheduled_at?->toIso8601String(),
                    'payment_channel' => $c->ride?->payment_channel,
                    'final_price' => (float) $c->ride?->final_price,
                    'customer' => $c->ride?->customer?->full_name,
                ],
                'photos' => $c->media->map(fn ($m) => $files->getFileUrl($m))->values(),
                'decided_by' => $c->decider?->full_name,
                'decided_at' => $c->decided_at?->toIso8601String(),
                'created_at' => $c->created_at?->toIso8601String(),
            ]);

        return $this->sendResponse($claims, 'Réclamations.');
    }

    /**
     * Accept (compensate the driver, optionally charge the client) or reject.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function decideClaim(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'decision' => 'required|in:accept,reject',
            'amount' => 'required_if:decision,accept|nullable|numeric|min:0|max:100000',
            'charge_client' => 'sometimes|boolean',
            'response' => 'required_if:decision,reject|nullable|string|max:2000',
        ]);

        $accept = $request->decision === 'accept';
        $amount = $accept ? (float) $request->amount : null;

        // Locked so two admins cannot decide (and pay) the same claim twice.
        $claim = DB::transaction(function () use ($request, $uuid, $accept, $amount) {
            $claim = VtcDriverClaim::with(['ride', 'provider.driverProfile.user'])->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            if ($claim->status !== 'submitted') {
                return null;
            }

            if ($accept) {
                $this->accounting->grantClaim($claim, $amount, $request->boolean('charge_client'));
            }

            $claim->update([
                'status' => $accept ? 'accepted' : 'rejected',
                'amount_granted' => $amount,
                'admin_response' => $request->response,
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
            ]);

            return $claim;
        });

        if (! $claim) {
            return $this->sendError('Cette réclamation a déjà été traitée.', [], 422);
        }

        AuditLogger::log('vtc.claim.'.($accept ? 'accepted' : 'rejected'), "Réclamation VTC {$claim->ride?->booking_reference}", $claim, tags: ['vtc', 'claims']);

        if ($user = $claim->provider?->driverProfile?->user) {
            $this->notifications->sendVtcProviderNotice(
                $user,
                $accept ? 'Réclamation acceptée' : 'Réclamation refusée',
                "Votre réclamation sur la course {$claim->ride?->booking_reference} est ".($accept
                    ? 'acceptée : '.number_format((float) $amount, 2, ',', ' ').' € seront ajoutés à votre prochain versement.'
                    : 'refusée'.($request->response ? ' : '.$request->response : '.'))
            );
        }

        return $this->sendResponse(null, $accept ? 'Réclamation acceptée.' : 'Réclamation refusée.');
    }

    /**
     * Fees and claims to take from clients.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function charges(Request $request): JsonResponse
    {
        $charges = VtcClientCharge::with(['ride', 'user.paymentMethods'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->orderByRaw("FIELD(status, 'pending', 'failed', 'charged', 'settled_manually', 'waived')")
            ->latest()
            ->limit(200)
            ->get()
            ->map(fn (VtcClientCharge $c) => [
                'id' => $c->uuid,
                'reason' => $c->reason,
                'reason_label' => VtcClientCharge::REASON_LABELS[$c->reason],
                'description' => $c->description,
                'amount' => (float) $c->amount,
                'status' => $c->status,
                'failure_message' => $c->failure_message,
                'client' => $c->user?->full_name,
                'client_email' => $c->user?->email,
                'has_card' => (bool) $c->user?->paymentMethods->isNotEmpty(),
                'ride_reference' => $c->ride?->booking_reference,
                'processed_at' => $c->processed_at?->toIso8601String(),
                'created_at' => $c->created_at?->toIso8601String(),
            ]);

        return $this->sendResponse($charges, 'Montants à prélever.');
    }

    /**
     * Charge the client's saved card now.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function charge(Request $request, string $uuid): JsonResponse
    {
        $charge = VtcClientCharge::with(['user', 'ride'])->where('uuid', $uuid)->firstOrFail();

        try {
            $charge = $this->accounting->charge($charge, $request->user());
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        AuditLogger::log('vtc.charge.'.$charge->status, "Prélèvement client {$charge->amount} € ({$charge->description})", $charge, tags: ['vtc', 'payments']);

        return $this->sendResponse(['status' => $charge->status], $charge->status === 'charged' ? 'Montant prélevé.' : 'Prélèvement en échec.');
    }

    /**
     * Close without a card charge: paid another way, or waived.
     *
     * @tags Admin - VTC
     *
     * @authenticated
     */
    public function settle(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['status' => 'required|in:settled_manually,waived']);
        $charge = VtcClientCharge::where('uuid', $uuid)->firstOrFail();

        if (! in_array($charge->status, ['pending', 'failed'], true)) {
            return $this->sendError('Ce montant a déjà été traité.', [], 422);
        }

        $charge->update(['status' => $request->status, 'processed_at' => now(), 'processed_by' => $request->user()->id]);
        AuditLogger::log('vtc.charge.'.$request->status, "Montant client {$charge->amount} € clos ({$request->status})", $charge, tags: ['vtc', 'payments']);

        return $this->sendResponse(['status' => $charge->status], 'Montant clôturé.');
    }
}
