<?php

namespace App\Http\Requests\Ride;

use App\Models\Ride;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRideRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        $uuid = $this->route('uuid') ?? $this->route('ride');
        $ride = is_string($uuid) ? Ride::where('uuid', $uuid)->first() : $uuid;

        return $ride && $user->id === $ride->customer_id && is_null($ride->driver_id);
    }

    public function rules(): array
    {
        $rules = [
            // Allow updating specific fields
            'pickup_address' => ['sometimes', 'string', 'max:500'],
            'pickup_latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'pickup_longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'dropoff_address' => ['sometimes', 'string', 'max:500'],
            'dropoff_latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'dropoff_longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'scheduled_at' => ['sometimes', 'date'],
            'passenger_count' => ['sometimes', 'integer', 'min:1', 'max:8'],
            'has_luggage' => ['sometimes', 'boolean'],
            'requires_child_seat' => ['sometimes', 'boolean'],
            'customer_notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'admin_notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'return_scheduled_at' => ['sometimes', 'nullable', 'date', 'after:scheduled_at'],
            'waypoints' => ['sometimes', 'nullable', 'array'],
            'waypoints.*.address' => ['required_with:waypoints', 'string', 'max:500'],
            'waypoints.*.latitude' => ['sometimes', 'nullable', 'numeric'],
            'waypoints.*.longitude' => ['sometimes', 'nullable', 'numeric'],
            'waypoints.*.sequence' => ['sometimes', 'nullable', 'integer'],
        ];

        if (! $this->user()?->isAdmin()) {
            $rules['scheduled_at'][] = 'after:now';
        }

        if ($this->user()?->isAdmin()) {
            $rules['final_price'] = ['sometimes', 'numeric', 'min:0'];
            $rules['base_price'] = ['sometimes', 'numeric', 'min:0'];
            $rules['status'] = ['sometimes', 'string', 'in:pending,quote,confirmed,assigned,accepted,on_the_way,arrived,in_progress,completed,cancelled_by_customer,cancelled_by_driver,cancelled_by_admin,no_show'];
            $rules['discount_code'] = ['sometimes', 'nullable', 'string', 'max:50'];
            $rules['payment_channel'] = ['sometimes', 'string', 'in:card,cash,cheque'];
            $rules['payment_type'] = ['sometimes', 'string', 'in:none,advance,full'];
            $rules['payment_status'] = ['sometimes', 'string', 'in:pending,authorized,paid,failed,refunded'];
            $rules['company_id'] = ['sometimes', 'nullable', 'exists:companies,id'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'scheduled_at.after' => 'Ride must be scheduled for a future time.',
            'passenger_count.min' => 'At least one passenger is required.',
            'passenger_count.max' => 'Maximum 8 passengers allowed.',
            'pickup_latitude.between' => 'Invalid pickup latitude coordinates.',
            'pickup_longitude.between' => 'Invalid pickup longitude coordinates.',
            'dropoff_latitude.between' => 'Invalid dropoff latitude coordinates.',
            'dropoff_longitude.between' => 'Invalid dropoff longitude coordinates.',
        ];
    }
}
