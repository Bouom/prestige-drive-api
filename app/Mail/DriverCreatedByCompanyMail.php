<?php

namespace App\Mail;

use App\Models\Company;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;

/**
 * Carries the driver's temporary password, so the queued payload is
 * encrypted at rest in the `jobs` table.
 */
class DriverCreatedByCompanyMail extends QueuedMail implements ShouldBeEncrypted
{
    public $driver;

    public $company;

    public $password;

    public function __construct(User $driver, Company $company, string $password)
    {
        $this->driver = $driver;
        $this->company = $company;
        $this->password = $password;
    }

    public function build()
    {
        return $this->subject('Votre compte chauffeur - Louer un Chauffeur Prestige')
            ->view('emails.driver-created-by-company')
            ->with([
                'driver' => $this->driver,
                'company' => $this->company,
                'password' => $this->password,
            ]);
    }
}
