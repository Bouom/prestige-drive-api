<?php

namespace App\Mail;

/**
 * Document compliance notice (expiry warning, automatic block, block lifted),
 * for both service lines.
 */
class ComplianceNoticeMail extends QueuedMail
{
    public function __construct(
        public string $title,
        public string $body,
        public string $firstName,
    ) {}

    public function build()
    {
        return $this->subject($this->title.' — LCP')
            ->view('emails.compliance-notice')
            ->with([
                'title' => $this->title,
                'body' => $this->body,
                'firstName' => $this->firstName,
                'phones' => config('lcp.company.phones', []),
            ]);
    }
}
