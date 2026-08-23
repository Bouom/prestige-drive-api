<?php

namespace App\Http\Requests\Violation;

use Illuminate\Foundation\Http\FormRequest;

class ReviewViolationRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The route sits behind the admin middleware.
        return true;
    }

    public function rules(): array
    {
        return [
            // Who carries the fine, decided by the admin after checking the
            // ticket against the ride.
            'responsible_party' => ['required', 'in:driver,customer,company,pending'],
            'admin_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'responsible_party.required' => 'La partie responsable est requise.',
            'responsible_party.in' => 'Partie responsable invalide.',
        ];
    }
}
