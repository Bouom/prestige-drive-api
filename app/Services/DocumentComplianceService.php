<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\DriverProfile;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VtcCompanyAssociate;
use App\Models\VtcProviderProfile;
use App\Models\VtcVehicleProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Document expiry across both service lines (vtc_spec.md §5.5, decision Q5).
 *
 *  - warns owners N days before a document expires (lcp.documents.expiry_warning_days);
 *  - marks expired documents;
 *  - in `enforce` mode, blocks the account or vehicle holding an expired
 *    required document — société documents block the société (and through
 *    it, its employed drivers), driver documents the driver, vehicle
 *    documents the vehicle — and lifts that automatic block by itself once
 *    a valid document is back. Admin blocks are never lifted here.
 *
 * Only an expiry date blocks. A required document that was never sent is
 * reported, not blocked: many LCP accounts predate the document checks.
 *
 * LCP keeps its own rule (document present and in date — LCP has no
 * per-document approval); VTC requires every document approved.
 */
class DocumentComplianceService
{
    public const LCP_DRIVER_TYPES = ['driving_license', 'vtc_card', 'id_card', 'criminal_record', 'insurance', 'bank_details'];

    public const LCP_COMPANY_TYPES = ['company_registration', 'company_insurance', 'company_bank_details'];

    public const LCP_VEHICLE_TYPES = ['vehicle_registration', 'technical_inspection', 'vehicle_insurance'];

    /** @var Collection<string, DocumentType>|null */
    private ?Collection $types = null;

    public function __construct(
        private VtcComplianceService $vtc,
        private VtcProviderService $vtcProviders,
        private NotificationService $notifications,
    ) {}

    public function mode(): string
    {
        $from = config('lcp.documents.enforce_from');
        if ($from && now()->greaterThanOrEqualTo(\Carbon\Carbon::parse($from)->startOfDay())) {
            return 'enforce';
        }

        return config('lcp.documents.enforcement') === 'enforce' ? 'enforce' : 'report';
    }

    public function isEnforcing(): bool
    {
        return $this->mode() === 'enforce';
    }

    /**
     * The daily run.
     *
     * @return array{alerts: int, expired: int, blocked: int, unblocked: int, mode: string}
     */
    public function run(): array
    {
        $stats = ['alerts' => $this->sendExpiryAlerts(), 'expired' => $this->markExpired(), 'blocked' => 0, 'unblocked' => 0];

        foreach ($this->subjects() as $subject) {
            $result = $this->evaluate($subject);
            if ($result === 'blocked') {
                $stats['blocked']++;
            } elseif ($result === 'unblocked') {
                $stats['unblocked']++;
            }
        }

        return $stats + ['mode' => $this->mode()];
    }

    /**
     * Block or unblock one account / vehicle according to its documents.
     *
     * @return 'blocked'|'unblocked'|null
     */
    public function evaluate(Model $subject): ?string
    {
        $expired = $this->expiredRequired($subject);
        $autoBlocked = $this->isBlocked($subject) && $subject->block_source === 'auto';

        if ($expired && ! $this->isBlocked($subject) && $this->isEnforcing()) {
            $this->block($subject, 'Document expiré : '.implode(', ', $expired));

            return 'blocked';
        }

        if ($autoBlocked && ! $expired && $this->canBeLifted($subject)) {
            $this->unblock($subject);

            return 'unblocked';
        }

        return null;
    }

    /**
     * Why an LCP driver or société cannot be approved, in `enforce` mode
     * only: a required document missing or expired. Empty = may be approved.
     *
     * @return string[]
     */
    public function lcpApprovalBlockers(Model $subject): array
    {
        if (! $this->isEnforcing()) {
            return [];
        }

        return collect($this->latestItems($subject, $this->requiredTypesFor($subject)))
            ->filter(fn ($i) => in_array($i['status'], ['missing', 'expired', 'rejected'], true))
            ->map(fn ($i) => $i['label'].' ('.['missing' => 'manquant', 'expired' => 'expiré', 'rejected' => 'refusé'][$i['status']].')')
            ->values()->all();
    }

