<?php

namespace App\Http\Requests\Ride;

use Illuminate\Foundation\Http\FormRequest;

class StartRideRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Real authorization happens via RidePolicy::start() in the controller.
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            // 4 exterior shots (front, back, left, right) + 1 interior shot + 1 short video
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
            'exterior_photos.required' => 'Veuillez ajouter les 4 photos extérieures du véhicule.',
            'exterior_photos.size' => 'Veuillez fournir exactement 4 photos extérieures.',
            'interior_photo.required' => "Veuillez ajouter une photo de l'intérieur du véhicule.",
            'video.required' => 'Veuillez ajouter une courte vidéo du véhicule.',
        ];
    }
}
