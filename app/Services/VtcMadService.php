<?php

namespace App\Services;

use App\Models\User;
use App\Models\VtcCategory;
use App\Models\VtcMadDriverRequest;
use App\Models\VtcMadRequest;
use App\Models\VtcProviderProfile;
use App\Models\VtcRide;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Mise à disposition (vtc_spec.md §4.6): request with stops → priced by an
 * admin → accepted by the client → a `vtc_rides` row of ride_type `mad`.
 *
 * MAD rides are shown to drivers but locked: a driver asks for one with its
 * reference and an admin assigns it.
 */
class VtcMadService
{
    private const TAX_RATE = 20.0;

    public function __construct(
        private PricingService $pricing,
        private NotificationService $notifications,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated request, `stops` included
     *
     * @throws DomainException
     */
    public function create(array $data, ?User $user): VtcMadRequest
    {
        $category = VtcCategory::active()->find($data['vtc_category_id']);
        if (! $category || ! $category->allows_mise_a_disposition) {
            throw new DomainException('Cette gamme n\'est pas proposée en mise à disposition.');
        }
        if ($data['passenger_count'] > $category->max_passengers) {
            throw new DomainException("La gamme {$category->name} accueille au plus {$category->max_passengers} passagers.");
        }

        $request = DB::transaction(function () use ($data, $user) {
            $request = VtcMadRequest::create([
                'reference' => VtcMadRequest::newReference(),
                'user_id' => $user?->id,
                'contact_name' => $data['contact_name'],
                'email' => strtolower(trim($data['email'])),
                'phone' => trim($data['phone']),
                'vtc_category_id' => $data['vtc_category_id'],
                'start_address' => $data['start_address'],
                'start_latitude' => $data['start_latitude'],
                'start_longitude' => $data['start_longitude'],
                'start_at' => $data['start_at'],
                'end_at' => $data['end_at'] ?? null,
                'passenger_count' => $data['passenger_count'],
                'details' => $data['details'] ?? null,
            ]);

            foreach (array_values($data['stops']) as $i => $stop) {
                $request->stops()->create([
                    'position' => $i + 1,
                    'address' => $stop['address'],
                    'latitude' => $stop['latitude'] ?? null,
                    'longitude' => $stop['longitude'] ?? null,
                    'purpose' => $stop['purpose'] ?? null,
                    'duration_minutes' => $stop['duration_minutes'] ?? null,
                    'departure_at' => $stop['departure_at'] ?? null,
                    'is_final' => $i === count($data['stops']) - 1,
                ]);
            }

            return $request;
        });

        $request->refresh();

        $this->notifications->notifyAdmin('vtc_mad_request', 'Demande de mise à disposition', [
            'Référence' => $request->reference,
            'Client' => "{$request->contact_name} — {$request->email} — {$request->phone}",
            'Gamme' => $request->category?->name,
            'Début' => $request->start_at->format('d/m/Y à H:i'),
            'Départ' => $request->start_address,
            'Étapes' => (string) $request->stops()->count(),
        ]);

        return $request;
    }

    /**
     * @throws DomainException
     */
    public function quote(VtcMadRequest $request, float $priceTtc, ?string $message, User $admin): void
    {
        if (! in_array($request->status, ['new', 'quoted'], true)) {
            throw new DomainException('Cette demande ne peut plus être chiffrée.');
        }

        $request->update([
            'status' => 'quoted',
            'quoted_price' => round($priceTtc, 2),
            'quote_message' => $message,
            'quoted_at' => now(),
            'quoted_by' => $admin->id,
            'quote_valid_until' => now()->addDays((int) config('lcp.vtc.mad_quote_valid_days', 7)),
        ]);

        $this->notifications->sendVtcMadNotice(
            $request,
            'Votre devis de mise à disposition',
            "Votre devis {$request->reference} s'élève à ".number_format($priceTtc, 2, ',', ' ').' € TTC'
                .($message ? ". {$message}" : '.')
                .' Il est valable jusqu\'au '.$request->quote_valid_until->format('d/m/Y').'.'
        );
    }

    public function decline(VtcMadRequest $request, string $reason): void
    {
        $request->update(['status' => 'declined', 'decline_reason' => $reason]);
        $this->notifications->sendVtcMadNotice($request, 'Votre demande de mise à disposition', "Nous ne pouvons pas donner suite à votre demande {$request->reference} : {$reason}");
    }

    /**
     * The client accepts the quote: the booking is created, then paid like
     * any VTC booking (card → checkout, cash → firm at once).
     *
     * @param  'card'|'cash'  $paymentChannel
     *
     * @throws DomainException
     */
    public function accept(VtcMadRequest $request, User $customer, string $paymentChannel): VtcRide
    {
        return DB::transaction(function () use ($request, $customer, $paymentChannel) {
            $request = VtcMadRequest::whereKey($request->id)->lockForUpdate()->with('stops')->firstOrFail();

            if ($request->user_id && $request->user_id !== $customer->id) {
                throw new DomainException('Cette demande appartient à un autre compte.');
            }
            if ($request->status !== 'quoted') {
                throw new DomainException('Ce devis n\'est pas (ou plus) disponible.');
            }
            if ($request->quote_valid_until?->isPast()) {
                throw new DomainException('Ce devis a expiré : contactez-nous pour le renouveler.');
            }
            if ($request->start_at->isPast()) {
                throw new DomainException('La date de début est passée.');
            }

            $final = $request->stops->firstWhere('is_final', true) ?? $request->stops->last();
            $price = (float) $request->quoted_price;
            $subtotal = round($price / (1 + self::TAX_RATE / 100), 2);
            ['fee' => $fee, 'earnings' => $earnings, 'rate' => $rate] = $this->pricing->commissionFor($price);
            $isCash = $paymentChannel === 'cash';

            $duration = $request->end_at
                ? (int) $request->start_at->diffInMinutes($request->end_at)
                : max(60, $request->totalDurationMinutes());

            $ride = VtcRide::create([
                'vtc_mad_request_id' => $request->id,
                'customer_id' => $customer->id,
                'company_id' => $customer->isCompany() ? $customer->companies()->value('companies.id') : null,
                'ride_type' => 'mad',
                'vtc_category_id' => $request->vtc_category_id,
                'pickup_address' => $request->start_address,
                'pickup_latitude' => $request->start_latitude,
                'pickup_longitude' => $request->start_longitude,
                'dropoff_address' => $final?->address ?? $request->start_address,
                'dropoff_latitude' => $final?->latitude ?? $request->start_latitude,
                'dropoff_longitude' => $final?->longitude ?? $request->start_longitude,
                'estimated_distance_km' => 0,
                'estimated_duration_min' => $duration,
                'scheduled_at' => $request->start_at,
                'passenger_count' => $request->passenger_count,
                'customer_notes' => $request->details,
                'fare' => $subtotal,
                'subtotal' => $subtotal,
                'taxes' => round($price - $subtotal, 2),
                'final_price' => $price,
                'platform_fee' => $fee,
                'driver_earnings' => $earnings,
                'pricing' => [
                    'source' => 'mise_a_disposition_quote',
                    'final_total' => $price,
                    'subtotal_after_discounts' => $subtotal,
                    'tax_rate' => self::TAX_RATE,
                    'platform_fee_rate' => $rate,
                    'minimum_fare' => $subtotal,
                ],
                'payment_channel' => $paymentChannel,
                'payment_status' => 'pending',
                'status' => $isCash ? 'awaiting_driver' : 'pending_payment',
                'confirmed_at' => $isCash ? now() : null,
                'terms_accepted_at' => now(),
            ]);

            $ride->statusHistory()->create([
                'to_status' => $ride->status,
                'changed_by' => $customer->id,
                'changed_by_type' => 'customer',
                'reason' => "Devis de mise à disposition {$request->reference} accepté",
            ]);

            $request->update(['status' => 'accepted', 'user_id' => $request->user_id ?? $customer->id]);

            if ($isCash) {
                DB::afterCommit(fn () => $this->notifications->sendVtcBookingConfirmed($ride->fresh()));
            }

            return $ride;
        });
    }

    /**
     * A driver asks for a locked mise à disposition by its reference.
     *
     * @throws DomainException
     */
    public function driverRequest(VtcRide $ride, VtcProviderProfile $provider, ?string $message): void
    {
        if ($ride->ride_type !== 'mad' || $ride->status !== 'awaiting_driver' || $ride->driver_id) {
            throw new DomainException('Cette mise à disposition n\'est plus disponible.');
        }

        $request = VtcMadDriverRequest::firstOrCreate(
            ['vtc_ride_id' => $ride->id, 'vtc_provider_profile_id' => $provider->id],
            ['message' => $message]
        );

        if ($request->wasRecentlyCreated) {
            $this->notifications->notifyAdmin('vtc_mad_driver_request', 'Un chauffeur demande une mise à disposition', [
                'Course' => $ride->booking_reference,
                'Demande' => $ride->madRequest?->reference ?? '—',
                'Chauffeur' => $provider->displayName().' — '.($provider->driverProfile?->user?->phone ?? ''),
                'Message' => $message ?: '—',
            ]);
        }
    }
}
