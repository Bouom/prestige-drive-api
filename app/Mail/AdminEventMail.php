<?php

namespace App\Mail;

class AdminEventMail extends QueuedMail
{
    /**
     * @param  array<string, string>  $details  Ordered label => value pairs shown in the email.
     */
    public function __construct(
        public string $eventType,
        public string $title,
        public array $details = [],
        public ?string $actionUrl = null,
    ) {}

    public function build()
    {
        return $this->subject("[LCP VTC Admin] {$this->title}")
            ->view('emails.admin-event')
            ->with([
                'eventType' => $this->eventType,
                'title' => $this->title,
                'details' => $this->details,
                'actionUrl' => $this->actionUrl,
            ]);
    }
}
