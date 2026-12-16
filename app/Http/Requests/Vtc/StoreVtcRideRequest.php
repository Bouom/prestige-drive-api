<?php

namespace App\Http\Requests\Vtc;

use Illuminate\Foundation\Http\FormRequest;

/**
 * No price fields: the booking price is re-derived from the simulation.
 */
class StoreVtcRideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'quote_id' => ['required', 'string', 'exists:vtc_quotes,uuid'],
            'payment_channel' => ['required', 'in:card,cash'],
            'accept_terms' => ['accepted'],
            'accepts_marketing' => ['sometimes', 'boolean'],
            'customer_notes' => ['nullable', 'string', 'max:1000'],

            // Postal address, required by the controller only when the
            // account has none yet (VTC booking needs it; LCP signup does not).
            'address' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'city' => ['nullable', 'string', 'max:100'],
            'country' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'quote_id.required' => 'La simulation est introuvable.',
            'quote_id.exists' => 'La simulation est introuvable.',
            'payment_channel.required' => 'Choisissez un mode de paiement.',
            'payment_channel.in' => 'Mode de paiement invalide.',
            'accept_terms.accepted' => 'Vous devez accepter les conditions générales.',
        ];
    }
}
