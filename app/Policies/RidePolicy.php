<?php

namespace App\Policies;

use App\Models\Ride;
use App\Models\User;

class RidePolicy
{
    /**
     * Determine if the user can view any rides.
     */
    public function viewAny(User $user): bool
    {
        // All authenticated users can view rides (filtered by controller)
        return true;
    }

    /**
     * Determine if the user can view the ride.
     */
    public function view(User $user, Ride $ride): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // Hidden from public/client/driver users?
        if ($ride->is_hidden_from_users) {
            return false;
        }

        // Customer who booked it
        if ($user->id === $ride->customer_id) {
            return true;
        }

        // Driver assigned to it
        if ($user->id === $ride->driver?->user_id) {
            return true;
        }

        // Active verified driver viewing available or pending rides in the pool
        if ($user->isDriver() && in_array($ride->status, ['confirmed', 'pending']) && is_null($ride->driver_id)) {
            return true;
        }

        return false;
    }

    /**
     * Determine if a driver can claim an available ride.
     */
    public function claim(User $user, Ride $ride): bool
    {
        if (! $user->isDriver() || ! $user->is_active) {
            return false;
        }

        $profile = $user->driverProfile;
        if (! $profile || ! $profile->is_verified) {
            return false;
        }

        return ! $ride->is_hidden_from_users;
    }

    /**
     * Determine if a driver can decline an assigned ride before it happens.
     */
    public function decline(User $user, Ride $ride): bool
    {
        if (! $user->isDriver()) {
            return false;
        }

        return $user->id === $ride->driver?->user_id
            && $ride->status === 'assigned'
            && $ride->scheduled_at > now();
    }

    /**
     * Determine if the user can put a ride on hold (pending).
     */
    public function hold(User $user, Ride $ride): bool
    {
        return $user->isAdmin();
    }

    /**
     * Determine if the user can activate a ride.
     */
    public function activate(User $user, Ride $ride): bool
    {
        return $user->isAdmin();
    }

    /**
     * Determine if the user can hide/delete online a ride.
     */
    public function hide(User $user, Ride $ride): bool
    {
        return $user->isAdmin();
    }

    /**
     * Determine if the user can create rides.
     */
    public function create(User $user): bool
    {
        // Any active user can create a ride
        return $user->is_active;
    }

    /**
     * Determine if the user can update the ride.
     */
    public function update(User $user, Ride $ride): bool
    {
        // Only admins can update rides
        // Or customer before driver is assigned
        return $user->isAdmin()
            || ($user->id === $ride->customer_id && is_null($ride->driver_id));
    }

    /**
     * Determine if the user can cancel the ride outright.
     *
     * Only admins execute an actual cancellation — customers/drivers must go
     * through requestCancellation() instead, which the admin then approves.
     */
    public function cancel(User $user, Ride $ride): bool
    {
        return $user->isAdmin();
    }

    /**
     * Determine if the user can request that a ride be cancelled (subject to
     * admin approval via cancel()).
     */
    public function requestCancellation(User $user, Ride $ride): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if (in_array($ride->status, ['completed', 'cancelled_by_customer', 'cancelled_by_driver', 'cancelled_by_admin', 'no_show'])) {
            return false;
        }

        return $user->id === $ride->customer_id
            || $user->id === $ride->driver?->user_id;
    }

    /**
     * Determine if the user can start the ride.
     */
    public function start(User $user, Ride $ride): bool
    {
        // Only the assigned driver can start (no separate accept step in this app's flow)
        return $user->id === $ride->driver?->user_id
            && in_array($ride->status, ['assigned', 'accepted', 'arrived']);
    }

    /**
     * Determine if the user can complete the ride.
     */
    public function complete(User $user, Ride $ride): bool
    {
        // Only assigned driver can complete
        return $user->id === $ride->driver?->user_id
            && $ride->status === 'in_progress';
    }

    /**
     * Determine if the user can delete the ride.
     */
    public function delete(User $user, Ride $ride): bool
    {
        // Only admins can delete rides
        return $user->isAdmin();
    }

    /**
     * Determine if the user can assign a driver to the ride.
     */
    public function assignDriver(User $user, Ride $ride): bool
    {
        // Only admins can manually assign drivers
        return $user->isAdmin();
    }

    /**
     * Determine if the user can unassign a driver from the ride.
     */
    public function unassignDriver(User $user, Ride $ride): bool
    {
        // Only admins can unassign drivers
        return $user->isAdmin();
    }

    /**
     * Determine if the user can validate a ride.
     */
    public function validate(User $user, Ride $ride): bool
    {
        // Only admins can validate rides
        return $user->isAdmin();
    }

    /**
     * Determine if the user can mark a completed ride's driver payout as paid.
     */
    public function markDriverPaid(User $user, Ride $ride): bool
    {
        return $user->isAdmin();
    }

    /**
     * Determine if the user can pay for the ride.
     */
    public function pay(User $user, Ride $ride): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // Only the customer can pay, and only while some balance remains due
        // ('authorized' means a partial/advance payment has been made already).
        return $user->id === $ride->customer_id
            && in_array($ride->payment_status, ['pending', 'unpaid', 'authorized', null]);
    }

    /**
     * Determine if the user can choose how the fare will be settled.
     */
    public function setPaymentChannel(User $user, Ride $ride): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // The customer decides, up until the ride is over or money has
        // already reached LCP. Cancellations are recorded as
        // cancelled_by_customer / _driver / _admin, never a bare 'cancelled'.
        $isOver = $ride->status === 'completed'
            || str_starts_with($ride->status, 'cancelled_')
            || $ride->status === 'no_show';

        return $user->id === $ride->customer_id
            && ! $isOver
            && (float) $ride->amount_paid === 0.0;
    }

    /**
     * Determine if the user can declare having collected the fare directly
     * from the client, in cash or by cheque.
     */
    public function collectPayment(User $user, Ride $ride): bool
    {
        // Only the assigned driver hands over that declaration; an admin can
        // record it for him.
        return $user->isAdmin() || $user->id === $ride->driver?->user_id;
    }
}
