<?php

namespace App\Services;

use App\Models\User;
use Stripe\Customer as StripeCustomer;
use Stripe\Stripe;

/**
 * Resolves the Stripe customer behind a user.
 *
 * A saved card belongs to a Stripe customer, so anything that stores a
 * payment method needs one. Nothing created these before, which is why
 * `users.stripe_customer_id` was always null and attaching a card failed.
 */
class StripeCustomerService
{
    public function __construct()
    {
        Stripe::setApiKey(config('services.stripe.secret'));
    }

    /**
     * The user's Stripe customer id, creating the customer on first use.
     *
     * Also recovers from an id that no longer resolves at Stripe — a
     * customer deleted on the dashboard, or a database restored across
     * environments — by creating a fresh one rather than failing.
     */
    public function customerIdFor(User $user): string
    {
        if ($user->stripe_customer_id) {
            try {
                $existing = StripeCustomer::retrieve($user->stripe_customer_id);

                if (! ($existing->deleted ?? false)) {
                    return $existing->id;
                }
            } catch (\Stripe\Exception\InvalidRequestException $e) {
                // Falls through to creating a new customer.
            }
        }

        $customer = StripeCustomer::create([
            'email' => $user->email,
            'name' => $user->full_name,
            'phone' => $user->phone,
            'metadata' => [
                'user_id' => $user->id,
                'user_uuid' => $user->uuid,
            ],
        ]);

        $user->update(['stripe_customer_id' => $customer->id]);

        return $customer->id;
    }
}
