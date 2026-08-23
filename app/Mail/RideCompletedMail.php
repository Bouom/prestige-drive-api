<?php

namespace App\Mail;

use App\Models\Ride;

class RideCompletedMail extends QueuedMail
{
    public $ride;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct(Ride $ride)
    {
        $this->ride = $ride;
    }

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        return $this->subject('Ride Completed - Thank You! - LCP VTC')
            ->view('emails.ride-completed')
            ->with([
                'ride' => $this->ride,
                'passenger' => $this->ride->customer,
                'driver' => $this->ride->driver?->user,
                'duration' => $this->ride->actual_duration_min,
                'distance' => $this->ride->actual_distance_km,
                'finalPrice' => $this->ride->final_price,
            ]);
    }
}
