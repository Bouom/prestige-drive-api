<?php

namespace App\Mail;

use App\Models\Ride;

class RideAssignedMail extends QueuedMail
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
        $subject = $this->recipient === 'driver'
            ? 'New Ride Assignment - LCP VTC'
            : 'Driver Assigned to Your Ride - LCP VTC';

        return $this->subject($subject)
            ->view('emails.ride-assigned')
            ->with([
                'ride' => $this->ride,
                'passenger' => $this->ride->customer,
                'driver' => $this->ride->driver?->user,
                'vehicle' => $this->ride->vehicle,
                'recipient' => $this->recipient,
            ]);
    }
}
