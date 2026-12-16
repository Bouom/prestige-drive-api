<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Models\PayoutBatch;
use App\Services\AuditLogger;
use App\Services\PayoutBatchService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Bi-weekly payout batches, LCP + VTC (vtc_spec.md §7.5).
 */
class PayoutBatchController extends BaseController
{
    public function __construct(private PayoutBatchService $payouts) {}

    /**
     * @tags Admin - Versements
     *
     * @authenticated
     */
    public function index(): JsonResponse
    {
        return $this->sendResponse([
            'due' => $this->payouts->isDue(),
            'batches' => PayoutBatch::withCount('items')->latest('period_end')->limit(50)->get()->map(fn ($b) => $this->present($b)),
        ], 'Lots de versements.');
    }

    /**
     * @tags Admin - Versements
     *
     * @authenticated
     */
    public function show(string $uuid): JsonResponse
    {
        $batch = PayoutBatch::with('items')->where('uuid', $uuid)->firstOrFail();

        return $this->sendResponse($this->present($batch) + [
            'items' => $batch->items->map(fn ($i) => [
                'id' => $i->id,
                'account_type' => $i->account_type,
                'name' => $i->name,
                'iban' => $i->iban,
                'amount_lcp' => (float) $i->amount_lcp,
                'amount_vtc' => (float) $i->amount_vtc,
                'total' => (float) $i->total,
                'breakdown' => $i->breakdown,
                'status' => $i->status,
                'external_reference' => $i->external_reference,
            ])->values(),
        ], 'Lot de versements.');
    }

    /**
     * @tags Admin - Versements
     *
     * @authenticated
     */
    public function generate(Request $request): JsonResponse
    {
        try {
            $batch = $this->payouts->generate($request->user());
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        AuditLogger::log('payouts.generated', 'Lot de versements créé', $batch, tags: ['payouts']);

        return $this->show($batch->uuid);
    }

    /**
     * Accounting check before the virements.
     *
     * @tags Admin - Versements
     *
     * @authenticated
     */
    public function validateBatch(Request $request, string $uuid): JsonResponse
    {
        $batch = PayoutBatch::where('uuid', $uuid)->firstOrFail();

        try {
            $this->payouts->validate($batch, $request->user());
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        AuditLogger::log('payouts.validated', 'Lot de versements validé', $batch, tags: ['payouts']);

        return $this->show($uuid);
    }

    /**
     * Virements done: record them (optional bank reference per account).
     *
     * @tags Admin - Versements
     *
     * @authenticated
     */
    public function pay(Request $request, string $uuid): JsonResponse
    {
        $request->validate(['references' => 'sometimes|array', 'references.*' => 'nullable|string|max:255']);
        $batch = PayoutBatch::where('uuid', $uuid)->firstOrFail();

        try {
            $this->payouts->markPaid($batch, $request->user(), $request->input('references', []));
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        AuditLogger::log('payouts.paid', 'Lot de versements payé', $batch, tags: ['payouts']);

        return $this->show($uuid);
    }

    /**
     * @tags Admin - Versements
     *
     * @authenticated
     */
    public function cancel(string $uuid): JsonResponse
    {
        $batch = PayoutBatch::where('uuid', $uuid)->firstOrFail();

        try {
            $this->payouts->cancel($batch);
        } catch (DomainException $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }

        return $this->show($uuid);
    }

    private function present(PayoutBatch $b): array
    {
        return [
            'id' => $b->uuid,
            'period_start' => $b->period_start?->toDateString(),
            'period_end' => $b->period_end?->toDateString(),
            'status' => $b->status,
            'total_lcp' => (float) $b->total_lcp,
            'total_vtc' => (float) $b->total_vtc,
            'total' => (float) $b->total,
            'items_count' => $b->items_count ?? $b->items->count(),
            'validated_at' => $b->validated_at?->toIso8601String(),
            'paid_at' => $b->paid_at?->toIso8601String(),
        ];
    }
}
