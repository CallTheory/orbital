<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The built-in `manager` platform role: runs the business — clients,
 * staff, orchestrations, AI agents, call history — but not the
 * technician's tools (trunks, Platform/Telephony Settings, failover,
 * system tooling, roles).
 *
 * Screen access comes from User::canManagePlatform(); these
 * permissions cover the permission-checked pieces (softphone, call
 * log export, …). Super admins can adjust them in Platform → Roles.
 */
final class ManagerRole
{
    public const COLOR = '#8b5cf6'; // violet-500

    /** Permission prefixes a manager does NOT get by default. */
    public const EXCLUDED_PREFIXES = ['sip_trunk.', 'tooling.', 'platform.', 'portal.'];

    /**
     * Create the role if it's missing and, when it was just created,
     * give it the default permission set. An existing role's
     * permissions are left alone so a super admin's edits stick.
     */
    public static function ensure(): Role
    {
        $registrar = app(PermissionRegistrar::class);
        $originalTeamId = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId(null);

        try {
            $role = Role::firstOrCreate(
                ['name' => User::ROLE_MANAGER, 'guard_name' => 'web', 'team_id' => null],
                ['color' => self::COLOR],
            );
            if (! $role->color) {
                $role->update(['color' => self::COLOR]);
            }

            if ($role->wasRecentlyCreated || $role->permissions()->doesntExist()) {
                $role->syncPermissions(self::defaultPermissions());
            }

            return $role;
        } finally {
            $registrar->setPermissionsTeamId($originalTeamId);
            $registrar->forgetCachedPermissions();
        }
    }

    /**
     * @return Collection<int, Permission>
     */
    public static function defaultPermissions(): Collection
    {
        return Permission::query()
            ->where('guard_name', 'web')
            ->get()
            ->reject(fn (Permission $p) => self::isExcluded($p->name))
            ->values();
    }

    public static function isExcluded(string $permission): bool
    {
        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if (str_starts_with($permission, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
