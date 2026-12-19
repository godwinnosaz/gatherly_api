-- Migration 029: add a first-class regional supervisor role for scoped RBAC.
-- Regional supervisors receive a region-scoped assignment and never inherit tenant-wide access.

INSERT IGNORE INTO tenant_roles
    (tenant_id, role_key, name, description, dashboard_key, is_system, is_active)
SELECT t.tenant_id, 'regional_supervisor', 'Regional Supervisor',
       'Oversees only the regions assigned by the church Super Admin', 'network', 1, 1
FROM tenants t;

INSERT IGNORE INTO tenant_role_permissions (tenant_id, role_id, permission_id)
SELECT tr.tenant_id, tr.role_id, p.permission_id
FROM tenant_roles tr
INNER JOIN permissions p
    ON p.permission_key IN (
        'regions.view',
        'network.overview',
        'branches.assign',
        'members.create',
        'members.update',
        'members.followups.view'
    )
WHERE tr.role_key = 'regional_supervisor'
  AND tr.is_active = 1;
