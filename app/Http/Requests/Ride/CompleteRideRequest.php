<?php

namespace App\Http\Requests\Ride;

use Illuminate\Foundation\Http\FormRequest;

class CompleteRideRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Real authorization happens via RidePolicy::complete() in the controller.
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'actual_distance_km' => ['required', 'numeric', 'min:0', 'max:9999.99'],
            'actual_duration_min' => ['required', 'integer', 'min:1', 'max:1440'],

            // Same documentation requirement as start: 4 exterior + 1 interior photo + 1 video
            'exterior_photos' => ['required', 'array', 'size:4'],
            'exterior_photos.*' => ['file', 'image', 'max:8192'],
            'interior_photo' => ['required', 'file', 'image', 'max:8192'],
            'video' => ['required', 'file', 'mimetypes:video/mp4,video/quicktime,video/webm,video/3gpp', 'max:51200'],
            'driver_notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'actual_distance_km.required' => 'La distance réelle parcourue est requise.',
            'actual_duration_min.required' => 'La durée réelle de la course est requise.',
            'exterior_photos.required' => 'Veuillez ajouter les 4 photos extérieures du véhicule.',
            'exterior_photos.size' => 'Veuillez fournir exactement 4 photos extérieures.',
            'interior_photo.required' => "Veuillez ajouter une photo de l'intérieur du véhicule.",
            'video.required' => 'Veuillez ajouter une courte vidéo du véhicule.',
        ];
    }
}
