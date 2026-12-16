<?php

namespace App\Mail;

use App\Models\ContactMessage;

class ContactMessageMail extends QueuedMail
{
    public function __construct(
        public ContactMessage $contactMessage
    ) {}

    public function build()
    {
        return $this->subject("[LCP VTC Contact] {$this->contactMessage->subject}")
            ->replyTo($this->contactMessage->email, $this->contactMessage->name)
            ->view('emails.contact-message')
            ->with([
                'contact' => $this->contactMessage,
            ]);
    }
}
