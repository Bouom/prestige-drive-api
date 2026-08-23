<?php

namespace App\Http\Requests\Ride;

use Illuminate\Foundation\Http\FormRequest;

class SetPaymentChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The controller authorises against the ride policy.
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'payment_channel' => ['required', 'in:card,cash,cheque'],
        ];
    }

    public function messages(): array
    {
        return [
            'payment_channel.required' => 'Le mode de paiement est requis.',
            'payment_channel.in' => 'Le mode de paiement doit être carte, espèces ou chèque.',
        ];
    }
}
