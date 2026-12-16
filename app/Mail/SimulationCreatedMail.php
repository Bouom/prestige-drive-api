<?php

namespace App\Mail;

use App\Models\RideQuote;

class SimulationCreatedMail extends QueuedMail
{
    public $quote;

    public $pricing;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct(RideQuote $quote, array $pricing)
    {
        $this->quote = $quote;
        $this->pricing = $pricing;
    }

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        return $this->subject('Votre simulation de course - location de chauffeur sans vehicule')
            ->view('emails.simulation-created')
            ->with([
                'quote' => $this->quote,
                'pricing' => $this->pricing,
            ]);
    }
}
