<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

class NotificationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * The table has no title/message/action_url columns — they are stored
     * inside the `data` JSON by NotificationService::createNotification(),
     * and unpacked here so the rest of `data` stays the event payload.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array|\Illuminate\Contracts\Support\Arrayable|\JsonSerializable
     */
    public function toArray($request)
    {
        $data = $this->data ?? [];

        return [
            'uuid' => $this->id,
            'type' => $this->type,
            'title' => $data['title'] ?? null,
            'message' => $data['message'] ?? null,
            'data' => Arr::except($data, ['title', 'message', 'action_url']),
            'action_url' => $data['action_url'] ?? null,
            'is_read' => $this->read_at !== null,
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
