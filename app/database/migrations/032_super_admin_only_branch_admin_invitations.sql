-- Migration 032: only the church Super Admin may appoint branch administrators.
-- The legacy branch invitation endpoint creates a fellowship_admin assignment, so this
-- capability must never be delegated through a custom or legacy role.
UPDATE permissions
SET is_tenant_assignable = 0
WHERE permission_key = 'branches.invite_admin';

DELETE trp
FROM tenant_role_permissions trp
INNER JOIN tenant_roles tr
    ON tr.role_id = trp.role_id AND tr.tenant_id = trp.tenant_id
INNER JOIN permissions p
    ON p.permission_id = trp.permission_id
WHERE p.permission_key = 'branches.invite_admin'
  AND tr.role_key <> 'super_admin';
