<?php

/**
 * Platform Administration Controller
 * Manages internal platform administrator authentication, permission governance, and audit visibility.
 * Strictly decoupled from customer tenant contexts.
 */
class Platform extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * POST /api/platform/login
     * Authenticates an internal platform administrator or platform owner.
     */
    public function login()
    {
        $data = $this->getData();
        if (!is_array($data)) {
            ResponseHelper::error('A valid JSON object is required', 400);
        }

        $email = Authorization::normalizeEmail($data['email'] ?? '');
        $password = (string) ($data['password'] ?? '');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || trim($password) === '') {
            ResponseHelper::error('Email and password are required', 400);
        }

        $model = $this->getPlatformUserModel();
        $user = $model->getPlatformUserByEmail($email);

        $audit = $this->getAuditService();

        if (!$user || !password_verify($password, $user->password)) {
            if ($audit) {
                try {
                    $audit->logEvent(
                        $user ? $user->platform_user_id : 'unauthenticated',
                        $user ? $user->role : 'unknown',
                        'platform.auth.login',
                        'platform_user',
                        $user ? $user->platform_user_id : null,
                        null,
                        'failed',
                        ['email' => $email, 'reason' => 'invalid_credentials']
                    );
                } catch (Throwable $e) {
                    error_log('Failed to log failed platform login: ' . $e->getMessage());
                }
            }
            ResponseHelper::error('Invalid platform credentials', 401);
        }

        if ($user->status !== 'active') {
            if ($audit) {
                try {
                    $audit->logEvent(
                        $user->platform_user_id,
                        $user->role,
                        'platform.auth.login',
                        'platform_user',
                        $user->platform_user_id,
                        null,
                        'denied',
                        ['email' => $email, 'status' => $user->status, 'reason' => 'account_inactive']
                    );
                } catch (Throwable $e) {}
            }
            ResponseHelper::error('Platform account is suspended or inactive', 403);
        }

        $permissions = $model->getUserPermissions($user->platform_user_id);

        $token = $this->createSessionToken('platform', [
            'platform_user_id' => $user->platform_user_id,
            'email' => $user->email,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'role' => $user->role,
        ], 12 * 60 * 60);

        if ($audit) {
            try {
                $audit->logEvent(
                    $user->platform_user_id,
                    $user->role,
                    'platform.auth.login',
                    'platform_user',
                    $user->platform_user_id,
                    null,
                    'success',
                    ['email' => $user->email, 'role' => $user->role]
                );
            } catch (Throwable $e) {
                error_log('Failed to log successful platform login: ' . $e->getMessage());
            }
        }

        ResponseHelper::success('Platform login successful', [
            'access_token' => $token,
            'token' => $token,
            'user' => [
                'platform_user_id' => $user->platform_user_id,
                'email' => $user->email,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'role' => $user->role,
                'status' => $user->status,
                'permissions' => $permissions,
            ],
            'role' => $user->role,
            'permissions' => $permissions,
        ]);
    }

    /**
     * GET /api/platform/me
     * Returns authenticated platform profile and granted permissions.
     */
    public function me()
    {
        $platformUser = $this->requirePlatformAdmin();
        ResponseHelper::success('Platform profile retrieved', [
            'platform_user_id' => $platformUser->platform_user_id,
            'email' => $platformUser->email,
            'first_name' => $platformUser->first_name,
            'last_name' => $platformUser->last_name,
            'role' => $platformUser->role,
            'status' => $platformUser->status,
            'permissions' => $platformUser->permissions ?? [],
        ]);
    }

    /**
     * POST /api/platform/logout
     * Revokes the authenticated platform administrator's current session.
     */
    public function logout()
    {
        $platformUser = $this->getAuthenticatedPlatformUser();
        $claims = $this->getAuthenticatedPlatformContext()['claims'];
        if (!$this->revokeAuthenticatedSession('platform', $claims, [
            'platform_user_id' => (string) $platformUser->platform_user_id,
        ])) {
            ResponseHelper::error('Unable to revoke the current session', 500);
        }

        ResponseHelper::success('Logged out successfully', ['revoked' => true]);
    }

    /**
     * GET /api/platform/admins
     * List all platform administrators. Requires platform.admins.read.
     */
    public function admins()
    {
        $this->requirePlatformPermission('platform.admins.read');
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
        $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;

        $admins = $this->getPlatformUserModel()->listPlatformUsers($limit, $offset);
        ResponseHelper::success('Platform administrators retrieved successfully', $admins);
    }

    /**
     * POST /api/platform/admins
     * Provisions a new platform administrator. Requires platform.admins.manage.
     */
    public function createAdmin()
    {
        $actor = $this->requirePlatformPermission('platform.admins.manage');
        $data = $this->getData();

        if (!is_array($data)) {
            ResponseHelper::error('A valid JSON object is required', 400);
        }

        $email = Authorization::normalizeEmail($data['email'] ?? '');
        $password = (string) ($data['password'] ?? '');
        $firstName = trim((string) ($data['first_name'] ?? ''));
        $lastName = trim((string) ($data['last_name'] ?? ''));
        $role = trim((string) ($data['role'] ?? 'platform_admin'));

        if ($email === '' || $password === '' || $firstName === '' || $lastName === '') {
            ResponseHelper::error('Email, password, first name, and last name are required', 422);
        }

        if (strlen($password) < 12) {
            ResponseHelper::error('Password must be at least 12 characters', 422);
        }

        // Only platform_owner can create another platform_owner
        if ($role === 'platform_owner' && $actor->role !== 'platform_owner') {
            ResponseHelper::error('Only a Platform Owner can provision another Platform Owner', 403);
        }

        $model = $this->getPlatformUserModel();
        if ($model->getPlatformUserByEmail($email)) {
            ResponseHelper::error('A platform user with this email already exists', 409);
        }

        $created = $model->createPlatformUser([
            'email' => $email,
            'password' => $password,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'role' => $role,
            'status' => 'active',
        ]);

        if (!$created) {
            ResponseHelper::error('Failed to create platform administrator', 500);
        }

        $audit = $this->getAuditService();
        if ($audit) {
            $audit->logEvent(
                $actor->platform_user_id,
                $actor->role,
                'platform.admin.create',
                'platform_user',
                $created->platform_user_id,
                null,
                'success',
                [
                    'created_user_id' => $created->platform_user_id,
                    'email' => $created->email,
                    'role' => $created->role,
                ]
            );
        }

        ResponseHelper::success('Platform administrator created successfully', [
            'platform_user_id' => $created->platform_user_id,
            'email' => $created->email,
            'first_name' => $created->first_name,
            'last_name' => $created->last_name,
            'role' => $created->role,
            'status' => $created->status,
        ], 201);
    }

    /**
     * POST /api/platform/assign-permission
     * Grants a granular platform permission to a platform_admin.
     */
    public function assignPermission()
    {
        $actor = $this->requirePlatformPermission('platform.admins.manage');
        $data = $this->getData();

        $targetUserId = trim((string)($data['target_user_id'] ?? $data['user_id'] ?? ''));
        $permission = trim((string)($data['permission'] ?? ''));

        if ($targetUserId === '' || $permission === '') {
            ResponseHelper::error('Target user ID and permission are required', 422);
        }

        if (!Authorization::isPlatformPermission($permission)) {
            ResponseHelper::error("Invalid or unrecognized platform permission '{$permission}'", 422);
        }

        // Anti-Privilege Escalation: Administrator cannot grant permissions to themselves
        if ($actor->platform_user_id === $targetUserId) {
            ResponseHelper::error('Self-assignment of permissions is strictly prohibited', 403);
        }

        // Anti-Privilege Escalation: Ordinary platform_admin can only grant permissions they themselves possess
        if ($actor->role !== 'platform_owner' && !in_array($permission, $actor->permissions ?? [], true)) {
            ResponseHelper::error('Cannot grant a permission you do not possess', 403);
        }

        $model = $this->getPlatformUserModel();
        $targetUser = $model->getPlatformUserById($targetUserId);
        if (!$targetUser) {
            ResponseHelper::error('Target platform user not found', 404);
        }

        if ($targetUser->role === 'platform_owner') {
            ResponseHelper::error('Platform Owners already possess all permissions by design', 400);
        }

        if (!$model->grantPermission($targetUserId, $permission, $actor->platform_user_id)) {
            ResponseHelper::error('Failed to grant permission', 500);
        }

        $audit = $this->getAuditService();
        if ($audit) {
            $audit->logEvent(
                $actor->platform_user_id,
                $actor->role,
                'platform.permission.grant',
                'platform_user',
                $targetUserId,
                null,
                'success',
                [
                    'target_user_id' => $targetUserId,
                    'permission' => $permission,
                ]
            );
        }

        ResponseHelper::success('Platform permission granted successfully', [
            'platform_user_id' => $targetUserId,
            'granted_permission' => $permission,
            'all_permissions' => $model->getUserPermissions($targetUserId),
        ]);
    }

    /**
     * POST /api/platform/revoke-permission
     * Revokes a granular platform permission from a platform_admin.
     */
    public function revokePermission()
    {
        $actor = $this->requirePlatformPermission('platform.admins.manage');
        $data = $this->getData();

        $targetUserId = trim((string)($data['target_user_id'] ?? $data['user_id'] ?? ''));
        $permission = trim((string)($data['permission'] ?? ''));

        if ($targetUserId === '' || $permission === '') {
            ResponseHelper::error('Target user ID and permission are required', 422);
        }

        if ($actor->platform_user_id === $targetUserId) {
            ResponseHelper::error('Self-revocation of permissions is prohibited', 403);
        }

        $model = $this->getPlatformUserModel();
        $targetUser = $model->getPlatformUserById($targetUserId);
        if (!$targetUser) {
            ResponseHelper::error('Target platform user not found', 404);
        }

        if (!$model->revokePermission($targetUserId, $permission)) {
            ResponseHelper::error('Failed to revoke permission', 500);
        }

        $audit = $this->getAuditService();
        if ($audit) {
            $audit->logEvent(
                $actor->platform_user_id,
                $actor->role,
                'platform.permission.revoke',
                'platform_user',
                $targetUserId,
                null,
                'success',
                [
                    'target_user_id' => $targetUserId,
                    'revoked_permission' => $permission,
                ]
            );
        }

        ResponseHelper::success('Platform permission revoked successfully', [
            'platform_user_id' => $targetUserId,
            'revoked_permission' => $permission,
            'all_permissions' => $model->getUserPermissions($targetUserId),
        ]);
    }

    /**
     * GET /api/platform/audit-logs
     * Read-only inspection of platform audit trail. Requires platform.audit.read.
     */
    public function auditLogs()
    {
        $this->requirePlatformPermission('platform.audit.read');
        $audit = $this->getAuditService();

        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
        $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;

        $filters = [];
        if (!empty($_GET['actor_id'])) $filters['actor_id'] = trim($_GET['actor_id']);
        if (!empty($_GET['action'])) $filters['action'] = trim($_GET['action']);
        if (!empty($_GET['target_tenant_id'])) $filters['target_tenant_id'] = trim($_GET['target_tenant_id']);
        if (!empty($_GET['outcome'])) $filters['outcome'] = trim($_GET['outcome']);

        $logs = $audit->getLogs($filters, $limit, $offset);
        ResponseHelper::success('Platform audit logs retrieved successfully', $logs);
    }

    /**
     * GET /api/platform/overview
     * Platform-wide operating metrics. Platform identity only; never tenant-scoped.
     */
    public function overview()
    {
        $this->requirePlatformPermission('platform.overview.read');
        $db = new Database();
        try {
            $db->query("
                SELECT
                    COUNT(*) AS total_organizations,
                    COALESCE(SUM(status = 'active'), 0) AS active_organizations,
                    COALESCE(SUM(status = 'trial'), 0) AS trial_organizations,
                    COALESCE(SUM(status = 'suspended'), 0) AS suspended_organizations,
                    COALESCE(SUM(onboarding_completed = 1), 0) AS completed_onboarding,
                    COALESCE(SUM(onboarding_completed = 0), 0) AS incomplete_onboarding
                FROM tenants
            ");
            $organizations = $db->single();

            $db->query("SELECT COUNT(*) AS total_members, COALESCE(SUM(status = 'active'), 0) AS active_members FROM members");
            $members = $db->single();

            $db->query("SELECT COUNT(*) AS total_branches, COALESCE(SUM(status = 'active'), 0) AS active_branches FROM branches");
            $branches = $db->single();

            $db->query("
                SELECT COUNT(*) AS total_subscriptions,
                    COALESCE(SUM(status = 'active'), 0) AS active_subscriptions,
                    COALESCE(SUM(status = 'trial'), 0) AS trial_subscriptions,
                    COALESCE(SUM(status = 'past_due'), 0) AS past_due_subscriptions,
                    COALESCE(SUM(status = 'expired'), 0) AS expired_subscriptions,
                    COALESCE(SUM(status = 'cancelled'), 0) AS cancelled_subscriptions
                FROM organization_subscriptions
            ");
            $subscriptions = $db->single();

            $db->query("
                SELECT COUNT(*) AS successful_payments,
                    COALESCE(SUM(amount), 0) AS successful_payment_value
                FROM payment_transactions WHERE status = 'successful'
            ");
            $payments = $db->single();

            $db->query("
                SELECT COALESCE(SUM(CASE
                    WHEN s.billing_frequency = 'monthly' THEN p.monthly_price
                    WHEN s.billing_frequency = 'annual' THEN p.annual_price / 12
                    ELSE 0 END), 0) AS estimated_monthly_recurring_revenue
                FROM organization_subscriptions s
                INNER JOIN subscription_plans p ON p.plan_key = s.plan_key
                WHERE s.status = 'active'
            ");
            $revenue = $db->single();

            ResponseHelper::success('Platform overview retrieved', [
                'organizations' => $organizations ?: new stdClass(),
                'members' => $members ?: new stdClass(),
                'branches' => $branches ?: new stdClass(),
                'subscriptions' => $subscriptions ?: new stdClass(),
                'payments' => $payments ?: new stdClass(),
                'estimated_monthly_recurring_revenue' => (float)($revenue->estimated_monthly_recurring_revenue ?? 0),
                'currency' => 'NGN',
                'generated_at' => date('c'),
            ]);
        } catch (Throwable $e) {
            error_log('Platform overview failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to retrieve platform overview', 500);
        }
    }

    /**
     * GET /api/platform/organizations
     * Searchable, paginated directory of every tenant organization.
     */
    public function organizations()
    {
        $this->requirePlatformPermission('platform.organizations.read');
        $db = new Database();
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 25)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $search = trim((string)($_GET['search'] ?? ''));
        $status = trim((string)($_GET['status'] ?? ''));
        $where = [];
        $params = [];
        if ($search !== '') {
            $where[] = "(t.name LIKE :search_name OR t.slug LIKE :search_slug OR t.contact_email LIKE :search_email OR t.tenant_id LIKE :search_id OR t.location LIKE :search_location)";
            $needle = '%' . $search . '%';
            $params = [':search_name' => $needle, ':search_slug' => $needle, ':search_email' => $needle, ':search_id' => $needle, ':search_location' => $needle];
        }
        if (in_array($status, ['active', 'trial', 'suspended'], true)) {
            $where[] = "t.status = :status";
            $params[':status'] = $status;
        }
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        try {
            $db->query("SELECT COUNT(*) AS total FROM tenants t" . $whereSql);
            foreach ($params as $key => $value) $db->bind($key, $value);
            $count = $db->single();
            $db->query("
                SELECT t.tenant_id, t.name, t.slug, t.status, t.ministry_type, t.denomination,
                    t.location, t.contact_email, t.contact_phone, t.website, t.plan_id,
                    t.parent_tenant_id, t.owner_user_id, t.onboarding_step, t.onboarding_completed, t.created_at, t.updated_at,
                    (SELECT u.name FROM users u WHERE u.user_id = t.owner_user_id AND u.tenant_id = t.tenant_id LIMIT 1) AS owner_name,
                    (SELECT u.email FROM users u WHERE u.user_id = t.owner_user_id AND u.tenant_id = t.tenant_id LIMIT 1) AS owner_email,
                    s.plan_key, s.status AS subscription_status, s.billing_frequency,
                    s.trial_ends_at, s.current_period_ends_at,
                    p.name AS plan_name, p.monthly_price, p.annual_price,
                    (SELECT COUNT(*) FROM users u WHERE u.tenant_id = t.tenant_id) AS user_count,
                    (SELECT COUNT(*) FROM members m WHERE m.tenant_id = t.tenant_id) AS member_count,
                    (SELECT COUNT(*) FROM branches b WHERE b.tenant_id = t.tenant_id) AS branch_count
                FROM tenants t
                LEFT JOIN organization_subscriptions s ON s.tenant_id = t.tenant_id
                LEFT JOIN subscription_plans p ON p.plan_key = s.plan_key
                $whereSql
                ORDER BY t.created_at DESC
                LIMIT :limit OFFSET :offset
            ");
            foreach ($params as $key => $value) $db->bind($key, $value);
            $db->bind(':limit', $limit, PDO::PARAM_INT);
            $db->bind(':offset', $offset, PDO::PARAM_INT);
            $items = $db->resultSet();
            ResponseHelper::success('Platform organizations retrieved', [
                'items' => $items ?: [],
                'pagination' => [
                    'total' => (int)($count->total ?? 0),
                    'limit' => $limit,
                    'offset' => $offset,
                    'has_more' => ($offset + count($items ?: [])) < (int)($count->total ?? 0),
                ],
            ]);
        } catch (Throwable $e) {
            error_log('Platform organization directory failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to retrieve organizations', 500);
        }
    }

    /**
     * GET /api/platform/organization/{tenantId}
     * Read-only operational profile for one church or fellowship.
     */
    public function organization($tenantId = null)
    {
        $this->requirePlatformPermission('platform.organizations.read');
        $tenantId = trim((string)$tenantId);
        if ($tenantId === '') ResponseHelper::error('Organization ID is required', 400);
        $db = new Database();
        try {
            $db->query("
                SELECT t.*,
                    (SELECT u.name FROM users u WHERE u.user_id = t.owner_user_id AND u.tenant_id = t.tenant_id LIMIT 1) AS owner_name,
                    (SELECT u.email FROM users u WHERE u.user_id = t.owner_user_id AND u.tenant_id = t.tenant_id LIMIT 1) AS owner_email,
                    s.subscription_id, s.plan_key, s.status AS subscription_status,
                    s.billing_frequency, s.currency, s.trial_started_at, s.trial_ends_at,
                    s.current_period_starts_at, s.current_period_ends_at, s.cancelled_at,
                    s.network_billing_mode, s.covered_branches_count,
                    p.name AS plan_name, p.monthly_price, p.annual_price, p.member_limit, p.branch_limit
                FROM tenants t
                LEFT JOIN organization_subscriptions s ON s.tenant_id = t.tenant_id
                LEFT JOIN subscription_plans p ON p.plan_key = s.plan_key
                WHERE t.tenant_id = :tenant_id LIMIT 1
            ");
            $db->bind(':tenant_id', $tenantId);
            $organization = $db->single();
            if (!$organization) ResponseHelper::error('Organization not found', 404);

            $db->query("SELECT branch_id, name, slug, address, location, status, created_at FROM branches WHERE tenant_id = :tenant_id ORDER BY name");
            $db->bind(':tenant_id', $tenantId);
            $organization->branches = $db->resultSet() ?: [];

            $db->query("
                SELECT user_id, name, email, role, status, last_login, created_at
                FROM users WHERE tenant_id = :tenant_id
                AND role IN ('super_admin','fellowship_admin','pastor','president','fellowship_coordinator')
                ORDER BY FIELD(role, 'super_admin','fellowship_admin','pastor','president','fellowship_coordinator'), name
            ");
            $db->bind(':tenant_id', $tenantId);
            $organization->administrators = $db->resultSet() ?: [];

            $db->query("
                SELECT payment_id, transaction_ref, plan_key, billing_frequency, amount, currency,
                    status, gateway, paid_at, created_at
                FROM payment_transactions WHERE tenant_id = :tenant_id
                ORDER BY created_at DESC LIMIT 20
            ");
            $db->bind(':tenant_id', $tenantId);
            $organization->recent_payments = $db->resultSet() ?: [];

            $db->query("
                SELECT
                    (SELECT COUNT(*) FROM users WHERE tenant_id = :tenant_users) AS user_count,
                    (SELECT COUNT(*) FROM members WHERE tenant_id = :tenant_members) AS member_count,
                    (SELECT COUNT(*) FROM members WHERE tenant_id = :tenant_active_members AND status = 'active') AS active_member_count,
                    (SELECT COUNT(*) FROM events WHERE tenant_id = :tenant_events) AS event_count,
                    (SELECT COUNT(*) FROM finances WHERE tenant_id = :tenant_finances) AS finance_transaction_count
            ");
            foreach ([':tenant_users', ':tenant_members', ':tenant_active_members', ':tenant_events', ':tenant_finances'] as $key) $db->bind($key, $tenantId);
            $organization->usage = $db->single() ?: new stdClass();

            ResponseHelper::success('Organization details retrieved', $organization);
        } catch (Throwable $e) {
            error_log('Platform organization detail failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to retrieve organization details', 500);
        }
    }

    /**
     * POST /api/platform/suspend-organization/{tenantId}
     * Suspend a tenant and record the prior state for safe restoration.
     */
    public function suspendOrganization($tenantId = null)
    {
        $actor = $this->requirePlatformPermission('platform.organizations.suspend');
        $data = $this->getData();
        $reason = trim((string)($data['reason'] ?? ''));
        if (($data['confirm'] ?? false) !== true || strlen($reason) < 10) {
            ResponseHelper::error('Explicit confirmation and a reason of at least 10 characters are required', 422);
        }
        $tenantId = trim((string)$tenantId);
        if ($tenantId === '') ResponseHelper::error('Organisation ID is required', 422);

        $db = new Database();
        try {
            $db->beginTransaction();
            $db->queryStrict("SELECT tenant_id, name, status FROM tenants WHERE tenant_id = :tenant_id LIMIT 1 FOR UPDATE");
            $db->bindStrict(':tenant_id', $tenantId);
            $tenant = $db->singleStrict();
            if (!$tenant) {
                $db->rollBack();
                ResponseHelper::error('Organisation not found', 404);
            }
            if ($tenant->status === 'suspended') {
                $db->rollBack();
                ResponseHelper::error('Organisation is already suspended', 409);
            }
            $previousStatus = in_array($tenant->status, ['active', 'trial'], true) ? $tenant->status : 'active';
            $db->queryStrict("UPDATE tenants SET status = 'suspended', updated_at = NOW() WHERE tenant_id = :tenant_id");
            $db->bindStrict(':tenant_id', $tenantId);
            $db->executeStrict();
            require_once APPROOT . '/services/AuditService.php';
            (new AuditService($db))->logEvent(
                $actor->platform_user_id,
                $actor->role,
                'platform.organization.suspend',
                'tenant',
                $tenantId,
                $tenantId,
                'success',
                ['organisation_name' => $tenant->name, 'previous_status' => $previousStatus, 'reason' => $reason]
            );
            $db->commit();
            ResponseHelper::success('Organisation suspended successfully', [
                'tenant_id' => $tenantId,
                'status' => 'suspended',
                'previous_status' => $previousStatus,
            ]);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Platform organisation suspension failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to suspend organisation', 500);
        }
    }

    /**
     * POST /api/platform/reactivate-organization/{tenantId}
     * Restore the status that was in place immediately before the latest suspension.
     */
    public function reactivateOrganization($tenantId = null)
    {
        $actor = $this->requirePlatformPermission('platform.organizations.reactivate');
        $data = $this->getData();
        $reason = trim((string)($data['reason'] ?? ''));
        if (($data['confirm'] ?? false) !== true || strlen($reason) < 10) {
            ResponseHelper::error('Explicit confirmation and a reason of at least 10 characters are required', 422);
        }
        $tenantId = trim((string)$tenantId);
        if ($tenantId === '') ResponseHelper::error('Organisation ID is required', 422);

        $db = new Database();
        try {
            $db->beginTransaction();
            $db->queryStrict("SELECT tenant_id, name, status FROM tenants WHERE tenant_id = :tenant_id LIMIT 1 FOR UPDATE");
            $db->bindStrict(':tenant_id', $tenantId);
            $tenant = $db->singleStrict();
            if (!$tenant) {
                $db->rollBack();
                ResponseHelper::error('Organisation not found', 404);
            }
            if ($tenant->status !== 'suspended') {
                $db->rollBack();
                ResponseHelper::error('Only a suspended organisation can be reactivated', 409);
            }

            $db->queryStrict("
                SELECT action, details FROM platform_audit_logs
                WHERE target_tenant_id = :tenant_id
                  AND action IN ('platform.organization.suspend', 'platform.organization.reactivate')
                ORDER BY created_at DESC LIMIT 1
            ");
            $db->bindStrict(':tenant_id', $tenantId);
            $lastChange = $db->singleStrict();
            $restoreStatus = 'active';
            if ($lastChange && $lastChange->action === 'platform.organization.suspend') {
                $details = is_array($lastChange->details) ? $lastChange->details : json_decode((string)$lastChange->details, true);
                $candidate = is_array($details) ? ($details['previous_status'] ?? null) : null;
                if (in_array($candidate, ['active', 'trial'], true)) $restoreStatus = $candidate;
            }

            $db->queryStrict("UPDATE tenants SET status = :status, updated_at = NOW() WHERE tenant_id = :tenant_id");
            $db->bindStrict(':status', $restoreStatus);
            $db->bindStrict(':tenant_id', $tenantId);
            $db->executeStrict();
            require_once APPROOT . '/services/AuditService.php';
            (new AuditService($db))->logEvent(
                $actor->platform_user_id,
                $actor->role,
                'platform.organization.reactivate',
                'tenant',
                $tenantId,
                $tenantId,
                'success',
                ['organisation_name' => $tenant->name, 'restored_status' => $restoreStatus, 'reason' => $reason]
            );
            $db->commit();
            ResponseHelper::success('Organisation reactivated successfully', [
                'tenant_id' => $tenantId,
                'status' => $restoreStatus,
            ]);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Platform organisation reactivation failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to reactivate organisation', 500);
        }
    }

    /**
     * GET /api/platform/billing-analytics
     * Platform revenue and subscription analytics based on recorded payment transactions.
     */
    public function billingAnalytics()
    {
        $this->requirePlatformPermission('platform.billing.read');
        $db = new Database();
        try {
            $db->queryStrict("
                SELECT
                    COUNT(*) AS total_transactions,
                    COALESCE(SUM(status = 'successful'), 0) AS successful_transactions,
                    COALESCE(SUM(status = 'pending'), 0) AS pending_transactions,
                    COALESCE(SUM(status = 'failed'), 0) AS failed_transactions,
                    COALESCE(SUM(status = 'cancelled'), 0) AS cancelled_transactions,
                    COALESCE(SUM(CASE WHEN status = 'successful' THEN amount ELSE 0 END), 0) AS lifetime_successful_revenue,
                    COALESCE(SUM(CASE WHEN status = 'successful' AND COALESCE(paid_at, created_at) >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) THEN amount ELSE 0 END), 0) AS trailing_12_month_revenue
                FROM payment_transactions
            ");
            $summary = $db->singleStrict();

            $db->queryStrict("
                SELECT DATE_FORMAT(COALESCE(paid_at, created_at), '%Y-%m') AS month,
                    COUNT(*) AS transactions,
                    COALESCE(SUM(amount), 0) AS revenue
                FROM payment_transactions
                WHERE status = 'successful'
                  AND COALESCE(paid_at, created_at) >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 11 MONTH), '%Y-%m-01')
                GROUP BY DATE_FORMAT(COALESCE(paid_at, created_at), '%Y-%m')
                ORDER BY month ASC
            ");
            $monthlyRevenue = $db->resultSetStrict();

            $db->queryStrict("
                SELECT s.plan_key, COALESCE(p.name, s.plan_key) AS plan_name,
                    COUNT(*) AS organisations,
                    COALESCE(SUM(s.status = 'active'), 0) AS active_subscriptions,
                    COALESCE(SUM(s.status = 'trial'), 0) AS trial_subscriptions,
                    COALESCE(SUM(s.status = 'past_due'), 0) AS past_due_subscriptions,
                    COALESCE(SUM(CASE
                        WHEN s.status = 'active' AND s.billing_frequency = 'monthly' THEN p.monthly_price
                        WHEN s.status = 'active' AND s.billing_frequency = 'annual' THEN p.annual_price / 12
                        ELSE 0 END), 0) AS estimated_monthly_recurring_revenue
                FROM organization_subscriptions s
                LEFT JOIN subscription_plans p ON p.plan_key = s.plan_key
                GROUP BY s.plan_key, p.name
                ORDER BY organisations DESC
            ");
            $plans = $db->resultSetStrict();

            ResponseHelper::success('Platform billing analytics retrieved', [
                'summary' => $summary ?: new stdClass(),
                'monthly_revenue' => $monthlyRevenue ?: [],
                'plans' => $plans ?: [],
                'currency' => 'NGN',
                'generated_at' => date('c'),
                'revenue_basis' => 'Successful payment transactions; recurring revenue is an estimate from active monthly and annual subscriptions.',
            ]);
        } catch (Throwable $e) {
            error_log('Platform billing analytics failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to retrieve billing analytics', 500);
        }
    }

    /**
     * GET /api/platform/diagnostics
     * Safe operational health checks. Never returns credentials, hostnames or filesystem paths.
     */
    public function diagnostics()
    {
        $this->requirePlatformPermission('platform.diagnostics.read');
        $db = new Database();
        try {
            $db->queryStrict("SELECT 1 AS healthy");
            $database = $db->singleStrict();
            $db->queryStrict("
                SELECT table_name FROM information_schema.tables
                WHERE table_schema = DATABASE()
                  AND table_name IN ('tenants','users','members','branches','organization_subscriptions',
                    'payment_transactions','platform_users','platform_audit_logs','support_tickets','support_ticket_messages')
            ");
            $found = $db->resultSetStrict();
            $present = [];
            foreach ($found as $row) $present[] = $row->table_name;
            $required = ['tenants','users','members','branches','organization_subscriptions',
                'payment_transactions','platform_users','platform_audit_logs'];
            $checks = [];
            foreach ($required as $table) $checks[$table] = in_array($table, $present, true);
            $checks['support_tickets'] = in_array('support_tickets', $present, true);
            $checks['support_ticket_messages'] = in_array('support_ticket_messages', $present, true);
            $missing = [];
            foreach ($checks as $table => $healthy) if (!$healthy) $missing[] = $table;

            ResponseHelper::success('Platform diagnostics retrieved', [
                'overall_status' => (!$database || (int)$database->healthy !== 1) ? 'degraded' : (count(array_filter($checks)) < count($checks) ? 'degraded' : 'healthy'),
                'checks' => [
                    'api' => ['status' => 'healthy', 'detail' => 'Authenticated platform API responded.'],
                    'database' => ['status' => $database && (int)$database->healthy === 1 ? 'healthy' : 'unhealthy'],
                    'schema' => ['status' => $missing ? 'degraded' : 'healthy', 'tables' => $checks, 'missing_tables' => $missing],
                    'runtime' => ['status' => 'healthy', 'php_version' => PHP_VERSION, 'environment' => defined('APP_ENV') ? APP_ENV : 'unknown', 'timezone' => date_default_timezone_get()],
                ],
                'generated_at' => date('c'),
            ]);
        } catch (Throwable $e) {
            error_log('Platform diagnostics failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to retrieve platform diagnostics', 500);
        }
    }

    /**
     * GET /api/platform/support-tickets
     * Platform support queue with organisation and assignee context.
     */
    public function supportTickets()
    {
        $this->requirePlatformPermission('platform.support.read');
        $db = new Database();
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 50)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $status = trim((string)($_GET['status'] ?? ''));
        $where = '';
        if (in_array($status, ['open','in_progress','waiting_customer','resolved','closed'], true)) $where = ' WHERE t.status = :status';
        try {
            $db->queryStrict("
                SELECT t.ticket_id, t.tenant_id, o.name AS organisation_name, t.created_by_user_id,
                    t.subject, t.category, t.priority, t.status, t.assigned_platform_user_id,
                    CONCAT(a.first_name, ' ', a.last_name) AS assignee_name,
                    t.last_message_at, t.created_at, t.updated_at,
                    (SELECT COUNT(*) FROM support_ticket_messages m WHERE m.ticket_id = t.ticket_id AND m.is_internal = 0) AS public_message_count
                FROM support_tickets t
                LEFT JOIN tenants o ON o.tenant_id = t.tenant_id
                LEFT JOIN platform_users a ON a.platform_user_id = t.assigned_platform_user_id
                $where
                ORDER BY FIELD(t.priority,'urgent','high','normal','low'), t.updated_at DESC
                LIMIT :limit OFFSET :offset
            ");
            if ($where !== '') $db->bindStrict(':status', $status);
            $db->bindStrict(':limit', $limit, PDO::PARAM_INT);
            $db->bindStrict(':offset', $offset, PDO::PARAM_INT);
            $items = $db->resultSetStrict();
            ResponseHelper::success('Platform support tickets retrieved', [
                'items' => $items ?: [],
                'pagination' => ['limit' => $limit, 'offset' => $offset, 'has_more' => count($items ?: []) === $limit],
            ]);
        } catch (Throwable $e) {
            error_log('Platform support ticket list failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to retrieve support tickets. Ensure migration 033 has been applied.', 500);
        }
    }

    /**
     * GET /api/platform/support-ticket/{ticketId}
     * Ticket detail and conversation, including private internal notes.
     */
    public function supportTicket($ticketId = null)
    {
        $this->requirePlatformPermission('platform.support.read');
        $ticketId = trim((string)$ticketId);
        if ($ticketId === '') ResponseHelper::error('Ticket ID is required', 422);
        $db = new Database();
        try {
            $db->queryStrict("
                SELECT t.*, o.name AS organisation_name, o.contact_email, o.contact_phone,
                    CONCAT(a.first_name, ' ', a.last_name) AS assignee_name
                FROM support_tickets t
                LEFT JOIN tenants o ON o.tenant_id = t.tenant_id
                LEFT JOIN platform_users a ON a.platform_user_id = t.assigned_platform_user_id
                WHERE t.ticket_id = :ticket_id LIMIT 1
            ");
            $db->bindStrict(':ticket_id', $ticketId);
            $ticket = $db->singleStrict();
            if (!$ticket) ResponseHelper::error('Support ticket not found', 404);
            $db->queryStrict("
                SELECT message_id, author_type, author_id, body, is_internal, created_at
                FROM support_ticket_messages WHERE ticket_id = :ticket_id ORDER BY created_at ASC, id ASC
            ");
            $db->bindStrict(':ticket_id', $ticketId);
            $ticket->messages = $db->resultSetStrict() ?: [];
            ResponseHelper::success('Support ticket retrieved', $ticket);
        } catch (Throwable $e) {
            error_log('Platform support ticket detail failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to retrieve support ticket', 500);
        }
    }

    /**
     * POST /api/platform/update-support-ticket/{ticketId}
     * Update assignment, priority, status and append a public reply or private note.
     */
    public function updateSupportTicket($ticketId = null)
    {
        $actor = $this->requirePlatformPermission('platform.support.manage');
        $ticketId = trim((string)$ticketId);
        $data = $this->getData();
        if ($ticketId === '' || !is_array($data)) ResponseHelper::error('Ticket ID and a valid update are required', 422);
        $status = trim((string)($data['status'] ?? ''));
        $priority = trim((string)($data['priority'] ?? ''));
        $assignee = trim((string)($data['assigned_platform_user_id'] ?? ''));
        $message = trim((string)($data['message'] ?? ''));
        $internal = ($data['is_internal'] ?? false) === true;
        if ($status !== '' && !in_array($status, ['open','in_progress','waiting_customer','resolved','closed'], true)) ResponseHelper::error('Invalid ticket status', 422);
        if ($priority !== '' && !in_array($priority, ['low','normal','high','urgent'], true)) ResponseHelper::error('Invalid ticket priority', 422);
        if (strlen($message) > 10000) ResponseHelper::error('Message cannot exceed 10,000 characters', 422);
        if ($status === '' && $priority === '' && !array_key_exists('assigned_platform_user_id', $data) && $message === '') ResponseHelper::error('At least one ticket change or message is required', 422);

        $db = new Database();
        try {
            $db->beginTransaction();
            $db->queryStrict("SELECT ticket_id, tenant_id, status, priority, assigned_platform_user_id FROM support_tickets WHERE ticket_id = :ticket_id LIMIT 1 FOR UPDATE");
            $db->bindStrict(':ticket_id', $ticketId);
            $ticket = $db->singleStrict();
            if (!$ticket) {
                $db->rollBack();
                ResponseHelper::error('Support ticket not found', 404);
            }
            if ($assignee !== '') {
                $db->queryStrict("SELECT platform_user_id FROM platform_users WHERE platform_user_id = :user_id AND status = 'active' LIMIT 1");
                $db->bindStrict(':user_id', $assignee);
                if (!$db->singleStrict()) {
                    $db->rollBack();
                    ResponseHelper::error('Assigned platform administrator was not found or is inactive', 422);
                }
            } elseif (array_key_exists('assigned_platform_user_id', $data)) {
                $assignee = '';
            } else {
                $assignee = (string)($ticket->assigned_platform_user_id ?? '');
            }

            $nextStatus = $status !== '' ? $status : $ticket->status;
            $nextPriority = $priority !== '' ? $priority : $ticket->priority;
            $db->queryStrict("
                UPDATE support_tickets
                SET status = :status, priority = :priority,
                    assigned_platform_user_id = :assignee,
                    resolved_at = CASE WHEN :resolved_status = 'resolved' THEN COALESCE(resolved_at, NOW())
                        WHEN :closed_status = 'closed' THEN COALESCE(resolved_at, NOW())
                        WHEN :reopen_status IN ('open','in_progress','waiting_customer') THEN NULL
                        ELSE resolved_at END,
                    updated_at = NOW()
                WHERE ticket_id = :ticket_id
            ");
            $db->bindStrict(':status', $nextStatus);
            $db->bindStrict(':priority', $nextPriority);
            $db->bindStrict(':assignee', $assignee === '' ? null : $assignee);
            $db->bindStrict(':resolved_status', $nextStatus);
            $db->bindStrict(':closed_status', $nextStatus);
            $db->bindStrict(':reopen_status', $nextStatus);
            $db->bindStrict(':ticket_id', $ticketId);
            $db->executeStrict();

            if ($message !== '') {
                $db->queryStrict("
                    INSERT INTO support_ticket_messages (message_id, ticket_id, author_type, author_id, body, is_internal, created_at)
                    VALUES (:message_id, :ticket_id, 'platform', :author_id, :body, :is_internal, NOW())
                ");
                $db->bindStrict(':message_id', 'msg_' . bin2hex(random_bytes(12)));
                $db->bindStrict(':ticket_id', $ticketId);
                $db->bindStrict(':author_id', $actor->platform_user_id);
                $db->bindStrict(':body', $message);
                $db->bindStrict(':is_internal', $internal ? 1 : 0, PDO::PARAM_INT);
                $db->executeStrict();
                $db->queryStrict("UPDATE support_tickets SET last_message_at = NOW(), updated_at = NOW() WHERE ticket_id = :ticket_id");
                $db->bindStrict(':ticket_id', $ticketId);
                $db->executeStrict();
            }
            require_once APPROOT . '/services/AuditService.php';
            (new AuditService($db))->logEvent(
                $actor->platform_user_id,
                $actor->role,
                'platform.support.ticket.update',
                'support_ticket',
                $ticketId,
                $ticket->tenant_id,
                'success',
                ['status_before' => $ticket->status, 'status_after' => $nextStatus, 'priority_before' => $ticket->priority, 'priority_after' => $nextPriority, 'message_added' => $message !== '', 'message_internal' => $internal]
            );
            $db->commit();
            ResponseHelper::success('Support ticket updated successfully', ['ticket_id' => $ticketId, 'status' => $nextStatus, 'priority' => $nextPriority]);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Platform support ticket update failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to update support ticket', 500);
        }
    }

    /**
     * POST /api/platform/initialSetup
     * One-time, key-protected creation of the first Platform Owner.
     * The route becomes permanently unavailable after a successful bootstrap.
     */
    public function initialSetup()
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            header('Allow: POST, OPTIONS');
            ResponseHelper::error('Method not allowed', 405);
        }

        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $allowedOrigins = [
            'https://gatherly.com.ng',
            'http://localhost:5173',
            'http://localhost:5174',
        ];
        if ($origin !== '' && !in_array($origin, $allowedOrigins, true)) {
            ResponseHelper::error('Origin not allowed', 403);
        }

        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        if (!in_array($https, ['on', '1'], true)) {
            ResponseHelper::error('HTTPS is required', 426);
        }

        $setupKeyHash = defined('PLATFORM_OWNER_SETUP_KEY_SHA256')
            ? (string) PLATFORM_OWNER_SETUP_KEY_SHA256
            : '';
        if (!preg_match('/^[a-f0-9]{64}$/i', $setupKeyHash)) {
            error_log('Platform Owner bootstrap is disabled: setup-key verifier is not configured.');
            ResponseHelper::error('Platform Owner setup is not configured on this server', 503);
        }

        $data = $this->getData();
        if (!is_array($data)) {
            ResponseHelper::error('A valid JSON object is required', 400);
        }

        $setupKey = (string) ($data['setup_key'] ?? '');
        $password = (string) ($data['password'] ?? '');
        $passwordConfirm = (string) ($data['password_confirm'] ?? '');

        if ($setupKey === '' || !hash_equals(strtolower($setupKeyHash), hash('sha256', $setupKey))) {
            usleep(350000);
            ResponseHelper::error('The setup key is invalid', 403);
        }

        if (strlen($password) < 14 || strlen($password) > 200 || preg_match('/\\s/', $password)) {
            ResponseHelper::error('Use a password of at least 14 characters with no spaces', 422);
        }
        if (!hash_equals($password, $passwordConfirm)) {
            ResponseHelper::error('The password confirmation does not match', 422);
        }

        $result = (new PlatformOwnerBootstrapService())->create($password);
        if (empty($result['status'])) {
            ResponseHelper::error(
                (string) ($result['message'] ?? 'Platform Owner setup failed'),
                (int) ($result['status_code'] ?? 500)
            );
        }

        unset($result['status'], $result['status_code'], $result['message']);
        ResponseHelper::send(
            true,
            'The first Platform Owner account was created successfully.',
            null,
            201,
            $result
        );
    }
}
