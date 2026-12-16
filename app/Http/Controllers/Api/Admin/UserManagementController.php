<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\BaseController;
use App\Http\Resources\UserResource;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\UserType;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use App\Support\AdminRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserManagementController extends BaseController
{
    /**
     * Display a listing of users.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', User::class);

        $query = User::query()->with(['userType', 'driverProfile.company', 'companies']);

        // Filter by role scope: employees vs general users
        if ($request->filled('role_scope')) {
            if ($request->role_scope === 'employees') {
                $query->where(function ($q) {
                    $q->whereHas('userType', fn ($ut) => $ut->where('name', 'admin'))
                        ->orWhereNotNull('metadata->employee_role');
                });
            } elseif ($request->role_scope === 'users') {
                $query->where(function ($q) {
                    $q->whereHas('userType', fn ($ut) => $ut->whereIn('name', ['client', 'driver', 'company']))
                        ->whereNull('metadata->employee_role');
                });
            }
        }

        if ($request->filled('user_type_id')) {
            $query->where('user_type_id', $request->user_type_id);
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->filled('is_verified')) {
            if ($request->boolean('is_verified')) {
                $query->whereNotNull('email_verified_at');
            } else {
                $query->whereNull('email_verified_at');
            }
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = $request->input('sort_order', 'desc');
        $query->orderBy($sortBy, $sortOrder);

        $users = $query->paginate($request->input('per_page', 15));

        return UserResource::collection($users);
    }

    /**
     * Display the specified user.
     */
    public function show(string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();

        $this->authorize('view', $user);

        return $this->sendResponse(
            new UserResource($user->load(['userType', 'driverProfile.company', 'companies', 'rides', 'payments'])),
            'Utilisateur récupéré avec succès.'
        );
    }

    /**
     * Update the specified user.
     */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();

        $this->authorize('update', $user);

        $validated = $request->validate([
            'first_name' => 'sometimes|string|max:100',
            'last_name' => 'sometimes|string|max:100',
            'email' => ['sometimes', 'email', Rule::unique('users')->ignore($user->id)],
            'phone' => ['sometimes', 'string', 'max:20', Rule::unique('users')->ignore($user->id)],
            'date_of_birth' => 'sometimes|date|before:today',
            'gender' => 'sometimes|in:male,female,other,prefer_not_to_say',
            'language' => 'sometimes|string|size:2',
            'timezone' => 'sometimes|string|max:50',
            'is_active' => 'sometimes|boolean',

            // Standing discount on this client's account, in percent.
            // Null clears it.
            'discount_percentage' => 'sometimes|nullable|numeric|min:0|max:100',
        ]);

        if (($validated['is_active'] ?? false) && ($refused = $this->refusePendingActivation($user, $request))) {
            return $refused;
        }

        $user->update($validated);

        return $this->sendResponse(
            new UserResource($user->load('userType')),
            'Utilisateur mis à jour avec succès.'
        );
    }

    /**
     * Store a new employee (admin or simple employee with specific menus).
     */
    public function storeEmployee(Request $request): JsonResponse
    {
        $this->authorize('create', User::class);

        $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => 'required|email|unique:users,email',
            'phone' => 'nullable|string|max:30',
            'employee_role' => ['required', Rule::in(array_keys(AdminRoles::ROLES))],
            'allowed_menus' => 'nullable|array',
            'password' => 'required|string|min:8',
        ]);

        // Staff matrix (vtc_spec.md §8.2): who may create which role.
        if (! AdminRoles::canManage($request->user(), $request->employee_role, 'c')) {
            return $this->sendError('Votre rôle ne permet pas de créer un compte '.AdminRoles::ROLES[$request->employee_role].'.', [], 403);
        }

        // Safeguard: an Administrator, Directeur or Comptable account created
        // by a Développeur stays inactive until an Administrator activates it.
        $pendingActivation = AdminRoles::roleOf($request->user()) === 'developer'
            && in_array($request->employee_role, AdminRoles::NEEDS_ADMIN_ACTIVATION_WHEN_CREATED_BY_DEVELOPER, true);

        $adminType = UserType::where('name', 'admin')->first();

        $menus = $request->employee_role === 'admin'
            ? ['*']
            : ($request->allowed_menus ?? []);

        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'user_type_id' => $adminType?->id,
            'first_name' => trim($request->first_name),
            'last_name' => trim($request->last_name),
            'email' => strtolower(trim($request->email)),
            'phone' => $request->phone ? trim($request->phone) : null,
            'password' => Hash::make($request->password),
            'email_verified_at' => now(),
            'is_active' => ! $pendingActivation,
            'is_verified' => true,
            'metadata' => array_filter([
                'employee_role' => $request->employee_role,
                'allowed_menus' => $menus,
                'created_by_admin_id' => auth()->id(),
                'pending_admin_activation' => $pendingActivation ?: null,
            ], fn ($v) => $v !== null),
        ]);

        if ($pendingActivation) {
            app(NotificationService::class)->notifyAdministrators('staff_pending_activation', 'Compte à activer par un Administrateur', [
                'Compte' => "{$user->full_name} ({$user->email})",
                'Rôle' => AdminRoles::ROLES[$request->employee_role],
                'Créé par' => $request->user()->full_name.' (Développeur)',
            ]);
        }

        AuditLogger::log(
            'employee.created',
            "Création du profil employé {$user->full_name} ({$request->employee_role})",
            $user,
            tags: ['employee', 'creation']
        );

        return $this->sendResponse(
            new UserResource($user->load('userType')),
            'Compte employé créé avec succès.',
            201
        );
    }

    /**
     * Update an employee's role, info, and allowed menus.
     */
    public function updateEmployee(Request $request, string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $user);

        $request->validate([
            'first_name' => 'sometimes|string|max:100',
            'last_name' => 'sometimes|string|max:100',
            'email' => ['sometimes', 'email', Rule::unique('users')->ignore($user->id)],
            'phone' => 'nullable|string|max:30',
            'employee_role' => ['sometimes', Rule::in(array_keys(AdminRoles::ROLES))],
            'allowed_menus' => 'nullable|array',
            'password' => 'nullable|string|min:8',
            'is_active' => 'sometimes|boolean',
        ]);

        // Giving a role is like creating an account of that role.
        if ($request->filled('employee_role') && $request->employee_role !== AdminRoles::roleOf($user)
            && ! AdminRoles::canManage($request->user(), $request->employee_role, 'c')) {
            return $this->sendError('Votre rôle ne permet pas d\'attribuer le rôle '.AdminRoles::ROLES[$request->employee_role].'.', [], 403);
        }

        if ($request->boolean('is_active') && ($refused = $this->refusePendingActivation($user, $request))) {
            return $refused;
        }

        $metadata = $user->metadata ?? [];

        // Promoting someone to A / B / D is a creation of that role: a
        // Développeur's promotion also waits for an Administrator.
        $promotionPending = $request->filled('employee_role')
            && $request->employee_role !== AdminRoles::roleOf($user)
            && AdminRoles::roleOf($request->user()) === 'developer'
            && in_array($request->employee_role, AdminRoles::NEEDS_ADMIN_ACTIVATION_WHEN_CREATED_BY_DEVELOPER, true);

        if ($request->has('employee_role')) {
            $metadata['employee_role'] = $request->employee_role;
            if ($request->employee_role === 'admin') {
                $metadata['allowed_menus'] = ['*'];
            }
        }
        if ($request->has('allowed_menus') && ($request->employee_role !== 'admin')) {
            $metadata['allowed_menus'] = $request->allowed_menus;
        }

        if ($request->boolean('is_active')) {
            unset($metadata['pending_admin_activation']);
        }

        $data = $request->only('first_name', 'last_name', 'email', 'phone', 'is_active');
        if ($promotionPending) {
            $metadata['pending_admin_activation'] = true;
            $data['is_active'] = false;
            $user->tokens()->delete();
        }
        $data['metadata'] = $metadata;

        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $user->update($data);

        AuditLogger::log(
            'employee.updated',
            "Modification du profil employé {$user->full_name}",
            $user,
            tags: ['employee', 'modification']
        );

        return $this->sendResponse(
            new UserResource($user->fresh('userType')),
            'Employé mis à jour avec succès.'
        );
    }

    /**
     * Activate a user.
     */
    public function activate(string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();

        $this->authorize('update', $user);

        if ($refused = $this->refusePendingActivation($user, request())) {
            return $refused;
        }

        $metadata = $user->metadata ?? [];
        unset($metadata['pending_admin_activation']);
        $user->update(['is_active' => true, 'metadata' => $metadata]);

        AuditLogger::log(
            'user.activated',
            "Activation du compte de {$user->full_name} ({$user->email})",
            $user,
            tags: ['user', 'activation']
        );

        return $this->sendResponse(
            new UserResource($user->load('userType')),
            'Utilisateur activé avec succès.'
        );
    }

    /**
     * Deactivate a user.
     */
    public function deactivate(string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();

        $this->authorize('update', $user);

        $user->update(['is_active' => false]);
        $user->tokens()->delete();

        AuditLogger::log(
            'user.deactivated',
            "Désactivation du compte de {$user->full_name} ({$user->email})",
            $user,
            tags: ['user', 'desactivation']
        );

        return $this->sendResponse(
            new UserResource($user->load('userType')),
            'Utilisateur désactivé avec succès.'
        );
    }

    /**
     * Verify user's email.
     */
    public function verifyEmail(string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();

        $this->authorize('update', $user);

        if ($user->email_verified_at) {
            return $this->sendError('L\'adresse e-mail est déjà vérifiée.', [], 422);
        }

        $user->update(['email_verified_at' => now()]);

        AuditLogger::log(
            'user.email_verified',
            "Validation manuelle de l'email pour {$user->full_name} ({$user->email})",
            $user,
            tags: ['user', 'email_verification']
        );

        return $this->sendResponse(
            new UserResource($user->load('userType')),
            'Adresse e-mail vérifiée avec succès.'
        );
    }

    /**
     * Reset user's password.
     */
    public function resetPassword(Request $request, string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();

        $this->authorize('changePassword', $user);

        $request->validate([
            'password' => 'required|string|min:8|confirmed',
        ]);

        $user->update(['password' => Hash::make($request->password)]);
        $user->tokens()->delete();

        AuditLogger::log(
            'user.password_reset',
            "Réinitialisation manuelle du mot de passe pour {$user->full_name} ({$user->email})",
            $user,
            tags: ['user', 'password_reset']
        );

        return $this->sendResponse([], 'Mot de passe réinitialisé avec succès.');
    }

    /**
     * Delete the specified user (soft delete).
     */
    public function destroy(string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();

        $this->authorize('delete', $user);

        $activeRides = $user->rides()
            ->whereNotIn('status', ['completed', 'cancelled_by_customer', 'cancelled_by_driver', 'cancelled_by_admin'])
            ->count();

        if ($activeRides > 0) {
            return $this->sendError(
                'Impossible de supprimer un utilisateur avec des courses actives.',
                ['active_rides' => $activeRides],
                422
            );
        }

        AuditLogger::log(
            'user.deleted',
            "Suppression du compte utilisateur {$user->full_name} ({$user->email})",
            $user,
            tags: ['user', 'suppression']
        );

        $user->delete();

        return $this->sendResponse([], 'Utilisateur supprimé avec succès.');
    }

    /**
     * Restore a soft-deleted user.
     */
    public function restore(int $id): JsonResponse
    {
        $user = User::onlyTrashed()->findOrFail($id);

        $this->authorize('restore', $user);

        $user->restore();

        AuditLogger::log(
            'user.restored',
            "Restauration du compte utilisateur {$user->full_name} ({$user->email})",
            $user,
            tags: ['user', 'restauration']
        );

        return $this->sendResponse(
            new UserResource($user),
            'Utilisateur restauré avec succès.'
        );
    }

    /**
     * Permanently delete a user.
     */
    public function forceDelete(int $id): JsonResponse
    {
        $user = User::withTrashed()->findOrFail($id);

        $this->authorize('forceDelete', $user);

        AuditLogger::log(
            'user.force_deleted',
            "Suppression définitive du compte utilisateur {$user->full_name} ({$user->email})",
            $user,
            tags: ['user', 'suppression_definitive']
        );

        $user->forceDelete();

        return $this->sendResponse([], 'Utilisateur supprimé définitivement.');
    }

    /**
     * Get user activity summary and audit log trail.
     */
    public function activity(string $uuid): JsonResponse
    {
        $user = User::where('uuid', $uuid)->firstOrFail();

        $this->authorize('view', $user);

        $totalRides = $user->rides()->count();
        $completedRides = $user->rides()->where('status', 'completed')->count();
        $totalSpent = $user->payments()->where('status', 'completed')->sum('amount');
        $lastLogin = $user->last_login_at;
        $accountAge = $user->created_at->diffInDays(now());

        // Get audit logs performed BY this user
        $auditLogs = AuditLog::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(40)
            ->get();

        return $this->sendResponse([
            'user_id' => $user->id,
            'total_rides' => $totalRides,
            'completed_rides' => $completedRides,
            'cancelled_rides' => $user->rides()
                ->whereIn('status', ['cancelled_by_customer', 'cancelled_by_driver', 'cancelled_by_admin'])
                ->count(),
            'total_spent' => round($totalSpent, 2),
            'average_spent_per_ride' => $completedRides > 0 ? round($totalSpent / $completedRides, 2) : 0,
            'last_login' => $lastLogin?->toIso8601String(),
            'account_age_days' => $accountAge,
            'is_active' => $user->is_active,
            'is_verified' => ! is_null($user->email_verified_at),
            'audit_logs' => \App\Http\Resources\AuditLogResource::collection($auditLogs),
        ], 'Activité de l\'utilisateur récupérée avec succès.');
    }

    /**
     * A staff account created by a Développeur with role A, B or D can only
     * be switched on by an Administrator (safeguard, vtc_spec.md §8.2).
     */
    private function refusePendingActivation(User $user, Request $request): ?JsonResponse
    {
        if (! ($user->metadata['pending_admin_activation'] ?? false)) {
            return null;
        }

        if (AdminRoles::roleOf($request->user()) === 'admin') {
            return null;
        }

        return $this->sendError('Ce compte doit être activé par un Administrateur.', [], 403);
    }
}
