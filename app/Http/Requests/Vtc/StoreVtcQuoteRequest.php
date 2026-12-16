<?php

namespace App\Http\Requests\Vtc;

use Illuminate\Foundation\Http\FormRequest;

class StoreVtcQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Guests may simulate; contact details are mandatory instead.
        return true;
    }

    public function rules(): array
    {
        return [
            // Route — distance is measured server-side from the coordinates.
            'pickup_address' => ['required', 'string', 'max:500'],
            'pickup_latitude' => ['required', 'numeric', 'between:-90,90'],
            'pickup_longitude' => ['required', 'numeric', 'between:-180,180'],
            'dropoff_address' => ['required', 'string', 'max:500'],
            'dropoff_latitude' => ['required', 'numeric', 'between:-90,90'],
            'dropoff_longitude' => ['required', 'numeric', 'between:-180,180'],

            // Étapes between pickup and drop-off (not on forfaits).
            'stops' => ['sometimes', 'nullable', 'array', 'max:'.(int) config('lcp.vtc.max_stops', 5)],
            'stops.*.address' => ['required', 'string', 'max:500'],
            'stops.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'stops.*.longitude' => ['required', 'numeric', 'between:-180,180'],

            // Null = "maintenant" (immediate ride).
            'scheduled_at' => ['nullable', 'date', 'after_or_equal:now'],
            'requires_date_confirmation' => ['sometimes', 'boolean'],

            'return_type' => ['sometimes', 'in:none,same_day,other_day'],
            'return_scheduled_at' => [
                'required_if:return_type,same_day,other_day',
                'nullable',
                'date',
                // Compared with the departure in the controller: scheduled_at
                // may be null ("maintenant"), which 'after:scheduled_at' cannot handle.
                'after:now',
            ],

            'passenger_count' => ['required', 'integer', 'min:1', 'max:8'],
            'luggage_cabin' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'luggage_hold' => ['sometimes', 'integer', 'min:0', 'max:20'],

            'booking_for_other' => ['sometimes', 'boolean'],
            'passenger_name' => ['required_if:booking_for_other,true', 'nullable', 'string', 'max:150'],
            'passenger_phone' => ['required_if:booking_for_other,true', 'nullable', 'string', 'max:30'],

            // Mandatory even without an account.
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'min:6', 'max:30', 'regex:/^\+?[0-9 .\-()]+$/'],

            'discount_code' => ['sometimes', 'nullable', 'string', 'max:50'],
            'customer_type' => ['sometimes', 'nullable', 'in:company,individual'],
            'accepts_marketing' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'pickup_address.required' => "L'adresse de départ est obligatoire.",
            'stops.max' => 'Trop d\'étapes pour une course.',
            'stops.*.latitude.required' => 'Sélectionnez l\'adresse de chaque étape dans la liste.',
            'pickup_latitude.required' => "Veuillez sélectionner l'adresse de départ dans la liste.",
            'dropoff_address.required' => "L'adresse d'arrivée est obligatoire.",
            'dropoff_latitude.required' => "Veuillez sélectionner l'adresse d'arrivée dans la liste.",
            'scheduled_at.after_or_equal' => 'La date de départ doit être dans le futur.',
            'return_scheduled_at.required_if' => 'La date et l\'heure de retour sont obligatoires pour un aller-retour.',
            'return_scheduled_at.after' => 'Le retour doit être dans le futur.',
            'passenger_count.required' => 'Le nombre de passagers est obligatoire.',
            'passenger_name.required_if' => 'Le nom de la personne à bord est obligatoire.',
            'passenger_phone.required_if' => 'Le téléphone de la personne à bord est obligatoire.',
            'email.required' => "L'adresse e-mail est obligatoire.",
            'email.email' => "L'adresse e-mail n'est pas valide.",
            'phone.required' => 'Le numéro de téléphone est obligatoire.',
            'phone.regex' => "Le numéro de téléphone n'est pas valide.",
        ];
    }
}
