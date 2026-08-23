<?php

namespace App\Mail;

use App\Models\Company;

class CompanyRejectedMail extends QueuedMail
{
    public $company;

    public $reason;

    public function __construct(Company $company, string $reason)
    {
        $this->company = $company;
        $this->reason = $reason;
    }

    public function build()
    {
        return $this->subject('Votre demande de compte société - LCP VTC')
            ->view('emails.company-rejected')
            ->with([
                'company' => $this->company,
                'reason' => $this->reason,
            ]);
    }
}
