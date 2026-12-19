-- Migration 028: preserve legacy branch and regional access boundaries in dynamic RBAC.
-- The previous RBAC migration created tenant-wide assignments for every legacy role.
-- Historically, only super_admin and pastor had tenant-wide branch visibility; other users
-- were limited by active user_branches and user_regions records.

ALTER TABLE user_role_assignments
    MODIFY COLUMN scope_type ENUM('tenant', 'tenant_restricted', 'branch', 'region', 'department')
    NOT NULL DEFAULT 'tenant';

-- Translate direct branch memberships into branch-scoped role assignments for every
-- non-global role the user already held. Existing assignment IDs remain intact below.
INSERT IGNORE INTO user_role_assignments
    (tenant_id, user_id, role_id, scope_type, scope_id, status, assigned_by, assigned_at)
SELECT ura.tenant_id, ura.user_id, ura.role_id, 'branch', ub.branch_id,
       'active', ura.assigned_by, ura.assigned_at
FROM user_role_assignments ura
INNER JOIN tenant_roles tr
    ON tr.role_id = ura.role_id AND tr.tenant_id = ura.tenant_id
INNER JOIN user_branches ub
    ON ub.tenant_id = ura.tenant_id AND ub.user_id = ura.user_id
INNER JOIN branches b
    ON b.tenant_id = ub.tenant_id AND b.branch_id = ub.branch_id AND b.status = 'active'
WHERE ura.scope_type = 'tenant'
  AND ura.scope_id = ''
  AND ura.status = 'active'
  AND ub.status = 'active'
  AND tr.role_key NOT IN ('super_admin', 'pastor');

-- Translate regional supervisor memberships into region-scoped role assignments.
INSERT IGNORE INTO user_role_assignments
    (tenant_id, user_id, role_id, scope_type, scope_id, status, assigned_by, assigned_at)
SELECT ura.tenant_id, ura.user_id, ura.role_id, 'region', ur.region_id,
       'active', ura.assigned_by, ura.assigned_at
FROM user_role_assignments ura
INNER JOIN tenant_roles tr
    ON tr.role_id = ura.role_id AND tr.tenant_id = ura.tenant_id
INNER JOIN user_regions ur
    ON ur.tenant_id = ura.tenant_id AND ur.user_id = ura.user_id
INNER JOIN regions r
    ON r.tenant_id = ur.tenant_id AND r.region_id = ur.region_id AND r.status = 'active'
WHERE ura.scope_type = 'tenant'
  AND ura.scope_id = ''
  AND ura.status = 'active'
  AND ur.status = 'active'
  AND tr.role_key NOT IN ('super_admin', 'pastor');

-- Keep a restricted, tenant-authenticated assignment for legacy users who are not global
-- administrators. It preserves their login and tenant-level workspace while explicitly
-- denying branch access unless a branch or region assignment is selected.
UPDATE user_role_assignments ura
INNER JOIN tenant_roles tr
    ON tr.role_id = ura.role_id AND tr.tenant_id = ura.tenant_id
SET ura.scope_type = 'tenant_restricted',
    ura.scope_id = ''
WHERE ura.scope_type = 'tenant'
  AND ura.scope_id = ''
  AND ura.status = 'active'
  AND tr.role_key NOT IN ('super_admin', 'pastor');
