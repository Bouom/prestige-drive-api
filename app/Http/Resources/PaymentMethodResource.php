<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class PaymentMethodResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * The table stores card details as `card_brand` / `card_last_four` /
     * `card_exp_*`; this flattens them to the shape the clients use.
     *
     * `payment_methods` has no uuid column, so `id` is the identifier —
     * every lookup is scoped by `user_id`, so it cannot be used to reach
     * another user's card.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        return [
            'id' => (string) $this->id,
            'gateway' => $this->gateway,
            'type' => $this->type,

            // Card
            'brand' => $this->card_brand,
            'last4' => $this->card_last_four,
            'exp_month' => $this->card_exp_month,
            'exp_year' => $this->card_exp_year,

            // Bank account (type = 'bank_account')
            'bank_name' => $this->bank_name,
            'bank_last4' => $this->bank_account_last_four,

            'is_default' => (bool) $this->is_default,
            'is_verified' => (bool) $this->is_verified,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
