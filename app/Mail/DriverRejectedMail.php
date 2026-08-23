<?php

namespace App\Mail;

use App\Models\User;

class DriverRejectedMail extends QueuedMail
{
    public $driver;

    public $reason;

    public function __construct(User $driver, string $reason)
    {
        $this->driver = $driver;
        $this->reason = $reason;
    }

    public function build()
    {
        return $this->subject('Votre demande de compte chauffeur - LCP VTC')
            ->view('emails.driver-rejected')
            ->with([
                'driver' => $this->driver,
                'reason' => $this->reason,
            ]);
    }
}
