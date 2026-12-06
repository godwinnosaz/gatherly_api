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
}
