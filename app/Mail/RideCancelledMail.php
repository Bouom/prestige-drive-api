<?php

namespace App\Mail;

use App\Models\Ride;

class RideCancelledMail extends QueuedMail
{
    public $ride;

    public $recipient; // 'passenger' or 'driver'

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct(Ride $ride, string $recipient = 'passenger')
    {
        $this->ride = $ride;
        $this->recipient = $recipient;
    }

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        $cancelledBy = match ($this->ride->status) {
            'cancelled_by_customer' => 'Vous-même',
            'cancelled_by_driver' => 'Le chauffeur',
            default => 'LCP VTC',
        };

        return $this->subject('Ride Cancelled - LCP VTC')
            ->view('emails.ride-cancelled')
            ->with([
                'ride' => $this->ride,
                'passenger' => $this->ride->customer,
                'driver' => $this->ride->driver?->user,
                'cancellationReason' => $this->ride->cancellation_reason,
                'cancelledBy' => $cancelledBy,
                'recipient' => $this->recipient,
            ]);
    }
}
