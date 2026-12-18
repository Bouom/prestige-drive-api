<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ContactRequest;
use App\Mail\ContactMessageMail;
use App\Models\ContactMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ContactController extends BaseController
{
    /**
     * Store a contact message and email it to the designated admin address.
     */
    public function send(ContactRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $contactMessage = ContactMessage::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'subject' => $validated['subject'],
            'message' => $validated['message'],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'status' => 'new',
        ]);

        $recipient = config('lcp.contact_email', env('CONTACT_RECIPIENT_EMAIL', 'cat1014_transp@yahoo.fr'));

        try {
            Mail::to($recipient)->queue(new ContactMessageMail($contactMessage));
        } catch (\Exception $e) {
            Log::error('Failed to send contact message email', [
                'contact_message_id' => $contactMessage->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->sendResponse(
            [
                'uuid' => $contactMessage->uuid,
                'name' => $contactMessage->name,
                'subject' => $contactMessage->subject,
                'created_at' => $contactMessage->created_at,
            ],
            'Votre message a été envoyé avec succès. Notre équipe vous répondra dans les plus brefs délais.'
        );
    }
}
