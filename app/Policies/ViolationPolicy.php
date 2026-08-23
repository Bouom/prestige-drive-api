<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Violation;

/**
 * A PV is admin-gated by design: the client submits it, the admin checks it
 * against the ride, and only then does the driver get to see it.
 */
class ViolationPolicy
{
    public function viewAny(User $user): bool
    {
        // Everyone sees their own list; the query scopes it.
        return true;
    }

    public function view(User $user, Violation $violation): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        // The client who reported it, or who took the ride.
        if ($user->id === $violation->reported_by || $user->id === $violation->ride?->customer_id) {
            return true;
        }

        // The driver, but only once the admin has forwarded it to him.
        return $user->id === $violation->driver?->user_id
            && $violation->review_status === 'forwarded';
    }

    public function create(User $user): bool
    {
        // Clients report PVs they receive; admins can log one directly.
        return true;
    }

    /**
     * Verify, reject, or forward — admin only. This is the whole point of
     * the workflow: nothing reaches the driver unchecked.
     */
    public function review(User $user, Violation $violation): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, Violation $violation): bool
    {
        return $user->isAdmin();
    }
}
