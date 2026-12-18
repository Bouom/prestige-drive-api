<?php

namespace App\Support;

use App\Models\User;

/**
 * Which login page an account may sign in through. One rule, shared by the
 * password login (AuthController) and the social grant (SocialGrant), so no
 * route into the platform skips it.
 *
 * A driver or a société can also book as a client; nobody but staff enters the
 * admin portal, and the admin portal is password-only (never a Google sign-in).
 */
final class LoginPortals
{
    public const PORTALS = ['client', 'driver', 'company', 'admin'];

    /**
     * @param  bool  $viaSocial  true for a Google / Facebook sign-in
     */
    public static function allows(User $user, ?string $portal, bool $viaSocial = false): bool
    {
        if ($portal === 'admin' && $viaSocial) {
            return false;
        }

        if ($portal === null) {
            if (! config('lcp.strict_portals')) {
                return true;
            }
            $portal = 'client';
        }

        return match ($portal) {
            'admin' => $user->isAdmin(),
            'driver' => $user->isDriver(),
            'company' => $user->isCompany(),
            default => ! $user->isAdmin(),
        };
    }
}
