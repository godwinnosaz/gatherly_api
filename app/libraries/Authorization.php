<?php

class Authorization
{
    public const PLATFORM_ROLE_OWNER = 'platform_owner';
    public const PLATFORM_ROLE_ADMIN = 'platform_admin';

    public const PLATFORM_ROLES = [
        self::PLATFORM_ROLE_OWNER,
        self::PLATFORM_ROLE_ADMIN,
    ];

    public const PLATFORM_PERMISSIONS = [
        'platform.overview.read',
        'platform.organizations.read',
        'platform.organizations.suspend',
        'platform.organizations.reactivate',
        'platform.billing.read',
        'platform.entitlements.manage',
        'platform.admins.read',
        'platform.admins.manage',
        'platform.audit.read',
        'platform.diagnostics.read',
        'platform.support.read',
        'platform.support.manage',
        // Compatibility alias for existing entitlement management
        'entitlements.enterprise.manage',
    ];

    private static $rolesByAction = [
        'tenants.create_fellowship' => ['fellowship_coordinator'],
        'organization.onboarding.manage' => ['super_admin', 'fellowship_admin'],
        'branches.manage' => ['super_admin', 'fellowship_admin'],
        'branches.assign' => ['super_admin', 'fellowship_admin', 'fellowship_coordinator'],
        'branches.invite_admin' => ['super_admin'],
        'coordinators.manage' => ['super_admin'],
        'coordinators.view' => ['super_admin', 'pastor', 'fellowship_coordinator'],
        'network.overview' => ['super_admin', 'pastor', 'fellowship_coordinator'],
        'members.create' => ['fellowship_admin', 'super_admin'],
        'members.update' => ['fellowship_admin', 'super_admin'],
        'members.delete' => ['super_admin'],
        'members.sms.send' => ['super_admin', 'pastor', 'fellowship_admin', 'department_leader'],
        'members.email.send' => ['super_admin', 'pastor', 'fellowship_admin', 'department_leader', 'fellowship_coordinator'],
        'members.email.view' => ['super_admin', 'pastor', 'fellowship_admin', 'department_leader', 'fellowship_coordinator'],
        'members.mail.send' => ['super_admin', 'pastor', 'fellowship_admin', 'department_leader', 'fellowship_coordinator'],
        'members.sms.configure' => ['super_admin', 'fellowship_admin'],
        'members.followups.view' => ['super_admin', 'pastor', 'fellowship_admin', 'department_leader'],
        'members.followups.create' => ['super_admin', 'pastor', 'fellowship_admin'],
        'members.followups.update' => ['super_admin', 'pastor', 'fellowship_admin'],
        'members.followups.delete' => ['super_admin', 'fellowship_admin'],
        'members.followups.execute' => ['super_admin', 'pastor', 'fellowship_admin', 'department_leader'],
        'attendance.create' => ['super_admin', 'pastor', 'fellowship_admin', 'president', 'secretary', 'department_leader'],
        'attendance.mark' => ['super_admin', 'pastor', 'fellowship_admin', 'president', 'secretary', 'department_leader'],
        'events.create' => ['super_admin', 'pastor', 'fellowship_admin'],
        'events.checkin' => ['super_admin', 'fellowship_admin', 'department_leader'],
        'finance.transaction.create' => ['super_admin', 'pastor', 'fellowship_admin', 'finance_officer'],
        'finance.account.manage' => ['super_admin', 'pastor', 'fellowship_admin', 'president', 'finance_officer'],
        'budget.create' => ['super_admin', 'pastor', 'fellowship_admin', 'president', 'secretary', 'finance_officer', 'unit_head', 'department_leader'],
        'budget.review' => ['secretary', 'fellowship_admin', 'super_admin'],
        'budget.approve' => ['president', 'super_admin'],
        'approval.return' => ['secretary', 'fellowship_admin', 'super_admin', 'president'],
        'billing.view' => ['super_admin', 'pastor', 'fellowship_admin', 'fellowship_coordinator', 'platform_admin'],
        'billing.manage' => ['super_admin', 'fellowship_admin', 'platform_admin'],
        'billing.network.manage' => ['super_admin', 'fellowship_coordinator', 'platform_admin'],
        'regions.view' => ['super_admin', 'pastor', 'fellowship_coordinator', 'platform_admin'],
        'regions.manage' => ['super_admin', 'pastor', 'platform_admin'],
        'regions.assign_supervisor' => ['super_admin', 'pastor', 'platform_admin'],
        'entitlements.enterprise.manage' => ['platform_admin', 'platform_owner'],
    ];

    public static function can($role, $action)
    {
        return isset(self::$rolesByAction[$action]) && in_array($role, self::$rolesByAction[$action], true);
    }

