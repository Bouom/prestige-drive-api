<?php

namespace App\Mail;

use App\Models\Ride;

/**
 * Tells the driver the client will settle this ride directly with him,
 * in cash or by cheque, so he knows to collect it and declare it.
 */
class RideDirectPaymentMail extends QueuedMail
{
    public $ride;

    public $channel;

    public function __construct(Ride $ride)
    {
        $this->ride = $ride;
        $this->channel = $ride->payment_channel;
    }

    public function build()
    {
        $label = $this->channel === 'cheque' ? 'par chèque' : 'en espèces';

        return $this->subject("Paiement {$label} à percevoir - LCP VTC")
            ->view('emails.ride-direct-payment')
            ->with([
                'ride' => $this->ride,
                'driver' => $this->ride->driver?->user,
                'passenger' => $this->ride->customer,
                'channel' => $this->channel,
                'channelLabel' => $label,
            ]);
    }
}
