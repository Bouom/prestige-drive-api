<?php

namespace App\Http\Requests\Violation;

use Illuminate\Foundation\Http\FormRequest;

class StoreViolationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            // The PV must be attached to a ride — that is what lets the
            // admin check our driver had the vehicle at the time.
            'ride_uuid' => ['required', 'string', 'exists:rides,uuid'],

            'violation_type' => ['required', 'in:speeding,parking,red_light,other'],
            'violation_date' => ['required', 'date', 'before_or_equal:now'],
            'location' => ['sometimes', 'nullable', 'string', 'max:500'],
            'fine_amount' => ['required', 'numeric', 'min:0'],
            'ticket_number' => ['sometimes', 'nullable', 'string', 'max:100', 'unique:violations,ticket_number'],

            // Scan or photo of the ticket.
            'document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ];
    }

    public function messages(): array
    {
        return [
            'ride_uuid.required' => 'La course concernée est requise.',
            'ride_uuid.exists' => 'Cette course est introuvable.',
            'violation_date.required' => "La date de l'infraction est requise.",
            'violation_date.before_or_equal' => "La date de l'infraction ne peut pas être dans le futur.",
            'fine_amount.required' => "Le montant de l'amende est requis.",
            'ticket_number.unique' => 'Ce PV a déjà été transmis.',
            'document.required' => 'Le document du PV est requis.',
            'document.mimes' => 'Le document doit être un PDF ou une image (jpg, png).',
            'document.max' => 'Le document ne doit pas dépasser 10 Mo.',
        ];
    }
}
