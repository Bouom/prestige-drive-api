<?php

namespace App\Http\Requests\Ride;

use Illuminate\Foundation\Http\FormRequest;

class CollectPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The controller authorises against the ride policy.
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            // Defaults to the full fare when omitted.
            'amount' => ['sometimes', 'nullable', 'numeric', 'min:0.01'],

            // Cheque number, or any note identifying the payment.
            'reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'amount.numeric' => 'Le montant perçu doit être un nombre.',
            'amount.min' => 'Le montant perçu doit être supérieur à zéro.',
        ];
    }
}
