-- Migration 031: explicit read and workspace permissions for dynamic role navigation and API access.
INSERT IGNORE INTO permissions
    (permission_key, resource, action, description, is_sensitive, is_tenant_assignable)
VALUES
    ('members.view', 'members', 'view', 'View members within the active organization or branch scope', 0, 1),
    ('events.view', 'events', 'view', 'View events within the active organization or branch scope', 0, 1),
    ('attendance.view', 'attendance', 'view', 'View attendance sessions and records', 0, 1),
    ('finance.view', 'finance', 'view', 'View financial records and summaries', 0, 1),
    ('reports.view', 'reports', 'view', 'View authorized organization reports', 0, 1),
    ('branches.view', 'branches', 'view', 'View branches within the active assignment scope', 0, 1),
    ('departments.view', 'departments', 'view', 'View church departments', 0, 1),
    ('departments.manage', 'departments', 'manage', 'Create and manage church departments', 1, 1),
    ('settings.manage', 'settings', 'manage', 'Manage organization settings', 1, 1);

-- Seed read permissions into the existing system templates. Custom roles can subsequently
-- be configured by the church Super Admin using the same permission catalogue.
INSERT IGNORE INTO tenant_role_permissions (tenant_id, role_id, permission_id)
SELECT tr.tenant_id, tr.role_id, p.permission_id
FROM tenant_roles tr
INNER JOIN permissions p
    ON (
        (tr.role_key = 'super_admin' AND p.permission_key IN (
            'members.view','events.view','attendance.view','finance.view','reports.view',
            'branches.view','departments.view','departments.manage','settings.manage'
        ))
        OR (tr.role_key = 'pastor' AND p.permission_key IN (
            'members.view','events.view','attendance.view','finance.view','reports.view',
            'branches.view','departments.view'
        ))
        OR (tr.role_key IN ('fellowship_admin', 'president') AND p.permission_key IN (
            'members.view','finance.view','branches.view'
        ))
        OR (tr.role_key = 'secretary' AND p.permission_key IN ('members.view','branches.view'))
        OR (tr.role_key = 'finance_officer' AND p.permission_key IN ('finance.view'))
        OR (tr.role_key = 'department_leader' AND p.permission_key IN ('members.view','branches.view'))
        OR (tr.role_key = 'regional_supervisor' AND p.permission_key IN ('members.view','branches.view'))
        OR (tr.role_key = 'fellowship_coordinator' AND p.permission_key IN ('branches.view'))
    )
WHERE tr.is_active = 1;
