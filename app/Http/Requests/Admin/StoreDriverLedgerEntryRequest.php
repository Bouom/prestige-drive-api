<?php

namespace App\Http\Requests\Admin;

use App\Models\DriverLedgerEntry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDriverLedgerEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The route already sits behind the admin middleware.
        return true;
    }

    public function rules(): array
    {
        return [
            // Only movements an admin executes outside the app. Ride-bound
            // entries are written by DriverLedgerService, never by hand.
            'type' => ['required', Rule::in(DriverLedgerEntry::MANUAL_TYPES)],

            // A magnitude — DriverLedgerService applies the sign for the
            // type. `adjustment` is the exception and accepts a negative.
            'amount' => ['required', 'numeric', 'not_in:0'],

            // 'pending' books the movement without touching the balance, so
            // it shows up in the matching admin tile as still to execute.
            'status' => ['sometimes', 'in:pending,confirmed'],

            'external_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'occurred_at' => ['sometimes', 'nullable', 'date'],
        ];
    }

    public function messages(): array
    {
        return [
            'type.required' => 'Le type de mouvement est requis.',
            'type.in' => 'Type de mouvement invalide.',
            'amount.required' => 'Le montant est requis.',
            'amount.not_in' => 'Le montant ne peut pas être nul.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->input('type') !== 'adjustment' && (float) $this->input('amount') < 0) {
                $validator->errors()->add(
                    'amount',
                    'Seul un ajustement peut porter un montant négatif.'
                );
            }
        });
    }
}
