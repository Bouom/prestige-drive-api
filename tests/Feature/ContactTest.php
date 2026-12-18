<?php

namespace Tests\Feature;

use App\Mail\ContactMessageMail;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ContactTest extends TestCase
{
    public function test_can_send_contact_message_successfully(): void
    {
        Mail::fake();

        $payload = [
            'name' => 'Jean Dupont',
            'email' => 'jean.dupont@example.com',
            'phone' => '+33612345678',
            'subject' => 'Demande de devis longue distance',
            'message' => 'Bonjour, j\'aimerais connaître vos disponibilités pour un trajet Paris - Nice le week-end prochain.',
        ];

        $response = $this->postJson('/api/contact', $payload);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ])
            ->assertJsonStructure([
                'success',
                'data' => [
                    'uuid',
                    'name',
                    'subject',
                    'created_at',
                ],
                'message',
            ]);

        $this->assertDatabaseHas('contact_messages', [
            'name' => 'Jean Dupont',
            'email' => 'jean.dupont@example.com',
            'subject' => 'Demande de devis longue distance',
        ]);

        Mail::assertQueued(ContactMessageMail::class, function ($mail) {
            return $mail->hasTo('cat1014_transp@yahoo.fr') &&
                $mail->contactMessage->email === 'jean.dupont@example.com';
        });
    }

    public function test_contact_form_validation(): void
    {
        $response = $this->postJson('/api/contact', [
            'name' => '',
            'email' => 'not-an-email',
            'subject' => '',
            'message' => 'short',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'email', 'subject', 'message']);
    }
}
