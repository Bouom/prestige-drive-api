<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Models\User;
use App\Support\AdminRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The staff side of the role matrix (vtc_spec.md §8.2): what the signed-in
 * staff member may reach, and the staff accounts he may see.
 */
class StaffController extends BaseController
{
    /**
     * Role, reachable areas and staff rights of the current admin user —
     * drives the admin menu.
     *
     * @tags Admin - Équipe
     *
     * @authenticated
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $role = AdminRoles::roleOf($user);

        return $this->sendResponse([
            'role' => $role,
            'role_label' => AdminRoles::ROLES[$role] ?? null,
            'areas' => AdminRoles::areasFor($user),
            'creatable_roles' => AdminRoles::creatableRoles($user),
            'manageable' => collect(array_keys(AdminRoles::ROLES))->mapWithKeys(fn ($target) => [$target => [
                'create' => AdminRoles::canManage($user, $target, 'c'),
                'read' => AdminRoles::canManage($user, $target, 'r'),
                'update' => AdminRoles::canManage($user, $target, 'u'),
                'delete' => AdminRoles::canManage($user, $target, 'd'),
            ]]),
            'roles' => AdminRoles::ROLES,
        ], 'Droits de l\'équipe.');
    }

    /**
     * Staff accounts the current user may read.
     *
     * @tags Admin - Équipe
     *
     * @authenticated
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();

        $staff = User::whereHas('userType', fn ($q) => $q->where('is_admin', true))
            ->orderBy('last_name')
            ->get()
            ->filter(fn (User $u) => $u->id === $actor->id || AdminRoles::canManage($actor, AdminRoles::roleOf($u), 'r'))
            ->map(fn (User $u) => [
                'id' => $u->uuid,
                'full_name' => $u->full_name,
                'email' => $u->email,
                'phone' => $u->phone,
                'role' => AdminRoles::roleOf($u),
                'role_label' => AdminRoles::ROLES[AdminRoles::roleOf($u)] ?? null,
                'allowed_menus' => $u->metadata['allowed_menus'] ?? [],
                'is_active' => $u->is_active,
                'pending_admin_activation' => (bool) ($u->metadata['pending_admin_activation'] ?? false),
                'can_update' => $u->id !== $actor->id && AdminRoles::canManage($actor, AdminRoles::roleOf($u), 'u'),
                'can_delete' => $u->id !== $actor->id && AdminRoles::canManage($actor, AdminRoles::roleOf($u), 'd'),
                'last_login_at' => $u->last_login_at?->toIso8601String(),
            ])
            ->values();

        return $this->sendResponse($staff, 'Équipe.');
    }
}
