<?php

namespace App\Http\Middleware;

use App\Support\AdminRoles;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-side role check for staff (vtc_spec.md §8.2). Until now
 * allowed_menus only hid menus in the UI; the API let every admin through.
 *
 * Used bare on /api/admin/* (the area is read from the path), or with an
 * explicit area (`staff.area:rides`) on admin actions outside that prefix.
 * Non-staff users pass untouched: their own policies apply as before.
 */
class EnsureStaffArea
{
    /** Roles that may reach a path no area is mapped to yet. */
    private const BROAD_ROLES = ['admin', 'developer', 'director'];

    public function handle(Request $request, Closure $next, ?string $area = null): Response
    {
        $user = $request->user();
        $role = AdminRoles::roleOf($user);

        if ($role === null) {
            return $next($request);
        }

        $area ??= AdminRoles::areaForPath($request->path());

        $allowed = $area === null
            ? in_array($role, self::BROAD_ROLES, true)
            : AdminRoles::canAccess($user, $area);

        if (! $allowed) {
            return response()->json([
                'success' => false,
                'message' => 'Votre rôle ('.AdminRoles::ROLES[$role].') ne donne pas accès à cette section.',
            ], 403);
        }

        return $next($request);
    }
}
