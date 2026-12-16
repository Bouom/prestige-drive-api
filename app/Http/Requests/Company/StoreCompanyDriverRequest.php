<?php

namespace App\Http\Requests\Company;

use Illuminate\Foundation\Http\FormRequest;

class StoreCompanyDriverRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('iban') && is_string($this->iban)) {
            $cleanedIban = strtoupper(preg_replace('/\s+/', '', $this->iban));
            $this->merge(['iban' => $cleanedIban ?: null]);
        }
        if ($this->has('bic') && is_string($this->bic)) {
            $cleanedBic = strtoupper(preg_replace('/\s+/', '', $this->bic));
            $this->merge(['bic' => $cleanedBic ?: null]);
        }
    }

    public function rules(): array
    {
        return [
            // Personal information (mirrors driver self-registration, minus bank details/files/password)
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:20', 'unique:users,phone'],
            'date_of_birth' => ['sometimes', 'nullable', 'date', 'before:today'],
            'gender' => ['sometimes', 'nullable', 'in:male,female,other'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Mandatory for every account (client, chauffeur, société) — owner decision.
            'postal_code' => ['required', 'string', 'max:20'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],

            // Driver profile
            'license_type_id' => ['required', 'integer', 'exists:license_types,id'],
            'license_number' => ['required', 'string', 'max:50'],
            'license_issued_at' => ['sometimes', 'nullable', 'date', 'before:today'],
            'license_expires_at' => ['sometimes', 'nullable', 'date', 'after:today'],
            'professional_card_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'years_experience' => ['required', 'integer', 'min:0', 'max:100'],
            'max_passengers' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:8'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:1000'],

            // Banking. Optional for company-employed drivers: if provided, it is stored;
            // if omitted, the company's own banking coordinates will be used.
            'iban' => ['sometimes', 'nullable', 'string', 'min:15', 'max:34', 'regex:/^[A-Z]{2}[0-9]{2}[A-Z0-9]+$/'],
            'bic' => ['sometimes', 'nullable', 'string', 'min:8', 'max:11', 'regex:/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/'],
            'bank_account_holder' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'postal_code.required' => 'Le code postal est obligatoire.',
            'iban.regex' => "Format d'IBAN invalide.",
            'bic.min' => 'Le BIC doit contenir 8 ou 11 caractères.',
            'bic.max' => 'Le BIC doit contenir 8 ou 11 caractères.',
        ];
    }
}
