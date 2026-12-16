<?php

namespace App\Support;

use App\Models\User;

/**
 * The six staff roles of the platform (vtc_spec.md §8.2, decision Q4) and
 * what each may reach. Stored in users.metadata.employee_role; an admin user
 * without one is an Administrator, so existing admins keep full access.
 *
 *   A admin            Administrateur — everything
 *   B director         Directeur — all but development, security, accounting
 *   C developer        Développeur — the whole platform
 *   D accounting       Service comptable — pricing, payments, refunds, claims, payouts
 *   E network_manager  Responsable réseau — image, rides, quotes, documents, blocking
 *   F employee         Employé — rides, simulations, documents, client & driver accounts
 *                      (narrowed further by metadata.allowed_menus when set)
 */
final class AdminRoles
{
    public const ROLES = [
        'admin' => 'Administrateur',
        'director' => 'Directeur',
        'developer' => 'Développeur',
        'accounting' => 'Service comptable',
        'network_manager' => 'Responsable réseau',
        'employee' => 'Employé',
    ];

    /** Every admin area; `staff` is managing staff accounts. */
    public const AREAS = [
        'dashboard', 'users', 'staff', 'simulations', 'rides', 'verifications', 'pricing', 'payments',
        'ledgers', 'payouts', 'promo_codes', 'violations', 'content', 'audit', 'settings', 'system',
        'compliance', 'activity', 'vtc_ops', 'vtc_config', 'vtc_finance',
    ];

    private const ROLE_AREAS = [
        'admin' => self::AREAS,
        'developer' => self::AREAS,
        // No development (settings, system), cyber-security (audit) or accounting pages.
        'director' => [
            'dashboard', 'users', 'staff', 'simulations', 'rides', 'verifications', 'pricing', 'promo_codes',
            'violations', 'content', 'compliance', 'activity', 'vtc_ops', 'vtc_config',
        ],
        'accounting' => [
            'dashboard', 'staff', 'pricing', 'payments', 'ledgers', 'payouts', 'promo_codes', 'activity',
            'vtc_config', 'vtc_finance',
        ],
        'network_manager' => [
            'dashboard', 'staff', 'simulations', 'rides', 'verifications', 'promo_codes', 'violations',
            'content', 'compliance', 'activity', 'vtc_ops',
        ],
        'employee' => [
            'dashboard', 'users', 'simulations', 'rides', 'verifications', 'violations', 'compliance', 'vtc_ops',
        ],
    ];

    /**
     * Staff-account rights: actor role => target role => allowed actions
     * (c = create, r = read, u = update, d = delete). Spec §8.2 matrix.
     */
    private const MATRIX = [
        'admin' => ['admin' => 'crud', 'director' => 'crud', 'developer' => 'crud', 'accounting' => 'crud', 'network_manager' => 'crud', 'employee' => 'crud'],
        'director' => ['admin' => 'r', 'director' => 'r', 'developer' => 'crud', 'accounting' => 'crud', 'network_manager' => 'crud', 'employee' => 'crud'],
        // Developer may create A / B / D accounts, but they start inactive
        // until an Administrator activates them (safeguard accepted).
        'developer' => ['admin' => 'cr', 'director' => 'cr', 'developer' => 'crud', 'accounting' => 'cr', 'network_manager' => 'crud', 'employee' => 'crud'],
        'accounting' => ['developer' => 'r', 'accounting' => 'r', 'network_manager' => 'r', 'employee' => 'r'],
        'network_manager' => ['developer' => 'r', 'accounting' => 'r', 'network_manager' => 'r', 'employee' => 'r'],
        'employee' => [],
    ];

    /** Roles whose accounts, when created by a developer, need an Administrator's activation. */
    public const NEEDS_ADMIN_ACTIVATION_WHEN_CREATED_BY_DEVELOPER = ['admin', 'director', 'accounting'];

    /** Old allowed_menus ids (AdminLayout) → areas, for role F. */
    private const MENU_AREAS = [
        'tableau-de-bord' => ['dashboard'],
        'utilisateurs' => ['users'],
        'simulations' => ['simulations'],
        'courses' => ['rides'],
        'verifications' => ['verifications'],
        'tarification' => ['pricing'],
        'paiements' => ['payments'],
        'comptes-chauffeurs' => ['ledgers'],
        'comptes-societes' => ['ledgers'],
        'codes-promo' => ['promo_codes'],
        'pv' => ['violations'],
        'vtc' => ['vtc_ops'],
        'conformite' => ['compliance'],
        'versements' => ['payouts'],
        'activites' => ['activity'],
    ];

    public static function roleOf(?User $user): ?string
    {
        if (! $user || ! $user->isAdmin()) {
            return null;
        }

        $role = $user->metadata['employee_role'] ?? 'admin';

        return array_key_exists($role, self::ROLES) ? $role : 'employee';
    }

    /**
     * @return string[]
     */
    public static function areasFor(User $user): array
    {
        $role = self::roleOf($user);
        if (! $role) {
            return [];
        }

        $areas = self::ROLE_AREAS[$role];

        // An employee keeps the menus he was given before the roles existed.
        if ($role === 'employee') {
            $menus = $user->metadata['allowed_menus'] ?? [];
            if ($menus && ! in_array('*', $menus, true)) {
                $fromMenus = collect($menus)->flatMap(fn ($id) => self::MENU_AREAS[$id] ?? [])->unique()->all();
                $areas = array_values(array_intersect($areas, array_merge($fromMenus, ['dashboard'])));
            }
        }

        return $areas;
    }

    public static function canAccess(User $user, string $area): bool
    {
        return in_array($area, self::areasFor($user), true);
    }

    /**
     * @param  'c'|'r'|'u'|'d'  $action
     */
    public static function canManage(User $actor, string $targetRole, string $action): bool
    {
        $role = self::roleOf($actor);

        return $role !== null && str_contains(self::MATRIX[$role][$targetRole] ?? '', $action);
    }

    /**
     * Roles this user may create staff accounts with.
     *
     * @return string[]
     */
    public static function creatableRoles(User $actor): array
    {
        return array_values(array_filter(array_keys(self::ROLES), fn ($r) => self::canManage($actor, $r, 'c')));
    }

    /**
     * The admin area an /api/admin/* path belongs to.
     */
    public static function areaForPath(string $path): ?string
    {
        $segments = explode('/', trim(preg_replace('#^api/admin/?#', '', ltrim($path, '/')), '/'));
        [$first, $second] = [$segments[0] ?? '', $segments[1] ?? ''];

        if ($first === 'vtc') {
            return match ($second) {
                'categories', 'brand-supplements', 'flat-rates', 'zones', 'price-adjustments' => 'vtc_config',
                'claims', 'client-charges' => 'vtc_finance',
                default => 'vtc_ops',
            };
        }

        return match ($first) {
            'driver-verification', 'company-verification' => 'verifications',
            'driver-ledger', 'company-ledger' => 'ledgers',
            'violations' => 'violations',
            'payments' => 'payments',
            'pricing-rules', 'prix', 'retour-chauffeur' => 'pricing',
            'users' => 'users',
            'employees', 'staff' => 'staff',
            'simulations' => 'simulations',
            'statistics' => 'dashboard',
            'audit-logs' => 'audit',
            'settings' => 'settings',
            'content' => 'content',
            'promo-codes' => 'promo_codes',
            'system' => 'system',
            'compliance' => 'compliance',
            'payout-batches' => 'payouts',
            'activity' => 'activity',
            'me' => 'dashboard',
            default => null,
        };
    }
}
