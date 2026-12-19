<?php

/**
 * Tenant-scoped dynamic RBAC.
 *
 * Tenant role assignments and permissions are resolved from persisted records;
 * request payloads and legacy users.role values are never treated as authority.
 */
class RolePermissionService
{
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db ?: new Database();
    }


    public function ensureTenantRoleTemplates(string $tenantId): void
    {
        $templates = [
            ['super_admin', 'Super Admin', 'Full church administration and role authority', 'admin'],
            ['pastor', 'Pastor', 'Pastoral oversight and organization-wide visibility', 'pastoral'],
            ['fellowship_admin', 'Fellowship Admin', 'Church operations and administration', 'admin'],
            ['president', 'President', 'Leadership review and approval responsibilities', 'leadership'],
            ['secretary', 'Secretary', 'Records, attendance and approval workflows', 'administration'],
            ['finance_officer', 'Finance Officer', 'Financial operations and reporting', 'finance'],
            ['unit_head', 'Unit Head', 'Unit-level budget and activity responsibilities', 'department'],
            ['department_leader', 'Department Leader', 'Department-scoped people and activity management', 'department'],
            ['member', 'Member', 'Standard member workspace', 'member'],
            ['fellowship_coordinator', 'Fellowship Coordinator', 'Legacy network coordination role', 'network'],
            ['regional_supervisor', 'Regional Supervisor', 'Oversees only the regions assigned by the church Super Admin', 'network'],
        ];

        foreach ($templates as [$key, $name, $description, $dashboard]) {
            $this->db->query("
                INSERT IGNORE INTO tenant_roles
                    (tenant_id, role_key, name, description, dashboard_key, is_system, is_active)
                VALUES (:tenant_id, :role_key, :name, :description, :dashboard_key, 1, 1)
            ");
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':role_key', $key);
            $this->db->bind(':name', $name);
            $this->db->bind(':description', $description);
            $this->db->bind(':dashboard_key', $dashboard);
            $this->db->execute();
            $roleWasCreated = $this->db->rowCount() === 1;

            $this->db->query("
                SELECT role_id FROM tenant_roles
                WHERE tenant_id = :tenant_id AND role_key = :role_key LIMIT 1
            ");
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':role_key', $key);
            $tenantRole = $this->db->single();
            if (!$tenantRole) {
                throw new RuntimeException('Unable to provision tenant role template: ' . $key);
            }

            if ($key === 'super_admin') {
                $this->db->query("
                    INSERT IGNORE INTO tenant_role_permissions (tenant_id, role_id, permission_id)
                    SELECT :tenant_id, :role_id, permission_id
                    FROM permissions
                    WHERE permission_key NOT LIKE 'platform.%' AND permission_key <> 'entitlements.enterprise.manage' AND permission_key <> 'tenants.create_fellowship'
                ");
                // Tenant permissions are isolated by the catalogue allowlist, not by role names.
                $this->db->bind(':tenant_id', $tenantId);
                $this->db->bind(':role_id', (int) $tenantRole->role_id);
                $this->db->execute();
                continue;
            }

            // Seed only newly-created templates from this application's fixed policy.
            // Never copy another tenant's role permissions: those may be customized.
            if ($roleWasCreated) {
                $this->seedDefaultRolePermissions($tenantId, (int) $tenantRole->role_id, $key);
            }
        }
    }

    private function seedDefaultRolePermissions(string $tenantId, int $roleId, string $roleKey): void
    {
        $defaults = [
            'pastor' => [
                'coordinators.view', 'network.overview', 'members.sms.send',
                'members.email.send', 'members.email.view', 'members.mail.send',
                'members.followups.view', 'members.followups.create', 'members.followups.update',
                'members.followups.execute', 'attendance.create', 'attendance.mark',
                'events.create', 'finance.transaction.create', 'finance.account.manage',
                'budget.create', 'billing.view', 'regions.view', 'regions.manage',
                'regions.assign_supervisor', 'members.view', 'events.view', 'attendance.view',
                'finance.view', 'reports.view', 'branches.view', 'departments.view'
            ],
            'fellowship_admin' => [
                'organization.onboarding.manage', 'branches.manage', 'branches.assign',
                'members.create', 'members.update', 'members.sms.send', 'members.email.send',
                'members.email.view', 'members.mail.send', 'members.sms.configure',
                'members.followups.view', 'members.followups.create', 'members.followups.update',
                'members.followups.delete', 'members.followups.execute', 'attendance.create',
                'attendance.mark', 'events.create', 'events.checkin', 'finance.transaction.create',
                'finance.account.manage', 'budget.create', 'budget.review', 'approval.return',
                'billing.view', 'billing.manage', 'members.view', 'finance.view', 'branches.view'
            ],
            'president' => [
                'attendance.create', 'attendance.mark', 'finance.account.manage',
                'budget.create', 'budget.approve', 'approval.return',
                'members.view', 'finance.view', 'branches.view'
            ],
            'secretary' => [
                'attendance.create', 'attendance.mark', 'budget.create', 'budget.review',
                'approval.return', 'members.view', 'branches.view'
            ],
            'finance_officer' => [
                'finance.transaction.create', 'finance.account.manage', 'budget.create', 'finance.view'
            ],
            'unit_head' => ['budget.create'],
            'department_leader' => [
                'members.sms.send', 'members.email.send', 'members.email.view', 'members.mail.send',
                'members.followups.view', 'members.followups.execute', 'attendance.create',
                'attendance.mark', 'events.checkin', 'budget.create', 'members.view', 'branches.view'
            ],
            'fellowship_coordinator' => [
                'tenants.create_fellowship', 'branches.assign',
                'coordinators.view', 'network.overview', 'members.email.send',
                'members.email.view', 'members.mail.send', 'billing.view',
                'billing.network.manage', 'regions.view', 'branches.view'
            ],
            'regional_supervisor' => [
                'regions.view', 'network.overview', 'branches.assign', 'members.create',
                'members.update', 'members.followups.view', 'members.view', 'branches.view'
            ],
            'member' => []
        ];

        $permissionKeys = $defaults[$roleKey] ?? [];
        if ($permissionKeys === []) {
            return;
        }

        $placeholders = [];
        foreach (array_values(array_unique($permissionKeys)) as $index => $permissionKey) {
            $placeholders[] = ':permission_' . $index;
        }

        $this->db->query("
            INSERT IGNORE INTO tenant_role_permissions (tenant_id, role_id, permission_id)
            SELECT :tenant_id, :role_id, permission_id
            FROM permissions
            WHERE permission_key IN (" . implode(', ', $placeholders) . ")
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':role_id', $roleId);
        foreach (array_values(array_unique($permissionKeys)) as $index => $permissionKey) {
            $this->db->bind(':permission_' . $index, $permissionKey);
        }
        $this->db->execute();
    }

    public function ensureSuperAdminAssignment(string $tenantId, string $userId): int
    {
        $this->ensureTenantRoleTemplates($tenantId);
        $this->db->query("
            SELECT role_id FROM tenant_roles
            WHERE tenant_id = :tenant_id AND role_key = 'super_admin' AND is_active = 1
            LIMIT 1
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $role = $this->db->single();
        if (!$role) {
            throw new RuntimeException('Tenant Super Admin role is unavailable');
        }

        $this->db->query("
            INSERT INTO user_role_assignments
                (tenant_id, user_id, role_id, scope_type, scope_id, status, assigned_at)
            VALUES (:tenant_id, :user_id, :role_id, 'tenant', '', 'active', NOW())
            ON DUPLICATE KEY UPDATE status = 'active', revoked_at = NULL, assigned_at = NOW()
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':user_id', $userId);
        $this->db->bind(':role_id', (int) $role->role_id);
        $this->db->execute();

        $this->db->query("
            SELECT assignment_id FROM user_role_assignments
            WHERE tenant_id = :tenant_id AND user_id = :user_id
              AND role_id = :role_id AND scope_type = 'tenant' AND scope_id = ''
              AND status = 'active'
            LIMIT 1
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':user_id', $userId);
        $this->db->bind(':role_id', (int) $role->role_id);
        $assignment = $this->db->single();
        if (!$assignment) {
            throw new RuntimeException('Unable to create Super Admin role assignment');
        }
        return (int) $assignment->assignment_id;
    }

    public function getUserAssignments(string $tenantId, string $userId, bool $activeOnly = true): array
    {
        $sql = "
            SELECT ura.assignment_id, ura.tenant_id, ura.user_id, ura.scope_type, ura.scope_id, ura.status,
                   ura.assigned_at, tr.role_id, tr.role_key, tr.name AS role_name,
                   tr.description, tr.dashboard_key, tr.is_system,
                   CASE
                       WHEN ura.scope_type = 'tenant' THEN 'All branches'
                       WHEN ura.scope_type = 'tenant_restricted' THEN 'Organization workspace'
                       WHEN ura.scope_type = 'branch' THEN (
                           SELECT b.name FROM branches b
                           WHERE b.tenant_id = ura.tenant_id AND b.branch_id = ura.scope_id LIMIT 1
                       )
                       WHEN ura.scope_type = 'region' THEN (
                           SELECT r.name FROM regions r
                           WHERE r.tenant_id = ura.tenant_id AND r.region_id = ura.scope_id LIMIT 1
                       )
                       ELSE 'Limited access'
                   END AS scope_name
            FROM user_role_assignments ura
            INNER JOIN tenant_roles tr
                ON tr.role_id = ura.role_id AND tr.tenant_id = ura.tenant_id
            WHERE ura.tenant_id = :tenant_id AND ura.user_id = :user_id
        ";
        if ($activeOnly) {
            $sql .= " AND ura.status = 'active' AND tr.is_active = 1";
        }
        $sql .= " ORDER BY tr.role_key ASC, ura.scope_type ASC, ura.scope_id ASC";
        $this->db->query($sql);
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':user_id', $userId);
        $assignments = $this->db->resultSet() ?: [];
        $validAssignments = [];

        foreach ($assignments as $assignment) {
            $assignment->assignment_id = (int) $assignment->assignment_id;
            $assignment->role_id = (int) $assignment->role_id;
            if (!$this->scopeIsValid($assignment)) {
                continue;
            }
            $assignment->permissions = $this->getAssignmentPermissions(
                $tenantId,
                (int) $assignment->role_id
            );
            $validAssignments[] = $assignment;
        }
        return $validAssignments;
    }

    public function getAssignment(string $tenantId, string $userId, int $assignmentId): ?object
    {
        $this->db->query("
            SELECT ura.assignment_id, ura.tenant_id, ura.user_id, ura.scope_type,
                   ura.scope_id, ura.status, tr.role_id, tr.role_key, tr.name AS role_name,
                   tr.description, tr.dashboard_key, tr.is_system
            FROM user_role_assignments ura
            INNER JOIN tenant_roles tr
                ON tr.role_id = ura.role_id AND tr.tenant_id = ura.tenant_id
            WHERE ura.assignment_id = :assignment_id
              AND ura.tenant_id = :tenant_id
              AND ura.user_id = :user_id
              AND ura.status = 'active' AND tr.is_active = 1
            LIMIT 1
        ");
        $this->db->bind(':assignment_id', $assignmentId);
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':user_id', $userId);
        $assignment = $this->db->single();
        if (!$assignment || !$this->scopeIsValid($assignment)) {
            return null;
        }
        $assignment->assignment_id = (int) $assignment->assignment_id;
        $assignment->role_id = (int) $assignment->role_id;
        $assignment->permissions = $this->getAssignmentPermissions($tenantId, (int) $assignment->role_id);
        return $assignment;
    }

    public function getSessionAssignment(string $sessionId, string $tenantId, string $userId): ?object
    {
        $this->db->query("
            SELECT active_role_assignment_id
            FROM sessions
            WHERE session_id = :session_id AND auth_scope = 'tenant'
              AND tenant_id = :tenant_id AND user_id = :user_id
              AND revoked_at IS NULL AND expires_at > NOW()
            LIMIT 1
        ");
        $this->db->bind(':session_id', $sessionId);
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':user_id', $userId);
        $session = $this->db->single();
        if (!$session || empty($session->active_role_assignment_id)) {
            return null;
        }
        return $this->getAssignment($tenantId, $userId, (int) $session->active_role_assignment_id);
    }

    public function getAssignmentPermissions(string $tenantId, int $roleId): array
    {
        $this->db->query("
            SELECT p.permission_key
            FROM tenant_role_permissions trp
            INNER JOIN permissions p ON p.permission_id = trp.permission_id
            INNER JOIN tenant_roles tr ON tr.role_id = trp.role_id AND tr.tenant_id = trp.tenant_id
            WHERE trp.tenant_id = :tenant_id AND trp.role_id = :role_id
              AND tr.is_active = 1
            ORDER BY p.permission_key ASC
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':role_id', $roleId);
        return array_values(array_map(
            static fn($row) => (string) $row->permission_key,
            $this->db->resultSet() ?: []
        ));
    }

    public function hasPermission(?object $assignment, string $permission): bool
    {
        if (!$assignment || ($assignment->status ?? null) !== 'active') {
            return false;
        }
        // Super Admin authority is server-defined and cannot be delegated by editing role permissions.
        if (($assignment->role_key ?? null) === 'super_admin') {
            return $permission !== 'tenants.create_fellowship'
                && !Authorization::isPlatformPermission($permission);
        }
        if (Authorization::isPlatformPermission($permission)) {
            return false;
        }
        return in_array($permission, $assignment->permissions ?? [], true);
    }

    public function setActiveAssignment(
        string $sessionId,
        string $tenantId,
        string $userId,
        int $assignmentId
    ): ?object {
        $assignment = $this->getAssignment($tenantId, $userId, $assignmentId);
        if (!$assignment || !$this->scopeIsValid($assignment)) {
            return null;
        }

        $this->db->query("
            UPDATE sessions
            SET active_role_assignment_id = :assignment_id
            WHERE session_id = :session_id AND auth_scope = 'tenant'
              AND tenant_id = :tenant_id AND user_id = :user_id
              AND revoked_at IS NULL AND expires_at > NOW()
        ");
        $this->db->bind(':assignment_id', $assignmentId);
        $this->db->bind(':session_id', $sessionId);
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':user_id', $userId);
        if (!$this->db->execute() || $this->db->rowCount() !== 1) {
            return null;
        }
        return $assignment;
    }


    public function getTenantRoleById(string $tenantId, int $roleId): ?object
    {
        $this->db->query("
            SELECT role_id, tenant_id, role_key, name, description, dashboard_key, is_system, is_active
            FROM tenant_roles
            WHERE tenant_id = :tenant_id AND role_id = :role_id
            LIMIT 1
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':role_id', $roleId);
        $role = $this->db->single();
        return $role ?: null;
    }

    public function getTenantRoleByKey(string $tenantId, string $roleKey): ?object
    {
        $this->db->query("
            SELECT role_id, tenant_id, role_key, name, description, dashboard_key, is_system, is_active
            FROM tenant_roles
            WHERE tenant_id = :tenant_id AND role_key = :role_key
            LIMIT 1
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':role_key', $roleKey);
        $role = $this->db->single();
        return $role ?: null;
    }

    public function listTenantAssignments(string $tenantId): array
    {
        $this->db->query("
            SELECT ura.assignment_id, ura.user_id, u.email, u.name AS user_name,
                   tr.role_id, tr.role_key, tr.name AS role_name,
                   ura.scope_type, ura.scope_id, ura.status, ura.assigned_at,
                   CASE
                       WHEN ura.scope_type = 'tenant' THEN 'All branches'
                       WHEN ura.scope_type = 'tenant_restricted' THEN 'Organization workspace'
                       WHEN ura.scope_type = 'branch' THEN (
                           SELECT b.name FROM branches b
                           WHERE b.tenant_id = ura.tenant_id AND b.branch_id = ura.scope_id LIMIT 1
                       )
                       WHEN ura.scope_type = 'region' THEN (
                           SELECT r.name FROM regions r
                           WHERE r.tenant_id = ura.tenant_id AND r.region_id = ura.scope_id LIMIT 1
                       )
                       ELSE 'Limited access'
                   END AS scope_name
            FROM user_role_assignments ura
            INNER JOIN tenant_roles tr
                ON tr.role_id = ura.role_id AND tr.tenant_id = ura.tenant_id
            INNER JOIN users u
                ON u.user_id = ura.user_id AND u.tenant_id = ura.tenant_id
            WHERE ura.tenant_id = :tenant_id AND ura.status = 'active'
            ORDER BY ura.assigned_at DESC, u.email ASC
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $assignments = $this->db->resultSet() ?: [];
        foreach ($assignments as $assignment) {
            $assignment->assignment_id = (int) $assignment->assignment_id;
            $assignment->role_id = (int) $assignment->role_id;
        }
        return $assignments;
    }

    public function listTenantRoles(string $tenantId): array
    {
        $this->db->query("
            SELECT tr.role_id, tr.role_key, tr.name, tr.description, tr.dashboard_key,
                   tr.is_system, tr.is_active, COUNT(DISTINCT ura.assignment_id) AS assigned_users
            FROM tenant_roles tr
            LEFT JOIN user_role_assignments ura
                ON ura.role_id = tr.role_id AND ura.tenant_id = tr.tenant_id AND ura.status = 'active'
            WHERE tr.tenant_id = :tenant_id
            GROUP BY tr.role_id
            ORDER BY tr.is_system DESC, tr.name ASC
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $roles = $this->db->resultSet() ?: [];
        foreach ($roles as $role) {
            $role->role_id = (int) $role->role_id;
            $role->assigned_users = (int) $role->assigned_users;
            $role->is_system = (int) $role->is_system;
            $role->is_active = (int) $role->is_active;
            $this->db->query("
                SELECT p.permission_key
                FROM tenant_role_permissions trp
                INNER JOIN permissions p ON p.permission_id = trp.permission_id
                WHERE trp.tenant_id = :tenant_id AND trp.role_id = :role_id
                ORDER BY p.permission_key ASC
            ");
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':role_id', (int) $role->role_id);
            $role->permissions = array_map(static fn($row) => $row->permission_key, $this->db->resultSet() ?: []);
        }
        return $roles;
    }

    public function createRole(
        string $tenantId,
        string $actorUserId,
        int $actorAssignmentId,
        string $name,
        string $description,
        string $dashboardKey,
        array $permissionKeys
    ): int {
        $actor = $this->getAssignment($tenantId, $actorUserId, $actorAssignmentId);
        if (!$this->hasPermission($actor, 'roles.manage') || ($actor->role_key ?? null) !== 'super_admin') {
            throw new DomainException('Only this church\'s Super Admin can create roles');
        }
        $name = trim($name);
        $description = trim($description);
        $dashboardKey = trim($dashboardKey);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('Role name is required and must be 100 characters or fewer');
        }
        $dashboardKeys = ['general', 'admin', 'pastoral', 'leadership', 'administration', 'finance', 'department', 'member', 'network'];
        if (!in_array($dashboardKey, $dashboardKeys, true)) {
            throw new InvalidArgumentException('Unsupported dashboard template');
        }
        $roleKey = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '_', $name), '_'));
        if ($roleKey === '' || strlen($roleKey) > 64 || in_array($roleKey, ['super_admin', 'platform_admin', 'platform_owner'], true)) {
            throw new InvalidArgumentException('Role name cannot be used as a role key');
        }
        $this->db->query("
            SELECT role_id FROM tenant_roles
            WHERE tenant_id = :tenant_id AND role_key = :role_key
            LIMIT 1
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':role_key', $roleKey);
        if ($this->db->single()) {
            throw new DomainException('A role with this name already exists in the organization');
        }
        $permissionKeys = array_values(array_unique(array_filter($permissionKeys, 'is_string')));
        $this->db->beginTransaction();
        try {
            $this->db->query("
                INSERT INTO tenant_roles
                    (tenant_id, role_key, name, description, dashboard_key, is_system, is_active, created_by)
                VALUES (:tenant_id, :role_key, :name, :description, :dashboard_key, 0, 1, :created_by)
            ");
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':role_key', $roleKey);
            $this->db->bind(':name', $name);
            $this->db->bind(':description', $description !== '' ? $description : null);
            $this->db->bind(':dashboard_key', $dashboardKey);
            $this->db->bind(':created_by', $actorUserId);
            $this->db->execute();
            $roleId = (int) $this->db->lastInsertId();
            $this->replaceRolePermissions($tenantId, $roleId, $permissionKeys);
            $this->writeAudit($tenantId, $actorUserId, null, $roleId, null, 'role.created');
            $this->db->commit();
            return $roleId;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function updateRolePermissions(
        string $tenantId,
        string $actorUserId,
        int $actorAssignmentId,
        int $roleId,
        array $permissionKeys
    ): bool {
        $actor = $this->getAssignment($tenantId, $actorUserId, $actorAssignmentId);
        if (!$this->hasPermission($actor, 'roles.manage') || ($actor->role_key ?? null) !== 'super_admin') {
            throw new DomainException('Only this church\'s Super Admin can configure roles');
        }
        $this->db->query("
            SELECT role_key FROM tenant_roles
            WHERE tenant_id = :tenant_id AND role_id = :role_id AND is_active = 1
            LIMIT 1
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':role_id', $roleId);
        $role = $this->db->single();
        if (!$role || $role->role_key === 'super_admin') {
            throw new DomainException('The reserved Super Admin role cannot be modified');
        }

        $this->db->beginTransaction();
        try {
            $this->replaceRolePermissions($tenantId, $roleId, $permissionKeys);
            $this->writeAudit($tenantId, $actorUserId, null, $roleId, null, 'role.permissions.updated');
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function replaceRolePermissions(string $tenantId, int $roleId, array $permissionKeys): void
    {
        $permissionKeys = array_values(array_unique(array_filter($permissionKeys, 'is_string')));
        $this->db->query("
            DELETE trp FROM tenant_role_permissions trp
            WHERE trp.tenant_id = :tenant_id AND trp.role_id = :role_id
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':role_id', $roleId);
        $this->db->execute();

        foreach ($permissionKeys as $key) {
            $this->db->query("
                SELECT permission_id FROM permissions
                WHERE permission_key = :permission_key AND is_tenant_assignable = 1
                  AND permission_key <> 'roles.manage'
                  AND permission_key NOT LIKE 'platform.%'
                  AND permission_key <> 'entitlements.enterprise.manage'
                LIMIT 1
            ");
            $this->db->bind(':permission_key', trim($key));
            $permission = $this->db->single();
            if (!$permission) {
                throw new DomainException('Permission is unknown or reserved and cannot be delegated: ' . $key);
            }
            $this->db->query("
                INSERT INTO tenant_role_permissions (tenant_id, role_id, permission_id)
                VALUES (:tenant_id, :role_id, :permission_id)
            ");
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':role_id', $roleId);
            $this->db->bind(':permission_id', (int) $permission->permission_id);
            $this->db->execute();
        }
    }

    public function listAssignablePermissions(): array
    {
        $this->db->query("
            SELECT permission_key, resource, action, description
            FROM permissions
            WHERE is_tenant_assignable = 1 AND permission_key <> 'roles.manage'
              AND permission_key NOT LIKE 'platform.%'
              AND permission_key <> 'entitlements.enterprise.manage'
            ORDER BY resource ASC, action ASC
        ");
        return $this->db->resultSet() ?: [];
    }


    public function getAccessibleBranchesForAssignment(object $assignment, string $tenantId): array
    {
        $scopeType = (string) ($assignment->scope_type ?? '');
        if ($scopeType === 'tenant') {
            $this->db->query("
                SELECT * FROM branches
                WHERE tenant_id = :tenant_id AND status = 'active'
                ORDER BY name ASC
            ");
            $this->db->bind(':tenant_id', $tenantId);
            return $this->db->resultSet() ?: [];
        }
        if ($scopeType === 'branch') {
            $this->db->query("
                SELECT * FROM branches
                WHERE tenant_id = :tenant_id AND branch_id = :scope_id AND status = 'active'
                LIMIT 1
            ");
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':scope_id', (string) $assignment->scope_id);
            $branch = $this->db->single();
            return $branch ? [$branch] : [];
        }
        if ($scopeType === 'region') {
            $this->db->query("
                SELECT b.*
                FROM branches b
                INNER JOIN regions r
                    ON r.region_id = b.region_id AND r.tenant_id = b.tenant_id
                WHERE b.tenant_id = :tenant_id
                  AND b.region_id = :scope_id
                  AND b.status = 'active' AND r.status = 'active'
                ORDER BY b.name ASC
            ");
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':scope_id', (string) $assignment->scope_id);
            return $this->db->resultSet() ?: [];
        }
        // tenant_restricted and department assignments never imply branch-wide access.
        return [];
    }

    public function canAccessBranch(object $assignment, string $branchId): bool
    {
        $scopeType = (string) ($assignment->scope_type ?? '');
        if ($scopeType === 'tenant') {
            return true;
        }
        if ($scopeType === 'branch') {
            return (string) ($assignment->scope_id ?? '') === $branchId;
        }
        if ($scopeType === 'region') {
            $this->db->query("
                SELECT b.branch_id
                FROM branches b
                INNER JOIN regions r
                    ON r.region_id = b.region_id AND r.tenant_id = b.tenant_id
                WHERE b.tenant_id = :tenant_id AND b.branch_id = :branch_id
                  AND b.region_id = :region_id AND b.status = 'active' AND r.status = 'active'
                LIMIT 1
            ");
            $this->db->bind(':tenant_id', (string) $assignment->tenant_id);
            $this->db->bind(':branch_id', $branchId);
            $this->db->bind(':region_id', (string) ($assignment->scope_id ?? ''));
            return (bool) $this->db->single();
        }
        return false;
    }

    public function getAccessibleRegionsForAssignment(object $assignment, string $tenantId): array
    {
        if (($assignment->scope_type ?? null) === 'tenant') {
            $this->db->query("
                SELECT * FROM regions
                WHERE tenant_id = :tenant_id AND status = 'active'
                ORDER BY name ASC
            ");
            $this->db->bind(':tenant_id', $tenantId);
            return $this->db->resultSet() ?: [];
        }
        if (($assignment->scope_type ?? null) === 'region') {
            $this->db->query("
                SELECT * FROM regions
                WHERE tenant_id = :tenant_id AND region_id = :region_id AND status = 'active'
                LIMIT 1
            ");
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':region_id', (string) $assignment->scope_id);
            $region = $this->db->single();
            return $region ? [$region] : [];
        }
        return [];
    }

    public function canAccessRegion(object $assignment, string $regionId): bool
    {
        if (($assignment->scope_type ?? null) === 'tenant') {
            return true;
        }
        if (($assignment->scope_type ?? null) !== 'region') {
            return false;
        }
        return (string) ($assignment->scope_id ?? '') === $regionId
            && $this->scopeIsValid($assignment);
    }

    public function assignRole(
        string $actorTenantId,
        string $actorUserId,
        int $actorAssignmentId,
        string $targetUserId,
        int $roleId,
        string $scopeType = 'tenant',
        string $scopeId = ''
    ): ?int {
        $actor = $this->getAssignment($actorTenantId, $actorUserId, $actorAssignmentId);
        if (!$this->hasPermission($actor, 'roles.manage') || ($actor->role_key ?? null) !== 'super_admin') {
            throw new DomainException('Only this church\'s Super Admin can manage role assignments');
        }
        if (!in_array($scopeType, ['tenant', 'branch', 'region', 'department'], true)) {
            throw new InvalidArgumentException('Invalid assignment scope');
        }
        if ($scopeType === 'department') {
            throw new DomainException('Department-scoped assignments remain disabled until every department data endpoint enforces department ownership');
        }
        if ($scopeType === 'region' && $scopeId === '') {
            throw new InvalidArgumentException('A region scope identifier is required');
        }
        $scopeId = trim($scopeId);
        if (($scopeType === 'tenant' && $scopeId !== '') ||
            ($scopeType !== 'tenant' && $scopeId === '')) {
            throw new InvalidArgumentException('Scope identifier does not match scope type');
        }

        $this->db->query("
            SELECT role_id, role_key, is_active
            FROM tenant_roles
            WHERE role_id = :role_id AND tenant_id = :tenant_id
            LIMIT 1
        ");
        $this->db->bind(':role_id', $roleId);
        $this->db->bind(':tenant_id', $actorTenantId);
        $role = $this->db->single();
        if (!$role || (int) $role->is_active !== 1) {
            throw new DomainException('Role is unavailable in this organization');
        }
        if ($role->role_key === 'super_admin' && ($actor->role_key ?? null) !== 'super_admin') {
            throw new DomainException('Only a Super Admin can appoint another Super Admin');
        }
        if ($role->role_key === 'super_admin' && $scopeType !== 'tenant') {
            throw new DomainException('Super Admin assignments must be organization-wide');
        }
        if (in_array($scopeType, ['branch', 'region'], true)) {
            $this->assertScopeBelongsToTenant($actorTenantId, $scopeType, $scopeId);
        }

        $this->db->query("SELECT user_id FROM users WHERE tenant_id = :tenant_id AND user_id = :user_id AND status = 'active' LIMIT 1");
        $this->db->bind(':tenant_id', $actorTenantId);
        $this->db->bind(':user_id', $targetUserId);
        if (!$this->db->single()) {
            throw new DomainException('Target user is not an active member of this organization');
        }

        $this->db->beginTransaction();
        try {
            $this->db->query("
                INSERT INTO user_role_assignments
                    (tenant_id, user_id, role_id, scope_type, scope_id, status, assigned_by, assigned_at, revoked_at)
                VALUES
                    (:tenant_id, :user_id, :role_id, :scope_type, :scope_id, 'active', :assigned_by, NOW(), NULL)
                ON DUPLICATE KEY UPDATE
                    status = 'active', assigned_by = VALUES(assigned_by),
                    assigned_at = NOW(), revoked_at = NULL
            ");
            $this->db->bind(':tenant_id', $actorTenantId);
            $this->db->bind(':user_id', $targetUserId);
            $this->db->bind(':role_id', $roleId);
            $this->db->bind(':scope_type', $scopeType);
            $this->db->bind(':scope_id', $scopeId);
            $this->db->bind(':assigned_by', $actorUserId);
            $this->db->execute();

            $this->db->query("
                SELECT assignment_id FROM user_role_assignments
                WHERE tenant_id = :tenant_id AND user_id = :user_id
                  AND role_id = :role_id AND scope_type = :scope_type AND scope_id = :scope_id
                LIMIT 1
            ");
            $this->db->bind(':tenant_id', $actorTenantId);
            $this->db->bind(':user_id', $targetUserId);
            $this->db->bind(':role_id', $roleId);
            $this->db->bind(':scope_type', $scopeType);
            $this->db->bind(':scope_id', $scopeId);
            $row = $this->db->single();
            if (!$row) {
                throw new RuntimeException('Role assignment could not be retrieved');
            }
            $assignmentId = (int) $row->assignment_id;

            $this->writeAudit($actorTenantId, $actorUserId, $targetUserId, $roleId, $assignmentId, 'role.assigned');
            $this->db->commit();
            return $assignmentId;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function revokeRole(
        string $actorTenantId,
        string $actorUserId,
        int $actorAssignmentId,
        string $targetUserId,
        int $assignmentId
    ): bool {
        $actor = $this->getAssignment($actorTenantId, $actorUserId, $actorAssignmentId);
        if (!$this->hasPermission($actor, 'roles.manage') || ($actor->role_key ?? null) !== 'super_admin') {
            throw new DomainException('Only this church\'s Super Admin can manage role assignments');
        }
        if ($targetUserId === $actorUserId && $assignmentId === $actorAssignmentId) {
            throw new DomainException('A Super Admin cannot revoke the role assignment used by the current session');
        }

        $target = $this->getAssignment($actorTenantId, $targetUserId, $assignmentId);
        if (!$target) {
            return false;
        }

        $this->db->beginTransaction();
        try {
            if ($target->role_key === 'super_admin') {
                $this->db->query("
                    SELECT COUNT(*) AS total
                    FROM user_role_assignments ura
                    INNER JOIN tenant_roles tr ON tr.role_id = ura.role_id AND tr.tenant_id = ura.tenant_id
                    WHERE ura.tenant_id = :tenant_id AND tr.role_key = 'super_admin'
                      AND ura.status = 'active' AND tr.is_active = 1
                    FOR UPDATE
                ");
                $this->db->bind(':tenant_id', $actorTenantId);
                $count = $this->db->single();
                if ((int) ($count->total ?? 0) <= 1) {
                    throw new DomainException('The last active Super Admin cannot be removed');
                }
            }

            $this->db->query("
                UPDATE user_role_assignments
                SET status = 'revoked', revoked_at = NOW()
                WHERE assignment_id = :assignment_id AND tenant_id = :tenant_id
                  AND user_id = :user_id AND status = 'active'
            ");
            $this->db->bind(':assignment_id', $assignmentId);
            $this->db->bind(':tenant_id', $actorTenantId);
            $this->db->bind(':user_id', $targetUserId);
            if (!$this->db->execute() || $this->db->rowCount() !== 1) {
                throw new RuntimeException('Role assignment could not be revoked');
            }
            $this->writeAudit($actorTenantId, $actorUserId, $targetUserId, (int) $target->role_id, $assignmentId, 'role.revoked');
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function scopeIsValid(object $assignment): bool
    {
        if (in_array($assignment->scope_type, ['tenant', 'tenant_restricted'], true)) {
            return (string) $assignment->scope_id === '';
        }
        if (!in_array($assignment->scope_type, ['branch', 'region'], true) || $assignment->scope_id === '') {
            return false;
        }
        try {
            $this->assertScopeBelongsToTenant((string) $assignment->tenant_id, $assignment->scope_type, (string) $assignment->scope_id);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function assertScopeBelongsToTenant(string $tenantId, string $scopeType, string $scopeId): void
    {
        if ($scopeType === 'branch') {
            $this->db->query("SELECT branch_id FROM branches WHERE tenant_id = :tenant_id AND branch_id = :scope_id AND status = 'active' LIMIT 1");
        } elseif ($scopeType === 'region') {
            $this->db->query("SELECT region_id FROM regions WHERE tenant_id = :tenant_id AND region_id = :scope_id AND status = 'active' LIMIT 1");
        } elseif ($scopeType === 'department') {
            $this->db->query("SELECT department_id FROM departments WHERE tenant_id = :tenant_id AND department_id = :scope_id LIMIT 1");
        } else {
            throw new InvalidArgumentException('Unsupported assignment scope');
        }
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':scope_id', $scopeId);
        if (!$this->db->single()) {
            throw new DomainException('Requested scope does not belong to this organization');
        }
    }

    private function writeAudit(
        string $tenantId,
        string $actorUserId,
        ?string $targetUserId,
        ?int $roleId,
        ?int $assignmentId,
        string $action
    ): void {
        $this->db->query("
            INSERT INTO tenant_role_audit_logs
                (tenant_id, actor_user_id, target_user_id, role_id, assignment_id, action, details, created_at)
            VALUES (:tenant_id, :actor_user_id, :target_user_id, :role_id, :assignment_id, :action, NULL, NOW())
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':actor_user_id', $actorUserId);
        $this->db->bind(':target_user_id', $targetUserId);
        $this->db->bind(':role_id', $roleId);
        $this->db->bind(':assignment_id', $assignmentId);
        $this->db->bind(':action', $action);
        $this->db->execute();
    }
}
