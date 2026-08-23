<?php

namespace App\Mail;

use App\Models\Violation;

/**
 * Sent to the driver once an admin has checked a client's PV against the
 * ride and decided it concerns him.
 */
class ViolationForwardedMail extends QueuedMail
{
    public $violation;

    public function __construct(Violation $violation)
    {
        $this->violation = $violation;
    }

    public function build()
    {
        return $this->subject('PV reçu pour une de vos courses - LCP VTC')
            ->view('emails.violation-forwarded')
            ->with([
                'violation' => $this->violation,
                'ride' => $this->violation->ride,
                'driver' => $this->violation->driver?->user,
            ]);
    }
}
