<?php

namespace App\Http\Requests\Ride;

use Illuminate\Foundation\Http\FormRequest;

class StoreRideRequest extends FormRequest
{
    public function authorize(): bool
    {
        // User must be authenticated
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            // Trip Type
            'trip_type_id' => ['required', 'integer', 'exists:trip_types,id'],

            // Pickup Information
            'pickup_address' => ['required', 'string', 'max:500'],
            'pickup_latitude' => ['required', 'numeric', 'between:-90,90'],
            'pickup_longitude' => ['required', 'numeric', 'between:-180,180'],

            // Dropoff Information
            'dropoff_address' => ['required', 'string', 'max:500'],
            'dropoff_latitude' => ['required', 'numeric', 'between:-90,90'],
            'dropoff_longitude' => ['required', 'numeric', 'between:-180,180'],

            // Timing: may come from the quote; the controller refuses the booking if neither has it
            'scheduled_at' => ['sometimes', 'nullable', 'date'],

            // Ignored if sent: taken from the quote, or measured from the
            // coordinates when booking without one.
            'estimated_distance_km' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999.99'],
            'estimated_duration_min' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1440'],

            // Passengers
            'passenger_count' => ['required', 'integer', 'min:1', 'max:8'],
            'has_luggage' => ['sometimes', 'boolean'],
            'requires_child_seat' => ['sometimes', 'boolean'],

            // Round Trip
            'is_round_trip' => ['sometimes', 'boolean'],
            'return_scheduled_at' => ['required_if:is_round_trip,true', 'nullable', 'date'],

            // Company Booking
            'company_id' => ['sometimes', 'nullable', 'integer', 'exists:companies,id'],

            // NO price fields are accepted here. The price is derived on the
            // server — from the stored quote when `quote_id` is given, or
            // recomputed by PricingService otherwise. Anything a client
            // sends for base_price / total_price / final_price /
            // discount_amount is ignored.

            // Notes
            'customer_notes' => ['sometimes', 'nullable', 'string', 'max:1000'],

            // Payment
            'payment_method_id' => ['sometimes', 'nullable', 'integer', 'exists:payment_methods,id'],
            'discount_code' => ['sometimes', 'nullable', 'string', 'max:50'],
            'customer_type' => ['sometimes', 'nullable', 'string', 'in:company,individual'],

            // Booking payment type: no payment now, a client-chosen deposit, or full payment
            'payment_type' => ['sometimes', 'nullable', 'string', 'in:none,advance,full'],

            // How the fare is settled, as opposed to how much of it is
            // settled up front. Cash and cheque go straight to the driver.
            'payment_channel' => ['sometimes', 'nullable', 'string', 'in:card,cash,cheque'],
            // The deposit is checked against the server-derived price in
            // RideController::store(), since the client no longer supplies
            // a total to validate against here.
            'advance_amount' => ['required_if:payment_type,advance', 'nullable', 'numeric', 'min:0'],

            // Confirmation
            'requires_date_confirmation' => ['sometimes', 'boolean'],

            // Link to quote
            'quote_id' => ['sometimes', 'nullable', 'integer', 'exists:ride_quotes,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'trip_type_id.required' => 'Please select a trip type.',
            'trip_type_id.exists' => 'The selected trip type is invalid.',
            'pickup_address.required' => 'Pickup address is required.',
            'dropoff_address.required' => 'Dropoff address is required.',
            'pickup_latitude.required' => 'Pickup location coordinates are required.',
            'pickup_latitude.between' => 'Invalid pickup latitude coordinates.',
            'pickup_longitude.between' => 'Invalid pickup longitude coordinates.',
            'dropoff_latitude.between' => 'Invalid dropoff latitude coordinates.',
            'dropoff_longitude.between' => 'Invalid dropoff longitude coordinates.',
            'scheduled_at.required' => 'Please specify when you need the ride.',
            'scheduled_at.after' => 'Ride must be scheduled for a future time.',
            'passenger_count.required' => 'Please specify the number of passengers.',
            'passenger_count.min' => 'At least one passenger is required.',
            'passenger_count.max' => 'Maximum 8 passengers allowed.',
            'return_scheduled_at.required_if' => 'Return time is required for round trips.',
            'return_scheduled_at.after' => 'Return time must be after pickup time.',
        ];
    }
}
