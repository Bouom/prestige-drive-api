<?php

namespace App\Http\Requests\Company;

use Illuminate\Foundation\Http\FormRequest;

class StoreCompanyDriverRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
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
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:20'],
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

            // Banking. Required for every driver, however he was created:
            // LCP pays him by virement and recovers its commission by
            // prélèvement when a client pays him directly.
            'iban' => ['required', 'string', 'min:15', 'max:34', 'regex:/^[A-Z]{2}[0-9]{2}[A-Z0-9]+$/'],
            'bic' => ['sometimes', 'nullable', 'string', 'min:8', 'max:11', 'regex:/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/'],
            'bank_account_holder' => ['required', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'iban.required' => 'Le RIB (IBAN) du chauffeur est requis.',
            'iban.regex' => "Format d'IBAN invalide.",
            'bic.min' => 'Le BIC doit contenir 8 ou 11 caractères.',
            'bic.max' => 'Le BIC doit contenir 8 ou 11 caractères.',
            'bank_account_holder.required' => 'Le titulaire du compte est requis.',
        ];
    }
}