    public static function isPlatformPermission($permission)
    {
        return in_array($permission, self::PLATFORM_PERMISSIONS, true);
    }

    public static function isPlatformRole($role)
    {
        return in_array($role, self::PLATFORM_ROLES, true);
    }

    public static function platformCan($platformRole, $permission, array $grantedPermissions = [])
    {
        // Platform owner has comprehensive privileges over all recognized platform actions
        if ($platformRole === self::PLATFORM_ROLE_OWNER) {
            return self::isPlatformPermission($permission);
        }

        // Ordinary platform administrators only have explicitly granted permissions
        if ($platformRole === self::PLATFORM_ROLE_ADMIN) {
            // Check direct match
            if (in_array($permission, $grantedPermissions, true)) {
                return true;
            }
            // Check enterprise alias compatibility
            if ($permission === 'entitlements.enterprise.manage' && in_array('platform.entitlements.manage', $grantedPermissions, true)) {
                return true;
            }
            if ($permission === 'platform.entitlements.manage' && in_array('entitlements.enterprise.manage', $grantedPermissions, true)) {
                return true;
            }
            return false;
        }

        // Customer tenant roles (super_admin, pastor, etc.) NEVER receive platform permissions!
        return false;
    }

    public static function normalizeEmail($email)
    {
        return strtolower(trim((string) $email));
    }

    public static function canRemoveRoleAssignment($tenantAdmins, $actorUserId, $targetUserId, $roleName)
    {
        $normalizedRole = trim((string) $roleName);
        if ($normalizedRole === '') {
            return false;
        }

        if ((string) $actorUserId === (string) $targetUserId) {
            return false;
        }

        if (!in_array($normalizedRole, ['super_admin', 'fellowship_admin'], true)) {
            return true;
        }

        if (!is_array($tenantAdmins)) {
            return true;
        }

        $remainingAdmins = [];
        foreach ($tenantAdmins as $userRecord) {
            $adminUserId = null;
            $adminRole = null;

            if (is_object($userRecord)) {
                $adminUserId = $userRecord->user_id ?? $userRecord->id ?? null;
                $adminRole = $userRecord->role ?? null;
            } elseif (is_array($userRecord)) {
                $adminUserId = $userRecord['user_id'] ?? $userRecord['id'] ?? null;
                $adminRole = $userRecord['role'] ?? null;
            }

            if ($adminUserId === null || $adminRole === null) {
                continue;
            }

            if ((string) $adminUserId === (string) $targetUserId) {
                continue;
            }

            if (in_array($adminRole, ['super_admin', 'fellowship_admin'], true)) {
                $remainingAdmins[] = (string) $adminUserId;
            }
        }

        return count($remainingAdmins) > 0;
    }

    public static function rolesFor($action)
    {
        return self::$rolesByAction[$action] ?? [];
    }

    public static function canAccessRegion($role, $userTenantId, $regionTenantId, $hasActiveRegionalAssignment)
    {
        if (!self::tenantOwnsResource($userTenantId, $regionTenantId)) {
            return false;
        }

        if (self::canAccessAllTenantBranches($role)) {
            return true;
        }

        return $hasActiveRegionalAssignment === true;
    }

    public static function canAccessBranch($role, $userTenantId, $branchTenantId, $hasActiveAssignment)
    {
        if (!self::tenantOwnsResource($userTenantId, $branchTenantId)) {
            return false;
        }

        if (self::canAccessAllTenantBranches($role)) {
            return true;
        }

        return $hasActiveAssignment === true;
    }

    public static function canAccessMemberBranches($role, array $accessibleBranchIds, array $memberBranchIds)
    {
        if (self::canAccessAllTenantBranches($role)) {
            return true;
        }

        if ($memberBranchIds === []) {
            return false;
        }

        $accessible = [];
        foreach ($accessibleBranchIds as $branchId) {
            if (!is_string($branchId) && !is_int($branchId)) {
                continue;
            }
            $branchId = trim((string) $branchId);
            if ($branchId !== '') {
                $accessible[$branchId] = true;
            }
        }

        foreach ($memberBranchIds as $branchId) {
            if (!is_string($branchId) && !is_int($branchId)) {
                return false;
            }
            $branchId = trim((string) $branchId);
            if ($branchId === '' || !isset($accessible[$branchId])) {
                return false;
            }
        }

        return true;
    }

    public static function tenantOwnsResource($authenticatedTenantId, $resourceTenantId)
    {
        return (string) $authenticatedTenantId !== ''
            && (string) $authenticatedTenantId === (string) $resourceTenantId;
    }

    public static function canAccessAllTenantBranches($role)
    {
        return in_array($role, ['platform_admin', 'super_admin', 'pastor'], true);
    }
}
