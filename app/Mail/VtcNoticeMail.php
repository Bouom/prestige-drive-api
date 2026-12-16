<?php

namespace App\Mail;

/**
 * Short VTC account notice to a provider (document refused, account
 * activated, vehicle validated…).
 */
class VtcNoticeMail extends QueuedMail
{
    public function __construct(
        public string $title,
        public string $body,
        public string $firstName,
        public string $actionPath = '/mon-compte/vtc/prestataire',
        public string $actionLabel = 'Mon espace prestataire VTC',
    ) {}

    public function build()
    {
        return $this->subject($this->title.' — Service VTC')
            ->view('emails.vtc-notice')
            ->with([
                'title' => $this->title,
                'body' => $this->body,
                'firstName' => $this->firstName,
                'actionPath' => $this->actionPath,
                'actionLabel' => $this->actionLabel,
            ]);
    }
}
