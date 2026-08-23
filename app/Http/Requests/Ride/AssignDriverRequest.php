<?php

namespace App\Http\Requests\Ride;

use Illuminate\Foundation\Http\FormRequest;

class AssignDriverRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Actual admin-only enforcement happens via RidePolicy::assignDriver() in the controller.
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'driver_uuid' => ['required', 'string', 'exists:users,uuid'],
            'admin_notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'driver_uuid.required' => 'Veuillez sélectionner un chauffeur à assigner.',
            'driver_uuid.exists' => 'Le chauffeur sélectionné est introuvable.',
        ];
    }
}
