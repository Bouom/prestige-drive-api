<?php

namespace App\Mail;

use App\Models\Ride;
use App\Models\User;

class RideAvailableMail extends QueuedMail
{
    public $ride;
    public $driver;
    public $customMessage;

    /**
     * Create a new message instance.
     */
    public function __construct(Ride $ride, User $driver, ?string $customMessage = null)
    {
        $this->ride = $ride;
        $this->driver = $driver;
        $this->customMessage = $customMessage;
    }

    /**
     * Build the message.
     */
    public function build()
    {
        $dateStr = $this->ride->scheduled_at ? $this->ride->scheduled_at->format('d/m/Y à H:i') : 'Immédiatement';

        return $this->subject("🚗 Nouvelle course disponible - Départ {$dateStr} - LCP VTC")
            ->view('emails.ride-available')
            ->with([
                'ride' => $this->ride,
                'driver' => $this->driver,
                'customMessage' => $this->customMessage,
            ]);
    }
}