    /**
     * Non-compliant accounts for the admin "Conformité" page.
     *
     * @return array<int, array<string, mixed>>
     */
    public function report(): array
    {
        $warningDays = (int) config('lcp.documents.expiry_warning_days', 60);
        $rows = [];

        foreach ($this->subjects() as $subject) {
            $types = $this->requiredTypesFor($subject);
            $items = $this->latestItems($subject, $types);

            $expired = [];
            $expiring = [];
            $missing = [];
            foreach ($items as $item) {
                if ($item['status'] === 'expired') {
                    $expired[] = $item['label'];
                } elseif ($item['status'] === 'missing') {
                    $missing[] = $item['label'];
                } elseif ($item['expires_at'] && $item['expires_at']->lte(now()->addDays($warningDays))) {
                    $expiring[] = $item['label'].' ('.$item['expires_at']->format('d/m/Y').')';
                }
            }

            if (! $expired && ! $expiring && ! $missing && ! $this->isBlocked($subject)) {
                continue;
            }

            $rows[] = [
                'kind' => $this->kind($subject),
                'id' => $subject->uuid ?? (string) $subject->getKey(),
                'name' => $this->label($subject),
                'blocked' => $this->isBlocked($subject),
                'block_source' => $subject->block_source,
                'block_reason' => $subject->block_reason,
                'expired' => $expired,
                'expiring' => $expiring,
                'missing' => $missing,
            ];
        }

        return $rows;
    }

    // ---------------------------------------------------------------- Steps

    private function sendExpiryAlerts(): int
    {
        $days = (int) config('lcp.documents.expiry_warning_days', 60);
        $count = 0;

        $this->latestDocumentsQuery()
            ->whereNotNull('expires_at')
            ->whereBetween('expires_at', [now()->toDateString(), now()->addDays($days)->toDateString()])
            ->whereNull('expiry_notification_sent_at')
            ->whereIn('status', ['pending', 'approved'])
            ->with(['documentType', 'documentable'])
            ->lazyById()
            ->each(function (Document $document) use (&$count) {
                $document->update(['expiry_notification_sent_at' => now()]);

                $owner = $document->documentable;
                $user = $owner ? $this->userFor($owner) : null;
                if (! $user) {
                    return;
                }

                $label = $document->documentType?->display_name ?? 'Document';
                $this->notifications->sendComplianceNotice(
                    $user,
                    'Document bientôt expiré',
                    "Votre document « {$label} »".($owner ? ' ('.$this->label($owner).')' : '')
                        .' expire le '.$document->expires_at->format('d/m/Y').'. Merci d\'envoyer le nouveau document avant cette date, sans quoi le compte ou le véhicule concerné sera bloqué automatiquement.'
                );
                $count++;
            });

        return $count;
    }

    private function markExpired(): int
    {
        return Document::whereNotNull('expires_at')
            ->where('expires_at', '<', now()->toDateString())
            ->where('status', '!=', 'expired')
            ->update(['status' => 'expired']);
    }

    /**
     * Everything that can be blocked: accounts and vehicles in service, plus
     * those blocked automatically (to be lifted when documents are back).
     *
     * @return iterable<Model>
     */
    private function subjects(): iterable
    {
        $auto = fn ($q) => $q->whereNotNull('blocked_at')->where('block_source', 'auto');

        yield from DriverProfile::with(['user', 'company'])
            ->where(fn ($q) => $q->where('is_verified', true)->orWhere($auto))->lazyById();

        yield from Company::where(fn ($q) => $q->where('is_verified', true)->orWhere($auto))->lazyById();

        // LCP vehicles: only those with documents on file are checked.
        yield from Vehicle::whereHas('documents')->lazyById();

        yield from VtcProviderProfile::with(['driverProfile.user', 'company', 'associates'])
            ->where(fn ($q) => $q->where('status', 'active')->orWhere(fn ($b) => $b->where('status', 'blocked')->where('block_source', 'auto')))
            ->lazyById();

        yield from VtcVehicleProfile::with(['vehicle', 'provider'])
            ->where(fn ($q) => $q->where('status', 'validated')->orWhere(fn ($b) => $b->where('status', 'blocked')->where('block_source', 'auto')))
            ->lazyById();
    }

