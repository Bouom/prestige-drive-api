<?php

namespace App\Mail;

use App\Models\VtcRide;

/**
 * Every VTC ride email, one template with a section per kind:
 *
 *   booking_confirmed — client, once the booking is firm (cash booked / card paid)
 *   driver_details    — client, driver & vehicle (T-24 h or on assignment if later)
 *   client_details    — driver, client contact (same moment)
 *   assignment        — driver, ride details without client contact (on claim / assignment)
 *   reminder          — client or driver, T-12 h
 *   cancelled         — client
 */
class VtcRideMail extends QueuedMail
{
    private const SUBJECTS = [
        'booking_confirmed' => 'Votre réservation VTC est prise en compte',
        'driver_details' => 'Votre chauffeur VTC',
        'client_details' => 'Coordonnées du client — course VTC',
        'assignment' => 'Course VTC attribuée',
        'reminder' => 'Rappel — course VTC',
        'cancelled' => 'Annulation de votre course VTC',
    ];

    public function __construct(
        public VtcRide $ride,
        public string $kind,
        public string $recipient = 'client',
    ) {}

    public function build()
    {
        $this->ride->loadMissing(['customer', 'category', 'vehicleBrand', 'driver.user', 'vehicle.vehicleModel.vehicleBrand']);

        return $this->subject((self::SUBJECTS[$this->kind] ?? 'Course VTC').' — '.$this->ride->booking_reference)
            ->view('emails.vtc-ride')
            ->with([
                'ride' => $this->ride,
                'kind' => $this->kind,
                'recipient' => $this->recipient,
                'phones' => config('lcp.company.phones', []),
                'detailsHours' => (int) config('lcp.vtc.details_hours_before', 24),
            ]);
    }
}
