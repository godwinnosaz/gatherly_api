-- Migration 027: tenant-owned dynamic roles, permission catalogue, scoped assignments and session context.
-- Existing role columns remain as compatibility labels while the new assignment tables become authoritative.

ALTER TABLE users
    MODIFY COLUMN role VARCHAR(64) NOT NULL DEFAULT 'member',
    ADD UNIQUE KEY uniq_users_tenant_user_id (tenant_id, user_id);

ALTER TABLE user_roles
    MODIFY COLUMN role VARCHAR(64) NOT NULL;

ALTER TABLE invitations
    MODIFY COLUMN role VARCHAR(64) NOT NULL;

CREATE TABLE IF NOT EXISTS permissions (
    permission_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    permission_key VARCHAR(100) NOT NULL,
    resource VARCHAR(64) NOT NULL,
    action VARCHAR(64) NOT NULL,
    description VARCHAR(255) NOT NULL,
    is_sensitive TINYINT(1) NOT NULL DEFAULT 0,
    is_tenant_assignable TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (permission_id),
    UNIQUE KEY uniq_permissions_key (permission_key),
    KEY idx_permissions_resource_action (resource, action),
    KEY idx_permissions_assignable (is_tenant_assignable, is_sensitive)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS tenant_roles (
    role_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id VARCHAR(64) NOT NULL,
    role_key VARCHAR(64) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(255) NULL,
    dashboard_key VARCHAR(64) NOT NULL DEFAULT 'general',
    is_system TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by VARCHAR(64) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (role_id),
    UNIQUE KEY uniq_tenant_roles_tenant_key (tenant_id, role_key),
    UNIQUE KEY uniq_tenant_roles_id_tenant (role_id, tenant_id),
    KEY idx_tenant_roles_tenant_active (tenant_id, is_active),
    CONSTRAINT fk_tenant_roles_tenant FOREIGN KEY (tenant_id)
        REFERENCES tenants (tenant_id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS tenant_role_permissions (
    tenant_id VARCHAR(64) NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    permission_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (role_id, permission_id),
    KEY idx_tenant_role_permissions_tenant (tenant_id),
    KEY idx_tenant_role_permissions_permission (permission_id),
    CONSTRAINT fk_tenant_role_permissions_role FOREIGN KEY (role_id, tenant_id)
        REFERENCES tenant_roles (role_id, tenant_id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_tenant_role_permissions_permission FOREIGN KEY (permission_id)
        REFERENCES permissions (permission_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS user_role_assignments (
    assignment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id VARCHAR(64) NOT NULL,
    user_id VARCHAR(64) NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    scope_type ENUM('tenant', 'branch', 'department') NOT NULL DEFAULT 'tenant',
    scope_id VARCHAR(64) NOT NULL DEFAULT '',
    status ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
    assigned_by VARCHAR(64) NULL,
    assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at DATETIME NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (assignment_id),
    UNIQUE KEY uniq_user_role_scope (tenant_id, user_id, role_id, scope_type, scope_id),
    KEY idx_user_role_assignments_user_status (tenant_id, user_id, status),
    KEY idx_user_role_assignments_role_status (tenant_id, role_id, status),
    KEY idx_user_role_assignments_scope (tenant_id, scope_type, scope_id, status),
    CONSTRAINT fk_user_role_assignments_user FOREIGN KEY (tenant_id, user_id)
        REFERENCES users (tenant_id, user_id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_user_role_assignments_role FOREIGN KEY (role_id, tenant_id)
        REFERENCES tenant_roles (role_id, tenant_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS tenant_role_audit_logs (
    audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id VARCHAR(64) NOT NULL,
    actor_user_id VARCHAR(64) NOT NULL,
    target_user_id VARCHAR(64) NULL,
    role_id BIGINT UNSIGNED NULL,
    assignment_id BIGINT UNSIGNED NULL,
    action VARCHAR(64) NOT NULL,
    details LONGTEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (audit_id),
    KEY idx_tenant_role_audit_tenant_created (tenant_id, created_at),
    KEY idx_tenant_role_audit_actor (tenant_id, actor_user_id, created_at),
    KEY idx_tenant_role_audit_target (tenant_id, target_user_id, created_at),
    KEY idx_tenant_role_audit_assignment (assignment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE sessions
    ADD COLUMN active_role_assignment_id BIGINT UNSIGNED NULL AFTER user_id,
    ADD KEY idx_sessions_active_role_assignment (active_role_assignment_id),
    ADD CONSTRAINT fk_sessions_active_role_assignment FOREIGN KEY (active_role_assignment_id)
        REFERENCES user_role_assignments (assignment_id) ON DELETE SET NULL ON UPDATE CASCADE;

ALTER TABLE invitations
    ADD COLUMN role_id BIGINT UNSIGNED NULL AFTER role,
    ADD COLUMN scope_type ENUM('tenant', 'branch', 'department') NOT NULL DEFAULT 'tenant' AFTER role_id,
    ADD COLUMN scope_id VARCHAR(64) NOT NULL DEFAULT '' AFTER scope_type,
    ADD KEY idx_invitations_tenant_role_status (tenant_id, role_id, status),
    ADD CONSTRAINT fk_invitations_tenant_role FOREIGN KEY (role_id, tenant_id)
        REFERENCES tenant_roles (role_id, tenant_id) ON DELETE RESTRICT ON UPDATE CASCADE;

-- Seed the tenant-owned system role templates. Super Admin is protected by server rules;
-- the remaining templates preserve the existing Gatherly role vocabulary.
INSERT IGNORE INTO tenant_roles
    (tenant_id, role_key, name, description, dashboard_key, is_system, is_active)
SELECT t.tenant_id, role_template.role_key, role_template.name, role_template.description,
       role_template.dashboard_key, 1, 1
FROM tenants t
CROSS JOIN (
    SELECT 'super_admin' AS role_key, 'Super Admin' AS name, 'Full church administration and role authority' AS description, 'admin' AS dashboard_key
    UNION ALL SELECT 'pastor', 'Pastor', 'Pastoral oversight and organization-wide visibility', 'pastoral'
    UNION ALL SELECT 'fellowship_admin', 'Fellowship Admin', 'Church operations and administration', 'admin'
    UNION ALL SELECT 'president', 'President', 'Leadership review and approval responsibilities', 'leadership'
    UNION ALL SELECT 'secretary', 'Secretary', 'Records, attendance and approval workflows', 'administration'
    UNION ALL SELECT 'finance_officer', 'Finance Officer', 'Financial operations and reporting', 'finance'
    UNION ALL SELECT 'unit_head', 'Unit Head', 'Unit-level budget and activity responsibilities', 'department'
    UNION ALL SELECT 'department_leader', 'Department Leader', 'Department-scoped people and activity management', 'department'
    UNION ALL SELECT 'member', 'Member', 'Standard member workspace', 'member'
    UNION ALL SELECT 'fellowship_coordinator', 'Fellowship Coordinator', 'Legacy network coordination role', 'network'
) AS role_template;

-- Only tenant permissions are included here. Platform permissions remain exclusively in platform RBAC.
INSERT IGNORE INTO permissions
    (permission_key, resource, action, description, is_sensitive, is_tenant_assignable)
VALUES
    ('tenants.create_fellowship', 'tenants', 'create_fellowship', 'Create a fellowship tenant', 1, 0),
    ('organization.onboarding.manage', 'organization', 'onboarding.manage', 'Manage organization onboarding', 0, 1),
    ('branches.manage', 'branches', 'manage', 'Create and manage church branches', 1, 1),
    ('branches.assign', 'branches', 'assign', 'Assign users to branches', 1, 1),
    ('branches.invite_admin', 'branches', 'invite_admin', 'Invite branch administrators', 1, 1),
    ('coordinators.manage', 'coordinators', 'manage', 'Manage network coordinators', 1, 0),
    ('coordinators.view', 'coordinators', 'view', 'View network coordinators', 0, 0),
    ('network.overview', 'network', 'overview', 'View organization network overview', 0, 0),
    ('members.create', 'members', 'create', 'Create member records', 0, 1),
    ('members.update', 'members', 'update', 'Update member records', 0, 1),
    ('members.delete', 'members', 'delete', 'Delete member records', 1, 1),
    ('members.sms.send', 'members', 'sms.send', 'Send SMS to authorized members', 1, 1),
    ('members.email.send', 'members', 'email.send', 'Send email to authorized members', 1, 1),
    ('members.email.view', 'members', 'email.view', 'View member email communication data', 0, 1),
    ('members.mail.send', 'members', 'mail.send', 'Send member mail communications', 1, 1),
    ('members.sms.configure', 'members', 'sms.configure', 'Configure tenant SMS gateway', 1, 1),
    ('members.followups.view', 'members.followups', 'view', 'View member follow-up workflows', 0, 1),
    ('members.followups.create', 'members.followups', 'create', 'Create member follow-up workflows', 0, 1),
    ('members.followups.update', 'members.followups', 'update', 'Update member follow-up workflows', 0, 1),
    ('members.followups.delete', 'members.followups', 'delete', 'Delete member follow-up workflows', 1, 1),
    ('members.followups.execute', 'members.followups', 'execute', 'Execute member follow-up workflows', 1, 1),
    ('attendance.create', 'attendance', 'create', 'Create attendance sessions', 0, 1),
    ('attendance.mark', 'attendance', 'mark', 'Mark and update attendance', 0, 1),
    ('events.create', 'events', 'create', 'Create and manage events', 0, 1),
    ('events.checkin', 'events', 'checkin', 'Manage event attendance check-in', 0, 1),
    ('finance.transaction.create', 'finance', 'transaction.create', 'Create financial transactions', 1, 1),
    ('finance.account.manage', 'finance', 'account.manage', 'Manage financial accounts and records', 1, 1),
    ('budget.create', 'budget', 'create', 'Create budget requests', 0, 1),
    ('budget.review', 'budget', 'review', 'Review budget requests', 0, 1),
    ('budget.approve', 'budget', 'approve', 'Approve budget requests', 1, 1),
    ('approval.return', 'approvals', 'return', 'Return approval requests for correction', 0, 1),
    ('billing.view', 'billing', 'view', 'View church subscription and billing', 0, 1),
    ('billing.manage', 'billing', 'manage', 'Manage church billing settings', 1, 1),
    ('billing.network.manage', 'billing.network', 'manage', 'Manage network billing arrangements', 1, 0),
    ('regions.view', 'regions', 'view', 'View church regions', 0, 1),
    ('regions.manage', 'regions', 'manage', 'Manage church regions', 1, 1),
    ('regions.assign_supervisor', 'regions', 'assign_supervisor', 'Assign regional supervisors', 1, 1),
    ('roles.manage', 'roles', 'manage', 'Create roles and assign permissions and users', 1, 0);

-- Super Admin receives every tenant permission, including the non-delegable roles.manage capability.
INSERT IGNORE INTO tenant_role_permissions (tenant_id, role_id, permission_id)
SELECT tr.tenant_id, tr.role_id, p.permission_id
FROM tenant_roles tr
CROSS JOIN permissions p
WHERE tr.role_key = 'super_admin'
  AND p.permission_key <> 'tenants.create_fellowship';

-- Preserve the current role-to-action policy for the built-in templates.
INSERT IGNORE INTO tenant_role_permissions (tenant_id, role_id, permission_id)
SELECT tr.tenant_id, tr.role_id, p.permission_id
FROM tenant_roles tr
JOIN (
    SELECT 'fellowship_admin' AS role_key, 'organization.onboarding.manage' AS permission_key
    UNION ALL SELECT 'fellowship_admin', 'branches.manage'
    UNION ALL SELECT 'fellowship_admin', 'branches.assign'
    UNION ALL SELECT 'fellowship_coordinator', 'tenants.create_fellowship'
    UNION ALL SELECT 'fellowship_coordinator', 'branches.assign'
    UNION ALL SELECT 'fellowship_coordinator', 'branches.invite_admin'
    UNION ALL SELECT 'pastor', 'coordinators.view'
    UNION ALL SELECT 'fellowship_coordinator', 'coordinators.view'
    UNION ALL SELECT 'pastor', 'network.overview'
    UNION ALL SELECT 'fellowship_coordinator', 'network.overview'
    UNION ALL SELECT 'fellowship_admin', 'members.create'
    UNION ALL SELECT 'fellowship_admin', 'members.update'
    UNION ALL SELECT 'pastor', 'members.sms.send'
    UNION ALL SELECT 'fellowship_admin', 'members.sms.send'
    UNION ALL SELECT 'department_leader', 'members.sms.send'
    UNION ALL SELECT 'pastor', 'members.email.send'
    UNION ALL SELECT 'fellowship_admin', 'members.email.send'
    UNION ALL SELECT 'department_leader', 'members.email.send'
    UNION ALL SELECT 'fellowship_coordinator', 'members.email.send'
    UNION ALL SELECT 'pastor', 'members.email.view'
    UNION ALL SELECT 'fellowship_admin', 'members.email.view'
    UNION ALL SELECT 'department_leader', 'members.email.view'
    UNION ALL SELECT 'fellowship_coordinator', 'members.email.view'
    UNION ALL SELECT 'pastor', 'members.mail.send'
    UNION ALL SELECT 'fellowship_admin', 'members.mail.send'
    UNION ALL SELECT 'department_leader', 'members.mail.send'
    UNION ALL SELECT 'fellowship_coordinator', 'members.mail.send'
    UNION ALL SELECT 'fellowship_admin', 'members.sms.configure'
    UNION ALL SELECT 'pastor', 'members.followups.view'
    UNION ALL SELECT 'fellowship_admin', 'members.followups.view'
    UNION ALL SELECT 'department_leader', 'members.followups.view'
    UNION ALL SELECT 'pastor', 'members.followups.create'
    UNION ALL SELECT 'fellowship_admin', 'members.followups.create'
    UNION ALL SELECT 'pastor', 'members.followups.update'
    UNION ALL SELECT 'fellowship_admin', 'members.followups.update'
    UNION ALL SELECT 'fellowship_admin', 'members.followups.delete'
    UNION ALL SELECT 'pastor', 'members.followups.execute'
    UNION ALL SELECT 'fellowship_admin', 'members.followups.execute'
    UNION ALL SELECT 'department_leader', 'members.followups.execute'
    UNION ALL SELECT 'pastor', 'attendance.create'
    UNION ALL SELECT 'fellowship_admin', 'attendance.create'
    UNION ALL SELECT 'president', 'attendance.create'
    UNION ALL SELECT 'secretary', 'attendance.create'
    UNION ALL SELECT 'department_leader', 'attendance.create'
    UNION ALL SELECT 'pastor', 'attendance.mark'
    UNION ALL SELECT 'fellowship_admin', 'attendance.mark'
    UNION ALL SELECT 'president', 'attendance.mark'
    UNION ALL SELECT 'secretary', 'attendance.mark'
    UNION ALL SELECT 'department_leader', 'attendance.mark'
    UNION ALL SELECT 'pastor', 'events.create'
    UNION ALL SELECT 'fellowship_admin', 'events.create'
    UNION ALL SELECT 'fellowship_admin', 'events.checkin'
    UNION ALL SELECT 'department_leader', 'events.checkin'
    UNION ALL SELECT 'pastor', 'finance.transaction.create'
    UNION ALL SELECT 'fellowship_admin', 'finance.transaction.create'
    UNION ALL SELECT 'finance_officer', 'finance.transaction.create'
    UNION ALL SELECT 'pastor', 'finance.account.manage'
    UNION ALL SELECT 'fellowship_admin', 'finance.account.manage'
    UNION ALL SELECT 'president', 'finance.account.manage'
    UNION ALL SELECT 'finance_officer', 'finance.account.manage'
    UNION ALL SELECT 'pastor', 'budget.create'
    UNION ALL SELECT 'fellowship_admin', 'budget.create'
    UNION ALL SELECT 'president', 'budget.create'
    UNION ALL SELECT 'secretary', 'budget.create'
    UNION ALL SELECT 'finance_officer', 'budget.create'
    UNION ALL SELECT 'unit_head', 'budget.create'
    UNION ALL SELECT 'department_leader', 'budget.create'
    UNION ALL SELECT 'secretary', 'budget.review'
    UNION ALL SELECT 'fellowship_admin', 'budget.review'
    UNION ALL SELECT 'president', 'budget.approve'
    UNION ALL SELECT 'secretary', 'approval.return'
    UNION ALL SELECT 'fellowship_admin', 'approval.return'
    UNION ALL SELECT 'president', 'approval.return'
    UNION ALL SELECT 'pastor', 'billing.view'
    UNION ALL SELECT 'fellowship_admin', 'billing.view'
    UNION ALL SELECT 'fellowship_coordinator', 'billing.view'
    UNION ALL SELECT 'fellowship_admin', 'billing.manage'
    UNION ALL SELECT 'fellowship_coordinator', 'billing.network.manage'
    UNION ALL SELECT 'pastor', 'regions.view'
    UNION ALL SELECT 'fellowship_coordinator', 'regions.view'
    UNION ALL SELECT 'pastor', 'regions.manage'
    UNION ALL SELECT 'pastor', 'regions.assign_supervisor'
) AS role_permission
    ON role_permission.role_key = tr.role_key
JOIN permissions p
    ON p.permission_key = role_permission.permission_key;

-- Backfill every existing tenant role row, then fill any legacy primary role missing from user_roles.
-- Platform roles are deliberately excluded: they belong to the separate platform identity system.
INSERT IGNORE INTO user_role_assignments
    (tenant_id, user_id, role_id, scope_type, scope_id, status, assigned_at)
SELECT ur.tenant_id, ur.user_id, tr.role_id, 'tenant', '', 'active', ur.created_at
FROM user_roles ur
JOIN tenant_roles tr
    ON tr.tenant_id = ur.tenant_id AND tr.role_key = ur.role
WHERE ur.role NOT IN ('platform_admin')
UNION
SELECT u.tenant_id, u.user_id, tr.role_id, 'tenant', '', 'active', u.created_at
FROM users u
JOIN tenant_roles tr
    ON tr.tenant_id = u.tenant_id AND tr.role_key = u.role
LEFT JOIN user_roles ur
    ON ur.tenant_id = u.tenant_id AND ur.user_id = u.user_id AND ur.role = u.role
WHERE ur.id IS NULL AND u.role NOT IN ('platform_admin');

-- Bind existing invitations to tenant role definitions and preserve branch targeting.
UPDATE invitations i
JOIN tenant_roles tr
    ON tr.tenant_id = i.tenant_id AND tr.role_key = i.role
SET i.role_id = tr.role_id,
    i.scope_type = CASE WHEN i.branch_id IS NULL OR i.branch_id = '' THEN 'tenant' ELSE 'branch' END,
    i.scope_id = COALESCE(NULLIF(i.branch_id, ''), '');

-- Keep existing tenant sessions on the role that was active before this migration.
UPDATE sessions s
JOIN users u
    ON u.user_id = s.user_id AND u.tenant_id = s.tenant_id
JOIN tenant_roles tr
    ON tr.tenant_id = u.tenant_id AND tr.role_key = u.role
JOIN user_role_assignments ura
    ON ura.tenant_id = u.tenant_id
   AND ura.user_id = u.user_id
   AND ura.role_id = tr.role_id
   AND ura.scope_type = 'tenant'
   AND ura.scope_id = ''
   AND ura.status = 'active'
SET s.active_role_assignment_id = ura.assignment_id
WHERE s.auth_scope = 'tenant'
  AND s.revoked_at IS NULL
  AND s.active_role_assignment_id IS NULL;