    // -------------------------------------------------------------- Helpers

    /** @return string[] labels of required documents whose latest version is expired */
    private function expiredRequired(Model $subject): array
    {
        if ($subject instanceof VtcProviderProfile) {
            return collect($this->vtc->providerChecklist($subject))
                ->flatMap(fn ($section) => collect($section['items'])
                    ->filter(fn ($i) => $i['required'] && $i['status'] === 'expired')
                    ->map(fn ($i) => $section['title'].' — '.$i['label']))
                ->values()->all();
        }

        if ($subject instanceof VtcVehicleProfile) {
            return collect($this->vtc->vehicleChecklist($subject))
                ->filter(fn ($i) => $i['required'] && $i['status'] === 'expired')
                ->pluck('label')->values()->all();
        }

        return collect($this->latestItems($subject, $this->requiredTypesFor($subject)))
            ->where('status', 'expired')->pluck('label')->values()->all();
    }

    /**
     * VTC lifts its automatic block only when everything is approved again;
     * LCP as soon as nothing required is expired.
     */
    private function canBeLifted(Model $subject): bool
    {
        return match (true) {
            $subject instanceof VtcProviderProfile => $this->vtc->providerBlockers($subject) === [],
            $subject instanceof VtcVehicleProfile => $this->vtc->vehicleBlockers($subject) === [],
            default => true,
        };
    }

    /** @return string[] */
    private function requiredTypesFor(Model $subject): array
    {
        $names = match (true) {
            $subject instanceof DriverProfile => self::LCP_DRIVER_TYPES,
            $subject instanceof Company => self::LCP_COMPANY_TYPES,
            $subject instanceof Vehicle => self::LCP_VEHICLE_TYPES,
            $subject instanceof VtcProviderProfile, $subject instanceof VtcVehicleProfile => [],
            default => [],
        };

        return $this->types()->only($names)->filter(fn ($t) => $t->is_required)->keys()->all();
    }

    /**
     * Latest document of each type for an owner, with its LCP status.
     *
     * @return array<int, array{type: string, label: string, status: string, expires_at: ?\Carbon\Carbon}>
     */
    private function latestItems(Model $owner, array $typeNames): array
    {
        if ($owner instanceof VtcProviderProfile || $owner instanceof VtcVehicleProfile) {
            $items = $owner instanceof VtcProviderProfile
                ? collect($this->vtc->providerChecklist($owner))->flatMap(fn ($s) => $s['items'])
                : collect($this->vtc->vehicleChecklist($owner));

            return $items->filter(fn ($i) => $i['required'])->map(fn ($i) => [
                'type' => $i['type'],
                'label' => $i['label'],
                'status' => $i['status'],
                'expires_at' => $i['document']['expires_at'] ?? null ? \Carbon\Carbon::parse($i['document']['expires_at']) : null,
            ])->values()->all();
        }

        $latest = Document::where('documentable_type', $owner::class)
            ->where('documentable_id', $owner->getKey())
            ->whereHas('documentType', fn ($q) => $q->whereIn('name', $typeNames))
            ->with('documentType')
            ->orderByDesc('id')
            ->get()
            ->unique(fn ($d) => $d->documentType->name)
            ->keyBy(fn ($d) => $d->documentType->name);

        return collect($typeNames)->map(function ($name) use ($latest) {
            $document = $latest->get($name);
            $expired = $document?->expires_at && $document->expires_at->endOfDay()->isPast();

            return [
                'type' => $name,
                'label' => $this->types()->get($name)?->display_name ?? $name,
                'status' => match (true) {
                    ! $document => 'missing',
                    $expired => 'expired',
                    $document->status === 'rejected' => 'rejected',
                    default => 'valid',
                },
                'expires_at' => $document?->expires_at,
            ];
        })->all();
    }

    private function isBlocked(Model $subject): bool
    {
        return $subject instanceof VtcProviderProfile || $subject instanceof VtcVehicleProfile
            ? $subject->status === 'blocked'
            : $subject->blocked_at !== null;
    }

