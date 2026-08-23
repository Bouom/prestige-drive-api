<?php

namespace App\Mail;

use App\Models\Company;

class CompanyVerifiedMail extends QueuedMail
{
    public $company;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct(Company $company)
    {
        $this->company = $company;
    }

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        return $this->subject('Company Account Verified - LCP VTC')
            ->view('emails.company-verified')
            ->with([
                'company' => $this->company,
                'verifiedAt' => now(),
            ]);
    }
}