    private function block(Model $subject, string $reason): void
    {
        DB::transaction(function () use ($subject, $reason) {
            $fields = ['blocked_at' => now(), 'block_reason' => $reason, 'block_source' => 'auto'];
            if ($subject instanceof VtcProviderProfile || $subject instanceof VtcVehicleProfile) {
                $fields['status'] = 'blocked';
            }
            $subject->update($fields);
        });

        AuditLogger::log('compliance.blocked', 'Blocage automatique : '.$this->label($subject).' — '.$reason, $subject, tags: ['compliance']);

        $user = $this->userFor($subject);
        if ($user) {
            $this->notifications->sendComplianceNotice($user, 'Blocage automatique', $this->label($subject).' est bloqué(e) : '.$reason.'. Envoyez un document valide pour lever le blocage.');
        }
        $this->notifications->notifyAdmin('compliance_blocked', 'Blocage automatique (document expiré)', [
            'Concerné' => $this->label($subject),
            'Motif' => $reason,
        ]);
    }

    private function unblock(Model $subject): void
    {
        $fields = ['blocked_at' => null, 'block_reason' => null, 'block_source' => null];
        if ($subject instanceof VtcProviderProfile) {
            $fields['status'] = 'active';
        } elseif ($subject instanceof VtcVehicleProfile) {
            $fields['status'] = 'validated';
        }
        $subject->update($fields);

        AuditLogger::log('compliance.unblocked', 'Déblocage automatique : '.$this->label($subject), $subject, tags: ['compliance']);

        $user = $this->userFor($subject);
        if ($user) {
            $this->notifications->sendComplianceNotice($user, 'Blocage levé', $this->label($subject).' est de nouveau actif : vos documents sont à jour.');
        }
    }

    private function kind(Model $subject): string
    {
        return match (true) {
            $subject instanceof DriverProfile => 'lcp_driver',
            $subject instanceof Company => 'lcp_company',
            $subject instanceof Vehicle => 'lcp_vehicle',
            $subject instanceof VtcProviderProfile => 'vtc_provider',
            $subject instanceof VtcVehicleProfile => 'vtc_vehicle',
            default => 'other',
        };
    }

    public function label(Model $subject): string
    {
        return match (true) {
            $subject instanceof DriverProfile => 'Chauffeur '.($subject->user?->full_name ?? '#'.$subject->id),
            $subject instanceof Company => 'Société '.$subject->legal_name,
            $subject instanceof Vehicle => 'Véhicule '.$subject->license_plate,
            $subject instanceof VtcProviderProfile => 'Prestataire VTC '.$subject->displayName(),
            $subject instanceof VtcVehicleProfile => 'Véhicule VTC '.$subject->vehicle?->license_plate,
            $subject instanceof VtcCompanyAssociate => $subject->fullName(),
            default => class_basename($subject).' #'.$subject->getKey(),
        };
    }

    private function userFor(Model $owner): ?User
    {
        return match (true) {
            $owner instanceof DriverProfile => $owner->user,
            $owner instanceof Company => $owner->users()->first(),
            $owner instanceof Vehicle => $owner->company_id
                ? $owner->company?->users()->first()
                : DriverProfile::find($owner->current_driver_id)?->user,
            $owner instanceof VtcProviderProfile => $this->vtcProviders->accountHolder($owner),
            $owner instanceof VtcVehicleProfile, $owner instanceof VtcCompanyAssociate => $owner->provider
                ? $this->vtcProviders->accountHolder($owner->provider)
                : null,
            default => null,
        };
    }

    /** Only the most recent upload of each type, per owner. */
    private function latestDocumentsQuery()
    {
        return Document::query()->whereNotExists(function ($q) {
            $q->from('documents as newer')
                ->whereColumn('newer.documentable_type', 'documents.documentable_type')
                ->whereColumn('newer.documentable_id', 'documents.documentable_id')
                ->whereColumn('newer.document_type_id', 'documents.document_type_id')
                ->whereColumn('newer.id', '>', 'documents.id')
                ->whereNull('newer.deleted_at');
        });
    }

    /** @return Collection<string, DocumentType> */
    private function types(): Collection
    {
        // Base collection: Eloquent\Collection::only() filters by primary key, not by name.
        return $this->types ??= DocumentType::all()->keyBy('name')->toBase();
    }
}
