<?php

class User
{
    protected $db;

    public function __construct($db = null)
    {
        $this->db = $db ?: new Database;
    }

    /**
     * Authentication & Identity
     */
    public function findUserByEmail($email, $tenantId = null)
    {
        $sql = "SELECT 1 FROM users WHERE email = :email";
        if ($tenantId !== null) {
            $sql .= " AND tenant_id = :tenant_id";
        }
        $sql .= " LIMIT 1";
        $this->db->query($sql);
        $this->db->bind(':email', strtolower(trim((string) $email)));
        if ($tenantId !== null) {
            $this->db->bind(':tenant_id', $this->getPublicTenantId($tenantId));
        }
        $this->db->single();
        return $this->db->rowCount() > 0;
    }

    public function loginUserByEmail($email)
    {
        $this->db->query("SELECT * FROM users WHERE email = :email");
        $this->db->bind(':email', $email);
        return $this->db->single();
    }

    public function getUsersByEmail($email, $tenantId = null)
    {
        $sql = 'SELECT * FROM users WHERE email = :email';
        if ($tenantId !== null) {
            $sql .= ' AND tenant_id = :tenant_id';
        }
        $this->db->query($sql);
        $this->db->bind(':email', $email);
        if ($tenantId !== null) {
            $this->db->bind(':tenant_id', $tenantId);
        }
        return $this->db->resultSet();
    }

    public function getuserbyid($id)
    {
        if ($this->tableHasColumn('users', 'user_id')) {
            $this->db->query("SELECT * FROM users WHERE user_id = :id");
        } else {
            $this->db->query("SELECT * FROM users WHERE id = :id");
        }
        $this->db->bind(':id', $id);
        return $this->db->single();
    }

    public function getAuthenticatedUser($userId, $tenantId)
    {
        $this->db->query("SELECT * FROM users WHERE user_id = :uid AND tenant_id = :tid AND status = 'active'");
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function getTenantByPublicId($tenantId)
    {
        $this->db->query('SELECT * FROM tenants WHERE tenant_id = :tid LIMIT 1');
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function registerTenantAdmin($data)
    {
        // 1. Create tenant record first
        $tenantPublicId = $data['tenant_id'];
        $userPublicId = $data['user_id'];
        $slug = 'T-' . substr($tenantPublicId, 0, 8);

        if ($this->tableHasColumn('tenants', 'tenant_id')) {
            $this->db->query("INSERT INTO tenants (tenant_id, user_id, name, slug, created_at) VALUES (:tenant_public_id, :user_public_id, :name, :slug, NOW())");
            $this->db->bind(':tenant_public_id', $tenantPublicId);
            $this->db->bind(':user_public_id', $userPublicId);
        } else {
            $this->db->query("INSERT INTO tenants (name, slug, created_at) VALUES (:name, :slug, NOW())");
        }
        $this->db->bind(':name', $data['organization_name']);
        $this->db->bind(':slug', $slug);
        
        if ($this->db->execute()) {
            $tenantId = $this->tableHasColumn('tenants', 'tenant_id') ? $tenantPublicId : $this->db->lastInsertId();
            
            // 2. Create user record with the new tenant ID
            if ($this->tableHasColumn('users', 'user_id')) {
                $this->db->query("INSERT INTO users (user_id, tenant_id, email, password, role, name, status, created_at) VALUES (:user_public_id, :tenant_id, :email, :password, :role, :name, 'active', NOW())");
                $this->db->bind(':user_public_id', $userPublicId);
            } else {
                $this->db->query("INSERT INTO users (tenant_id, email, password, role, name, status, created_at) VALUES (:tenant_id, :email, :password, :role, :name, 'active', NOW())");
            }
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':email', $data['email']);
            $this->db->bind(':password', $data['password']);
            $this->db->bind(':role', $data['role']);
            $this->db->bind(':name', explode('@', $data['email'])[0]);
            
            if ($this->db->execute()) {
                $userId = $this->tableHasColumn('users', 'user_id') ? $userPublicId : $this->db->lastInsertId();
                
                // 3. Preserve the legacy role row and provision the authoritative tenant RBAC assignment.
                if ($this->saveUserRole($tenantId, $userId, $data['role'])) {
                    require_once APPROOT . '/services/RolePermissionService.php';
                    $roleService = new RolePermissionService($this->db);
                    $roleService->ensureSuperAdminAssignment((string) $tenantId, (string) $userId);

                    if (!$this->createDefaultFinanceCategories($tenantId)) {
                        error_log('Default finance category seeding failed for tenant_id: ' . $tenantId);
                    }

                    // Initialize 30-day trial record immediately upon registration
                    try {
                        require_once APPROOT . '/services/BillingService.php';
                        $billingService = new BillingService($this->db);
                        $billingService->initializeTenantTrial($tenantId);
                    } catch (Throwable $e) {
                        error_log('Trial initialization notice on registration: ' . $e->getMessage());
                    }

                    return [
                        'user_id' => $userId,
                        'tenant_id' => $tenantId,
                        'tenant_slug' => $slug
                    ];
                }
            }
        }
        return false;
    }

    public function createFellowshipForCoordinator($coordinatorUserId, $data)
    {
        $coordinator = $this->getuserbyid($coordinatorUserId);
        if (!$coordinator || $coordinator->role !== 'fellowship_coordinator') {
            return false;
        }

        $tenantPublicId = $data['tenant_id'] ?? $this->publicId();
        $tenantSlug = $data['slug'] ?? ('F-' . substr($tenantPublicId, 0, 16));
        $adminEmail = strtolower(trim((string)($data['admin_email'] ?? '')));
        if ($adminEmail === '') {
            return false;
        }

        $expiryDays = max(1, (int)(defined('INVITE_EXPIRY_DAYS') ? INVITE_EXPIRY_DAYS : 14));
        $expiresAt = date('Y-m-d H:i:s', strtotime('+' . $expiryDays . ' days'));
        $inviteToken = bin2hex(random_bytes(32));

        try {
            $this->db->beginTransaction();

            $this->db->queryStrict("INSERT INTO tenants (tenant_id, user_id, name, slug, owner_user_id, status, onboarding_step, onboarding_completed, contact_email, created_at, updated_at) VALUES (:tenant_id, NULL, :name, :slug, :owner_user_id, 'trial', 1, 0, :contact_email, NOW(), NOW())");
            $this->db->bindStrict(':tenant_id', $tenantPublicId);
            $this->db->bindStrict(':name', trim((string)$data['organization_name']));
            $this->db->bindStrict(':slug', $tenantSlug);
            $this->db->bindStrict(':owner_user_id', $coordinator->user_id ?? $coordinator->id);
            $this->db->bindStrict(':contact_email', trim((string)($data['contact_email'] ?? $adminEmail)));
            $this->db->executeStrict();

            require_once APPROOT . '/services/RolePermissionService.php';
            $roleService = new RolePermissionService($this->db);
            $roleService->ensureTenantRoleTemplates((string) $tenantPublicId);
            $this->db->query("SELECT role_id FROM tenant_roles WHERE tenant_id = :tenant_id AND role_key = 'super_admin' AND is_active = 1 LIMIT 1");
            $this->db->bind(':tenant_id', $tenantPublicId);
            $superAdminRole = $this->db->single();
            if (!$superAdminRole) {
                throw new RuntimeException('Unable to provision the church Super Admin role');
            }

            $this->db->queryStrict("INSERT INTO invitations (user_id, tenant_id, email, role, role_id, scope_type, scope_id, token, status, expires_at, created_at, updated_at) VALUES (NULL, :tenant_id, :email, 'super_admin', :role_id, 'tenant', '', :token, 'pending', :expires_at, NOW(), NOW())");
            $this->db->bindStrict(':tenant_id', $tenantPublicId);
            $this->db->bindStrict(':email', $adminEmail);
            $this->db->bindStrict(':role_id', (int) $superAdminRole->role_id);
            $this->db->bindStrict(':token', $inviteToken);
            $this->db->bindStrict(':expires_at', $expiresAt);
            $this->db->executeStrict();

            if (!$this->db->commit()) {
                throw new RuntimeException('Fellowship provisioning transaction failed to commit');
            }

            try {
                if (!$this->createDefaultFinanceCategories($tenantPublicId)) {
                    error_log('Default finance category seeding failed for coordinator-created tenant: ' . $tenantPublicId);
                }
            } catch (Throwable $e) {
                error_log('Default finance category seeding failed for coordinator-created tenant: ' . $e->getMessage());
            }

            return [
                'tenant_id' => $tenantPublicId,
                'slug' => $tenantSlug,
                'invitation_token' => $inviteToken,
                'admin_email' => $adminEmail,
                'expires_at' => $expiresAt
            ];
        } catch (PDOException $e) {
            $this->db->rollBack();
            error_log('Coordinator fellowship provisioning failed: ' . $e->getMessage());
            if (strpos((string)$e->getCode(), '23') === 0) {
                return false;
            }
            throw new RuntimeException('Fellowship provisioning database operation failed', 0, $e);
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Coordinator fellowship provisioning failed: ' . $e->getMessage());
            throw $e;
        }
    }

    public function getInviteByToken($token)
    {
        $this->db->query("
            SELECT 
                i.*,
                m.first_name,
                m.last_name,
                t.name AS organization_name,
                b.name AS branch_name
            FROM invitations i
            LEFT JOIN members m 
                ON m.tenant_id = i.tenant_id 
                AND m.email = i.email
            LEFT JOIN tenants t 
                ON t.tenant_id = i.tenant_id
            LEFT JOIN branches b 
                ON b.tenant_id = i.tenant_id 
                AND b.branch_id = i.branch_id
            WHERE i.token = :token
            ORDER BY m.id DESC
            LIMIT 1
        ");
        $this->db->bind(':token', $token);
        return $this->db->single();
    }

    /**
     * Generate a cryptographically secure random invitation token.
     *
     * @param int $bytes Number of random bytes (default: 32)
     * @return string Hexadecimal token
     */
    public function generateToken($bytes = 32)
    {
        return bin2hex(random_bytes(max(16, (int)$bytes)));
    }

    public function createInvitation(
        $tenantId,
        $email,
        $role,
        $token,
        $branchId = null,
        $roleId = null,
        $scopeType = null,
        $scopeId = null
    ) {
        $expiryDays = getenv('INVITE_EXPIRY_DAYS') ?: (defined('INVITE_EXPIRY_DAYS') ? INVITE_EXPIRY_DAYS : 14);
        $expiryDays = max(1, (int) $expiryDays);
        $expiresAt = date('Y-m-d H:i:s', strtotime("+{$expiryDays} days"));

        $hasUserId = $this->tableHasColumn('invitations', 'user_id');
        $hasBranchId = $this->tableHasColumn('invitations', 'branch_id');
        $hasRoleId = $this->tableHasColumn('invitations', 'role_id');
        $hasScopeType = $this->tableHasColumn('invitations', 'scope_type');
        $hasScopeId = $this->tableHasColumn('invitations', 'scope_id');

        try {
            $this->db->query("UPDATE invitations SET status = 'expired' WHERE tenant_id = :tenant_id AND email = :email AND status = 'pending'");
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':email', $email);
            $this->db->execute();
        } catch (Throwable $e) {
            // Ignore error if status update fails
        }

        $cols = ['tenant_id', 'email', 'role', 'token', 'status', 'expires_at'];
        $params = [
            ':tenant_id' => $tenantId,
            ':email' => $email,
            ':role' => $role,
            ':token' => $token,
            ':status' => 'pending',
            ':expires_at' => $expiresAt
        ];

        if ($hasUserId) {
            $cols[] = 'user_id';
            $params[':user_id'] = null;
        }
        if ($hasBranchId && !empty($branchId)) {
            $cols[] = 'branch_id';
            $params[':branch_id'] = $branchId;
        }
        if ($hasRoleId && $roleId !== null) {
            $cols[] = 'role_id';
            $params[':role_id'] = (int) $roleId;
        }
        if ($hasScopeType) {
            $cols[] = 'scope_type';
            $params[':scope_type'] = $scopeType ?: (!empty($branchId) ? 'branch' : 'tenant');
        }
        if ($hasScopeId) {
            $cols[] = 'scope_id';
            $params[':scope_id'] = $scopeId ?? ($branchId ?? '');
        }

        $colList = implode(', ', $cols);
        $valList = implode(', ', array_keys($params));

        $this->db->query("INSERT INTO invitations ({$colList}) VALUES ({$valList})");
        foreach ($params as $param => $val) {
            $this->db->bind($param, $val);
        }
        return $this->db->execute();
    }

    public function processInvite($token, $passwordHash)
    {
        $invite = $this->getInviteByToken($token);
        if (!$invite || $invite->status !== 'pending' || strtotime($invite->expires_at) < time()) {
            return false;
        }

        $this->db->beginTransaction();
        try {
            // Lock and revalidate the invitation. Acceptance is committed only after
            // the user, scoped role assignment and member record all succeed.
            $this->db->query("
                SELECT * FROM invitations
                WHERE id = :id AND status = 'pending' AND expires_at > NOW()
                LIMIT 1 FOR UPDATE
            ");
            $this->db->bind(':id', $invite->id);
            $lockedInvite = $this->db->single();
            if (!$lockedInvite) {
                throw new RuntimeException('Invitation is no longer available');
            }
            $invite = $lockedInvite;

            $username = explode('@', $invite->email)[0];
            $existingUsers = $this->getUsersByEmail($invite->email, $invite->tenant_id);
            if (!empty($existingUsers)) {
                $existingUser = $existingUsers[0];
                $userId = $this->getPublicUserId($existingUser->user_id ?? $existingUser->id);
                $this->db->query("
                    UPDATE users
                    SET password = :pass, role = :role, status = 'active', updated_at = NOW()
                    WHERE id = :id AND tenant_id = :tenant_id
                ");
                $this->db->bind(':pass', $passwordHash);
                $this->db->bind(':role', $invite->role);
                $this->db->bind(':id', $existingUser->id);
                $this->db->bind(':tenant_id', $invite->tenant_id);
                if (!$this->db->execute()) {
                    throw new RuntimeException('Unable to activate invited user');
                }
            } else {
                $userPublicId = $this->publicId();
                if ($this->tableHasColumn('users', 'user_id')) {
                    $this->db->query("
                        INSERT INTO users
                            (user_id, tenant_id, email, password, role, name, status, created_at)
                        VALUES (:uid, :tid, :email, :pass, :role, :name, 'active', NOW())
                    ");
                    $this->db->bind(':uid', $userPublicId);
                } else {
                    $this->db->query("
                        INSERT INTO users
                            (tenant_id, email, password, role, name, status, created_at)
                        VALUES (:tid, :email, :pass, :role, :name, 'active', NOW())
                    ");
                }
                $this->db->bind(':tid', $invite->tenant_id);
                $this->db->bind(':email', $invite->email);
                $this->db->bind(':pass', $passwordHash);
                $this->db->bind(':role', $invite->role);
                $this->db->bind(':name', $username);
                if (!$this->db->execute()) {
                    throw new RuntimeException('Unable to create invited user');
                }
                $userId = $this->tableHasColumn('users', 'user_id')
                    ? $userPublicId
                    : $this->db->lastInsertId();
                $userId = $this->getPublicUserId($userId);
            }

            $this->saveUserRole($invite->tenant_id, $userId, $invite->role);
            require_once APPROOT . '/services/RolePermissionService.php';
            $roleService = new RolePermissionService($this->db);
            $roleService->ensureTenantRoleTemplates((string) $invite->tenant_id);

            $this->db->query("
                SELECT role_id FROM tenant_roles
                WHERE tenant_id = :tenant_id AND role_key = :role_key AND is_active = 1
                LIMIT 1
            ");
            $this->db->bind(':tenant_id', $invite->tenant_id);
            $this->db->bind(':role_key', $invite->role);
            $tenantRole = $this->db->single();
            if (!$tenantRole) {
                throw new RuntimeException('The invited role is no longer available in this organization');
            }

            $assignmentScopeType = $invite->scope_type ?? (!empty($invite->branch_id) ? 'branch' : 'tenant');
            $assignmentScopeId = $invite->scope_id ?? ($invite->branch_id ?? '');
            if (!in_array($assignmentScopeType, ['tenant', 'branch', 'region'], true)) {
                throw new RuntimeException('Invitation contains an unsupported role scope');
            }
            if ($assignmentScopeType === 'branch') {
                $this->db->query("
                    SELECT branch_id FROM branches
                    WHERE tenant_id = :tenant_id AND branch_id = :scope_id AND status = 'active'
                    LIMIT 1
                ");
                $this->db->bind(':tenant_id', $invite->tenant_id);
                $this->db->bind(':scope_id', $assignmentScopeId);
                if (!$this->db->single()) {
                    throw new RuntimeException('Invitation branch scope is not part of this organization');
                }
            } elseif ($assignmentScopeType === 'region') {
                $this->db->query("
                    SELECT region_id FROM regions
                    WHERE tenant_id = :tenant_id AND region_id = :scope_id AND status = 'active'
                    LIMIT 1
                ");
                $this->db->bind(':tenant_id', $invite->tenant_id);
                $this->db->bind(':scope_id', $assignmentScopeId);
                if (!$this->db->single()) {
                    throw new RuntimeException('Invitation region scope is not part of this organization');
                }
            } else {
                $assignmentScopeId = '';
            }
            if ($invite->role === 'super_admin' && $assignmentScopeType !== 'tenant') {
                throw new RuntimeException('Super Admin invitations must be organization-wide');
            }

            $this->db->query("
                INSERT INTO user_role_assignments
                    (tenant_id, user_id, role_id, scope_type, scope_id, status, assigned_by, assigned_at)
                VALUES (:tenant_id, :user_id, :role_id, :scope_type, :scope_id, 'active', :assigned_by, NOW())
                ON DUPLICATE KEY UPDATE status = 'active', revoked_at = NULL, assigned_at = NOW()
            ");
            $this->db->bind(':tenant_id', $invite->tenant_id);
            $this->db->bind(':user_id', $userId);
            $this->db->bind(':role_id', (int) $tenantRole->role_id);
            $this->db->bind(':scope_type', $assignmentScopeType);
            $this->db->bind(':scope_id', $assignmentScopeId);
            $this->db->bind(':assigned_by', $invite->user_id ?? null);
            if (!$this->db->execute()) {
                throw new RuntimeException('Unable to activate invited role assignment');
            }

            if ($invite->role === 'fellowship_admin' && $this->tableHasColumn('tenants', 'user_id')) {
                $this->db->query("
                    UPDATE tenants SET user_id = :uid
                    WHERE tenant_id = :tid AND (user_id IS NULL OR user_id = '')
                ");
                $this->db->bind(':uid', $userId);
                $this->db->bind(':tid', $invite->tenant_id);
                if (!$this->db->execute()) {
                    throw new RuntimeException('Unable to link organization administrator');
                }
            }

            $createdMemberId = null;
            $existingMember = $this->getMemberByEmail($invite->email, $invite->tenant_id);
            if ($existingMember) {
                $createdMemberId = $existingMember->member_id ?? $existingMember->id;
                if ($this->tableHasColumn('members', 'member_id')) {
                    $this->db->query("
                        UPDATE members SET user_id = :uid, status = 'active'
                        WHERE member_id = :mid AND tenant_id = :tenant_id
                    ");
                    $this->db->bind(':mid', $existingMember->member_id);
                } else {
                    $this->db->query("
                        UPDATE members SET user_id = :uid, status = 'active'
                        WHERE id = :id AND tenant_id = :tenant_id
                    ");
                    $this->db->bind(':id', $existingMember->id);
                }
                $this->db->bind(':uid', $userId);
                $this->db->bind(':tenant_id', $invite->tenant_id);
                if (!$this->db->execute()) {
                    throw new RuntimeException('Unable to link the invited member profile');
                }
            } else {
                $createdMemberId = $this->publicId();
                if ($this->tableHasColumn('members', 'member_id')) {
                    $this->db->query("
                        INSERT INTO members
                            (member_id, tenant_id, user_id, first_name, last_name, email, status, created_at)
                        VALUES (:mid, :tid, :uid, :fname, :lname, :email, 'active', NOW())
                    ");
                    $this->db->bind(':mid', $createdMemberId);
                } else {
                    $this->db->query("
                        INSERT INTO members
                            (tenant_id, user_id, first_name, last_name, email, status, created_at)
                        VALUES (:tid, :uid, :fname, :lname, :email, 'active', NOW())
                    ");
                }
                $this->db->bind(':tid', $invite->tenant_id);
                $this->db->bind(':uid', $userId);
                $this->db->bind(':fname', $username);
                $this->db->bind(':lname', '');
                $this->db->bind(':email', $invite->email);
                if (!$this->db->execute()) {
                    throw new RuntimeException('Unable to create the invited member profile');
                }
                if (!$this->tableHasColumn('members', 'member_id')) {
                    $createdMemberId = $this->db->lastInsertId();
                }
            }

            if (!empty($invite->branch_id)) {
                $this->assignUserToBranch($userId, $invite->tenant_id, $invite->branch_id, 'manager');
                if ($createdMemberId) {
                    $this->assignMemberToBranch($createdMemberId, $invite->tenant_id, $invite->branch_id, true);
                }
            }

            $this->db->query("
                UPDATE invitations
                SET status = 'accepted', updated_at = NOW()
                WHERE id = :id AND status = 'pending'
            ");
            $this->db->bind(':id', $invite->id);
            if (!$this->db->execute()) {
                throw new RuntimeException('Unable to mark invitation as accepted');
            }

            if (!$this->db->commit()) {
                throw new RuntimeException('Unable to commit invitation acceptance');
            }
            return true;
        } catch (Throwable $e) {
            try {
                $this->db->rollBack();
            } catch (Throwable $rollbackError) {
                error_log('Invitation acceptance rollback failed: ' . $rollbackError->getMessage());
            }
            error_log('Invitation acceptance failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Tenant Management
     */
    public function getTenantById($tenantId)
    {
        if ($this->tableHasColumn('tenants', 'tenant_id')) {
            if (is_numeric($tenantId)) {
                $this->db->query("SELECT * FROM tenants WHERE id = :id OR tenant_id = :id");
            } else {
                $this->db->query("SELECT * FROM tenants WHERE tenant_id = :id");
            }
        } else {
            $this->db->query("SELECT * FROM tenants WHERE id = :id");
        }
        $this->db->bind(':id', $tenantId);
        return $this->db->single();
    }

    public function getBranchesByTenant($tenantId, $includeInactive = false)
    {
        $statusWhere = $includeInactive ? '' : " AND status = 'active'";
        $this->db->query("SELECT * FROM branches WHERE tenant_id = :tid{$statusWhere} ORDER BY name ASC, id ASC");
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    public function getAccessibleBranches($userId, $tenantId, $role)
    {
        if (Authorization::canAccessAllTenantBranches($role)) {
            return $this->getBranchesByTenant($tenantId);
        }

        $this->db->query("
            SELECT DISTINCT b.*, 
                   COALESCE(ub.scope, 'regional') as scope, 
                   COALESCE(ub.status, 'active') as membership_status,
                   r.name as region_name, 
                   r.code as region_code
            FROM branches b
            LEFT JOIN user_branches ub ON ub.branch_id = b.branch_id AND ub.tenant_id = b.tenant_id AND ub.user_id = :uid AND ub.status = 'active'
            LEFT JOIN user_regions ur ON ur.region_id = b.region_id AND ur.tenant_id = b.tenant_id AND ur.user_id = :uid AND ur.status = 'active'
            LEFT JOIN regions r ON r.region_id = b.region_id AND r.tenant_id = b.tenant_id
            WHERE b.tenant_id = :tid AND b.status = 'active'
              AND (ub.id IS NOT NULL OR ur.id IS NOT NULL)
            ORDER BY b.name ASC, b.id ASC
        ");
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet() ?: [];
    }

    public function userCanAccessBranch($userId, $tenantId, $role, $branchId)
    {
        $branch = $this->getBranchById($branchId, $tenantId);
        if (!$branch) {
            return false;
        }

        if (Authorization::canAccessAllTenantBranches($role)) {
            return true;
        }

        // Direct branch assignment
        $this->db->query("SELECT b.branch_id FROM user_branches ub INNER JOIN branches b ON b.branch_id = ub.branch_id AND b.tenant_id = ub.tenant_id INNER JOIN users u ON u.user_id = ub.user_id AND u.tenant_id = ub.tenant_id WHERE u.user_id = :uid AND u.tenant_id = :tid AND u.status = 'active' AND ub.branch_id = :bid AND ub.status = 'active' AND b.status = 'active' LIMIT 1");
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':bid', $branchId);
        if ((bool) $this->db->single()) {
            return true;
        }

        // Regional supervisor assignment: branch belongs to a region assigned to this user
        if (!empty($branch->region_id)) {
            $this->db->query("SELECT ur.id FROM user_regions ur INNER JOIN regions r ON r.region_id = ur.region_id AND r.tenant_id = ur.tenant_id WHERE ur.user_id = :uid AND ur.tenant_id = :tid AND ur.region_id = :rid AND ur.status = 'active' AND r.status = 'active' LIMIT 1");
            $this->db->bind(':uid', $userId);
            $this->db->bind(':tid', $tenantId);
            $this->db->bind(':rid', $branch->region_id);
            if ((bool) $this->db->single()) {
                return true;
            }
        }

        return false;
    }

    public function getBranchById($branchId, $tenantId, $includeInactive = false)
    {
        $statusWhere = $includeInactive ? '' : " AND status = 'active'";
        $isNumeric = is_numeric($branchId);
        $idClause = $isNumeric ? "(branch_id = :bid OR id = :bid_num)" : "branch_id = :bid";
        $this->db->query("SELECT * FROM branches WHERE {$idClause} AND tenant_id = :tid{$statusWhere} LIMIT 1");
        $this->db->bind(':bid', (string)$branchId);
        if ($isNumeric) {
            $this->db->bind(':bid_num', (int)$branchId);
        }
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function getBranchBySlug($tenantId, $slug)
    {
        $this->db->query("SELECT * FROM branches WHERE tenant_id = :tid AND slug = :slug LIMIT 1");
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':slug', $slug);
        return $this->db->single();
    }

    public function createBranch($tenantId, $data)
    {
        $regionId = !empty($data['region_id']) ? $data['region_id'] : null;
        $this->db->query("INSERT INTO branches (branch_id, tenant_id, region_id, name, slug, address, location, status, created_at, updated_at) VALUES (:bid, :tid, :rid, :name, :slug, :address, :location, :status, NOW(), NOW())");
        $this->db->bind(':bid', $data['branch_id'] ?? $this->publicId());
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':rid', $regionId);
        $this->db->bind(':name', $data['name']);
        $this->db->bind(':slug', $data['slug']);
        $this->db->bind(':address', $data['address'] ?? null);
        $this->db->bind(':location', $data['location'] ?? null);
        $this->db->bind(':status', $data['status'] ?? 'active');
        return $this->db->execute();
    }

    public function updateBranch($branchId, $tenantId, $data)
    {
        $hasRegion = array_key_exists('region_id', $data);
        $regionSql = $hasRegion ? ", region_id = :rid" : "";

        $this->db->query("UPDATE branches SET name = :name, slug = :slug, address = :address, location = :location, status = :status{$regionSql}, updated_at = NOW() WHERE branch_id = :bid AND tenant_id = :tid");
        $this->db->bind(':bid', $branchId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':name', $data['name']);
        $this->db->bind(':slug', $data['slug']);
        $this->db->bind(':address', $data['address'] ?? null);
        $this->db->bind(':location', $data['location'] ?? null);
        $this->db->bind(':status', $data['status'] ?? 'active');
        if ($hasRegion) {
            $this->db->bind(':rid', !empty($data['region_id']) ? $data['region_id'] : null);
        }
        return $this->db->execute();
    }

    public function deactivateBranch($branchId, $tenantId)
    {
        $this->db->query("UPDATE branches SET status = 'inactive', updated_at = NOW() WHERE branch_id = :bid AND tenant_id = :tid");
        $this->db->bind(':bid', $branchId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->execute();
    }

    public function getUserBranches($userId, $tenantId)
    {
        $this->db->query("SELECT b.*, ub.scope, ub.status as membership_status FROM user_branches ub INNER JOIN branches b ON b.branch_id = ub.branch_id AND b.tenant_id = ub.tenant_id WHERE ub.user_id = :uid AND ub.tenant_id = :tid AND ub.status = 'active' AND b.status = 'active' ORDER BY b.name ASC");
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    public function assignUserToBranch($userId, $tenantId, $branchId, $scope = 'assigned')
    {
        if (!$this->getAuthenticatedUser($userId, $tenantId) || !$this->getBranchById($branchId, $tenantId, true)) {
            return false;
        }
        if (!in_array($scope, ['assigned', 'manager', 'all', 'coordinator'], true)) {
            return false;
        }
        $scope = ($scope === 'coordinator') ? 'assigned' : $scope;
        if (false) {
            return false;
        }

        $this->db->query("INSERT INTO user_branches (user_id, tenant_id, branch_id, scope, status, created_at, updated_at) VALUES (:uid, :tid, :bid, :scope, 'active', NOW(), NOW()) ON DUPLICATE KEY UPDATE scope = VALUES(scope), status = 'active', updated_at = NOW()");
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':bid', $branchId);
        $this->db->bind(':scope', $scope);
        return $this->db->execute();
    }

    public function getUsersByBranch($branchId, $tenantId)
    {
        $this->db->query("SELECT u.id, u.user_id, u.email, u.name, u.role, u.status, ub.scope, ub.status as membership_status FROM user_branches ub INNER JOIN users u ON u.user_id = ub.user_id AND u.tenant_id = ub.tenant_id WHERE ub.branch_id = :bid AND ub.tenant_id = :tid AND ub.status = 'active' ORDER BY u.name ASC, u.id ASC");
        $this->db->bind(':bid', $branchId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    public function removeUserFromBranch($userId, $tenantId, $branchId)
    {
        $this->db->query("UPDATE user_branches SET status = 'inactive', updated_at = NOW() WHERE user_id = :uid AND tenant_id = :tid AND branch_id = :bid");
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':bid', $branchId);
        return $this->db->execute();
    }

    public function getMembersByBranch($branchId, $tenantId)
    {
        $this->db->query("SELECT m.*, mb.status as branch_membership_status, mb.is_primary, mb.joined_at, mb.left_at FROM member_branches mb INNER JOIN members m ON m.member_id = mb.member_id AND m.tenant_id = mb.tenant_id WHERE mb.branch_id = :bid AND mb.tenant_id = :tid AND mb.status = 'active' ORDER BY m.last_name ASC, m.first_name ASC, m.id ASC");
        $this->db->bind(':bid', $branchId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    public function assignMemberToBranch($memberId, $tenantId, $branchId, $isPrimary = false)
    {
        if (!$this->getMemberById($memberId, $tenantId) || !$this->getBranchById($branchId, $tenantId, true)) {
            return false;
        }

        $this->db->query("INSERT INTO member_branches (member_id, tenant_id, branch_id, status, is_primary, created_at, updated_at) VALUES (:mid, :tid, :bid, 'active', :primary, NOW(), NOW()) ON DUPLICATE KEY UPDATE status = 'active', is_primary = VALUES(is_primary), left_at = NULL, updated_at = NOW()");
        $this->db->bind(':mid', $memberId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':bid', $branchId);
        $this->db->bind(':primary', $isPrimary ? 1 : 0);
        return $this->db->execute();
    }

    public function removeMemberFromBranch($memberId, $tenantId, $branchId)
    {
        $this->db->query("UPDATE member_branches SET status = 'inactive', is_primary = 0, left_at = CURDATE(), updated_at = NOW() WHERE member_id = :mid AND tenant_id = :tid AND branch_id = :bid");
        $this->db->bind(':mid', $memberId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':bid', $branchId);
        return $this->db->execute();
    }

    public function getNetworkOverview($tenantId, array $branchIds)
    {
        if (empty($branchIds)) {
            return [
                'total_fellowships' => 0,
                'active_fellowships' => 0,
                'total_members' => 0,
                'total_attendance' => 0,
                'upcoming_events' => 0,
                'branches' => []
            ];
        }

        $placeholders = [];
        $params = [':tid' => $tenantId];
        foreach ($branchIds as $idx => $bId) {
            $key = ':bid_' . $idx;
            $placeholders[] = $key;
            $params[$key] = $bId;
        }
        $inClause = implode(',', $placeholders);

        $this->db->query("SELECT * FROM branches WHERE tenant_id = :tid AND branch_id IN ({$inClause}) ORDER BY name ASC");
        foreach ($params as $k => $v) {
            $this->db->bind($k, $v);
        }
        $branches = $this->db->resultSet() ?: [];

        $branchList = [];
        $totalMembers = 0;
        $totalAttendance = 0;
        $upcomingEventsTotal = 0;

        foreach ($branches as $branch) {
            $bId = $branch->branch_id;
            
            $this->db->query("SELECT COUNT(DISTINCT member_id) as count FROM member_branches WHERE tenant_id = :tid AND branch_id = :bid AND status = 'active'");
            $this->db->bind(':tid', $tenantId);
            $this->db->bind(':bid', $bId);
            $mRow = $this->db->single();
            $memberCount = (int) ($mRow->count ?? 0);
            $totalMembers += $memberCount;

            $this->db->query("SELECT COUNT(*) as count FROM events WHERE tenant_id = :tid AND branch_id = :bid AND event_date >= CURDATE()");
            $this->db->bind(':tid', $tenantId);
            $this->db->bind(':bid', $bId);
            $eRow = $this->db->single();
            $eventCount = (int) ($eRow->count ?? 0);
            $upcomingEventsTotal += $eventCount;

            $this->db->query("SELECT COUNT(*) as count FROM attendance a INNER JOIN events e ON e.event_id = a.event_id AND e.tenant_id = a.tenant_id WHERE a.tenant_id = :tid AND e.branch_id = :bid");
            $this->db->bind(':tid', $tenantId);
            $this->db->bind(':bid', $bId);
            $aRow = $this->db->single();
            $attendanceCount = (int) ($aRow->count ?? 0);
            $totalAttendance += $attendanceCount;

            $this->db->query("SELECT u.user_id, u.name, u.email, u.role, ub.scope, ub.status FROM user_branches ub INNER JOIN users u ON u.user_id = ub.user_id AND u.tenant_id = ub.tenant_id WHERE ub.tenant_id = :tid AND ub.branch_id = :bid AND ub.status = 'active' AND ub.scope = 'manager' LIMIT 1");
            $this->db->bind(':tid', $tenantId);
            $this->db->bind(':bid', $bId);
            $admin = $this->db->single();

            $pendingInvite = null;
            if ($this->tableHasColumn('invitations', 'branch_id')) {
                $this->db->query("SELECT email, role, created_at, expires_at FROM invitations WHERE tenant_id = :tid AND branch_id = :bid AND status = 'pending' AND expires_at > NOW() ORDER BY id DESC LIMIT 1");
                $this->db->bind(':tid', $tenantId);
                $this->db->bind(':bid', $bId);
                $pendingInvite = $this->db->single();
            }

            $branchList[] = [
                'branch_id' => $branch->branch_id,
                'name' => $branch->name,
                'slug' => $branch->slug,
                'address' => $branch->address,
                'location' => $branch->location,
                'status' => $branch->status,
                'member_count' => $memberCount,
                'upcoming_events_count' => $eventCount,
                'attendance_count' => $attendanceCount,
                'head' => $admin ? [
                    'user_id' => $admin->user_id,
                    'name' => $admin->name,
                    'email' => $admin->email,
                    'role' => $admin->role
                ] : null,
                'pending_invite' => $pendingInvite,
                'needs_attention' => (!$admin && !$pendingInvite)
            ];
        }

        return [
            'total_fellowships' => count($branches),
            'active_fellowships' => count(array_filter($branches, fn($b) => $b->status === 'active')),
            'total_members' => $totalMembers,
            'total_attendance' => $totalAttendance,
            'upcoming_events' => $upcomingEventsTotal,
            'branches' => $branchList
        ];
    }

    public function getCoordinatorsByTenant($tenantId)
    {
        $this->db->query("
            SELECT u.user_id, u.id, u.name, u.email, u.role, u.status, u.created_at
            FROM users u
            WHERE u.tenant_id = :tid AND u.status = 'active' AND (u.role = 'fellowship_coordinator' OR u.role = 'super_admin' OR u.role = 'pastor')
            ORDER BY u.name ASC
        ");
        $this->db->bind(':tid', $tenantId);
        $users = $this->db->resultSet() ?: [];

        $results = [];
        foreach ($users as $user) {
            $uid = $user->user_id ?? $user->id;
            $this->db->query("
                SELECT b.branch_id, b.name, b.slug, b.status, ub.scope
                FROM user_branches ub
                INNER JOIN branches b ON b.branch_id = ub.branch_id AND b.tenant_id = ub.tenant_id
                WHERE ub.user_id = :uid AND ub.tenant_id = :tid AND ub.status = 'active'
                ORDER BY b.name ASC
            ");
            $this->db->bind(':uid', $uid);
            $this->db->bind(':tid', $tenantId);
            $branches = $this->db->resultSet() ?: [];

            $results[] = [
                'user_id' => $uid,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'status' => $user->status,
                'assigned_branches' => $branches,
                'assigned_branch_count' => count($branches)
            ];
        }

        return $results;
    }

    public function assignCoordinatorBranches($userId, $tenantId, array $branchIds)
    {
        $user = $this->getAuthenticatedUser($userId, $tenantId);
        if (!$user) {
            return false;
        }

        if (!in_array($user->role, ['super_admin', 'pastor', 'fellowship_coordinator'], true)) {
            $this->db->query("UPDATE users SET role = 'fellowship_coordinator', updated_at = NOW() WHERE user_id = :uid AND tenant_id = :tid");
            $this->db->bind(':uid', $userId);
            $this->db->bind(':tid', $tenantId);
            $this->db->execute();
        }

        $this->db->query("UPDATE user_branches SET status = 'inactive', updated_at = NOW() WHERE user_id = :uid AND tenant_id = :tid");
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        $this->db->execute();

        foreach ($branchIds as $bId) {
            $b = $this->getBranchById($bId, $tenantId, true);
            if ($b) {
                $this->assignUserToBranch($userId, $tenantId, $bId, 'assigned');
            }
        }

        return true;
    }

    public function revokeCoordinator($userId, $tenantId)
    {
        $user = $this->getAuthenticatedUser($userId, $tenantId);
        if (!$user) {
            return false;
        }

        $this->db->query("UPDATE user_branches SET status = 'inactive', updated_at = NOW() WHERE user_id = :uid AND tenant_id = :tid");
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        $this->db->execute();

        if ($user->role === 'fellowship_coordinator') {
            $this->db->query("UPDATE users SET role = 'member', updated_at = NOW() WHERE user_id = :uid AND tenant_id = :tid");
            $this->db->bind(':uid', $userId);
            $this->db->bind(':tid', $tenantId);
            $this->db->execute();
        }

        return true;
    }

    public function getBranchesWithAdmins($tenantId, array $branchIds = [])
    {
        $placeholders = [];
        $params = [':tid' => $tenantId];
        $filterSql = "";
        if (!empty($branchIds)) {
            foreach ($branchIds as $idx => $bId) {
                $key = ':bid_' . $idx;
                $placeholders[] = $key;
                $params[$key] = $bId;
            }
            $filterSql = " AND b.branch_id IN (" . implode(',', $placeholders) . ")";
        }

        $this->db->query("
            SELECT b.*,
                   u.user_id as head_user_id, u.name as head_name, u.email as head_email, u.role as head_role,
                   (SELECT COUNT(DISTINCT mb.member_id) FROM member_branches mb WHERE mb.branch_id = b.branch_id AND mb.tenant_id = b.tenant_id AND mb.status = 'active') as member_count
            FROM branches b
            LEFT JOIN user_branches ub ON ub.branch_id = b.branch_id AND ub.tenant_id = b.tenant_id AND ub.status = 'active' AND ub.scope = 'manager'
            LEFT JOIN users u ON u.user_id = ub.user_id AND u.tenant_id = ub.tenant_id AND u.status = 'active'
            WHERE b.tenant_id = :tid {$filterSql}
            ORDER BY b.name ASC
        ");
        foreach ($params as $k => $v) {
            $this->db->bind($k, $v);
        }
        $rows = $this->db->resultSet() ?: [];

        $hasBranchInvite = $this->tableHasColumn('invitations', 'branch_id');
        $branchesMap = [];
        $nameMap = [];

        foreach ($rows as $row) {
            $bId = $row->branch_id;
            $cleanName = strtolower(trim($row->name ?? ''));
            $matchKey = null;

            if ($bId && isset($branchesMap[$bId])) {
                $matchKey = $bId;
            } elseif ($cleanName !== '' && isset($nameMap[$cleanName])) {
                $matchKey = $nameMap[$cleanName];
            }

            if ($matchKey === null) {
                $branchItem = clone $row;
                $branchItem->admins = [];
                $branchItem->head = null;
                $branchItem->pending_invite = null;

                if ($hasBranchInvite && !empty($bId)) {
                    $this->db->query("SELECT id, email, role, created_at, expires_at FROM invitations WHERE tenant_id = :tid AND branch_id = :bid AND status = 'pending' AND expires_at > NOW() ORDER BY id DESC LIMIT 1");
                    $this->db->bind(':tid', $tenantId);
                    $this->db->bind(':bid', $bId);
                    $branchItem->pending_invite = $this->db->single();
                }

                $primaryKey = $bId ?: $cleanName;
                $branchesMap[$primaryKey] = $branchItem;
                if ($cleanName !== '') {
                    $nameMap[$cleanName] = $primaryKey;
                }
                $matchKey = $primaryKey;
            }

            if (!empty($row->head_user_id)) {
                $alreadyAdded = false;
                foreach ($branchesMap[$matchKey]->admins as $adm) {
                    if (($adm['user_id'] ?? null) === $row->head_user_id) {
                        $alreadyAdded = true;
                        break;
                    }
                }
                if (!$alreadyAdded) {
                    $adminObj = [
                        'user_id' => $row->head_user_id,
                        'name' => $row->head_name,
                        'email' => $row->head_email,
                        'role' => $row->head_role
                    ];
                    $branchesMap[$matchKey]->admins[] = $adminObj;
                    if ($branchesMap[$matchKey]->head === null) {
                        $branchesMap[$matchKey]->head = $adminObj;
                    }
                }
            }
        }

        foreach ($branchesMap as $b) {
            unset($b->head_user_id, $b->head_name, $b->head_email, $b->head_role);
        }

        return array_values($branchesMap);
    }


    public function getTenantBySlug($slug)
    {
        $joinColumn = $this->tableHasColumn('tenants', 'tenant_id') ? 't.tenant_id' : 't.id';
        $this->db->query("SELECT t.id, " . ($this->tableHasColumn('tenants', 'tenant_id') ? "t.tenant_id, " : "") . "t.name, t.slug, t.created_at, b.logo_url as logo, 
                                 COALESCE(b.primary_color, '#0F172A') as primary_color, 
                                 COALESCE(b.secondary_color, '#EAB308') as secondary_color
                          FROM tenants t
                          LEFT JOIN branding b ON b.tenant_id = {$joinColumn}
                          WHERE t.slug = :slug");
        $this->db->bind(':slug', $slug);
        return $this->db->single();
    }

    public function getTenantPublicById($id)
    {
        $joinColumn = $this->tableHasColumn('tenants', 'tenant_id') ? 't.tenant_id' : 't.id';
        $where = $this->tableHasColumn('tenants', 'tenant_id')
            ? (is_numeric($id) ? "(t.id = :id OR t.tenant_id = :id)" : "t.tenant_id = :id")
            : "t.id = :id";
        $this->db->query("SELECT t.id, " . ($this->tableHasColumn('tenants', 'tenant_id') ? "t.tenant_id, " : "") . "t.name, t.slug, t.created_at, b.logo_url as logo, 
                                 COALESCE(b.primary_color, '#0F172A') as primary_color, 
                                 COALESCE(b.secondary_color, '#EAB308') as secondary_color
                          FROM tenants t
                          LEFT JOIN branding b ON b.tenant_id = {$joinColumn}
                          WHERE {$where}");
        $this->db->bind(':id', $id);
        return $this->db->single();
    }

    public function getTenantBranding($tenantId)
    {
        $joinColumn = $this->tableHasColumn('tenants', 'tenant_id') ? 't.tenant_id' : 't.id';
        $where = $this->tableHasColumn('tenants', 'tenant_id')
            ? (is_numeric($tenantId) ? "(t.id = :id OR t.tenant_id = :id)" : "t.tenant_id = :id")
            : "t.id = :id";
        $this->db->query("SELECT b.logo_url as logo, 
                                 COALESCE(b.primary_color, '#0F172A') as primary_color, 
                                 COALESCE(b.secondary_color, '#EAB308') as secondary_color, 
                                 t.name 
                          FROM tenants t
                          LEFT JOIN branding b ON b.tenant_id = {$joinColumn}
                          WHERE {$where}");
        $this->db->bind(':id', $tenantId);
        return $this->db->single();
    }

    public function updateTenantBranding($tenantId, $data)
    {
        $tenant = $this->resolveOnboardingTenant($tenantId);
        if (!$tenant) {
            return false;
        }
        $tenantNumericId = $tenant['id'];
        $tenantPublicId = $tenant['tenant_id'];

        $profileFields = [
            'name' => $data['name'] ?? null,
            'ministry_type' => $data['organization_type'] ?? ($data['ministry_type'] ?? null),
            'denomination' => $data['denomination'] ?? null,
            'location' => $data['location'] ?? null,
            'contact_email' => $data['contact_email'] ?? null,
            'contact_phone' => $data['contact_phone'] ?? null,
            'website' => $data['website'] ?? null,
        ];

        $updates = [];
        foreach ($profileFields as $field => $value) {
            if ($value !== null && trim((string) $value) !== '' && $this->tableHasColumnStrict('tenants', $field)) {
                $updates[] = "{$field} = :{$field}";
            }
        }

        try {
            $this->db->beginTransaction();

            if ($updates) {
                $this->db->queryStrict("UPDATE tenants SET " . implode(', ', $updates) . " WHERE id = :tenant_id");
                foreach ($profileFields as $field => $value) {
                    if ($value !== null && trim((string) $value) !== '' && in_array("{$field} = :{$field}", $updates, true)) {
                        $this->db->bindStrict(":{$field}", trim((string) $value));
                    }
                }
                $this->db->bindStrict(':tenant_id', $tenantNumericId, PDO::PARAM_INT);
                if (!$this->db->executeStrict()) {
                    throw new RuntimeException('Tenant profile update failed');
                }
            }

            $brandingFields = [];
            if (isset($data['logo_url']) && is_string($data['logo_url']) && trim($data['logo_url']) !== '') {
                $brandingFields['logo_url'] = trim($data['logo_url']);
            }
            foreach (['primary_color' => 'primary_color', 'secondary_color' => 'secondary_color'] as $input => $column) {
                if (isset($data[$input]) && is_scalar($data[$input]) && trim((string) $data[$input]) !== '') {
                    $brandingFields[$column] = trim((string) $data[$input]);
                }
            }

            if ($brandingFields) {
                $this->db->queryStrict("SELECT tenant_id FROM branding WHERE tenant_id = :tid");
                $this->db->bindStrict(':tid', $tenantPublicId);
                $existingBranding = $this->db->singleStrict();
                if (!$existingBranding) {
                    $this->db->queryStrict("INSERT INTO branding (tenant_id, logo_url, primary_color, secondary_color, created_at, updated_at) VALUES (:tid, :logo, :primary, :secondary, NOW(), NOW())");
                    $this->db->bindStrict(':tid', $tenantPublicId);
                    $this->db->bindStrict(':logo', null);
                    $this->db->bindStrict(':primary', $brandingFields['primary_color'] ?? '#0F172A');
                    $this->db->bindStrict(':secondary', $brandingFields['secondary_color'] ?? '#EAB308');
                } else {
                    $sets = [];
                    foreach ($brandingFields as $column => $value) {
                        $sets[] = "{$column} = :{$column}";
                    }
                    $sets[] = 'updated_at = NOW()';
                    $this->db->queryStrict('UPDATE branding SET ' . implode(', ', $sets) . ' WHERE tenant_id = :tid');
                    foreach ($brandingFields as $column => $value) {
                        $this->db->bindStrict(":{$column}", $value);
                    }
                    $this->db->bindStrict(':tid', $tenantPublicId);
                }
                if (!$this->db->executeStrict()) {
                    throw new RuntimeException('Tenant branding update failed');
                }
            }

            return $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Onboarding organization profile update failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Member Management
     */
    public function getMembersByTenant($tenantId)
    {
        $this->db->query("SELECT * FROM members WHERE tenant_id = :id ORDER BY last_name ASC, first_name ASC, id DESC");
        $this->db->bind(':id', $tenantId);
        return $this->db->resultSet();
    }

    public function getMembersByTenantPaginated(string $tenantId, int $limit = 50, int $offset = 0, ?string $status = null, ?string $search = null, ?string $branchId = null): array
    {
        $params = [':tid' => $tenantId];
        $from = "members m";
        $where = ["m.tenant_id = :tid"];

        if (!empty($branchId)) {
            $from = "members m INNER JOIN member_branches mb ON mb.member_id = m.member_id AND mb.tenant_id = m.tenant_id";
            $where[] = "(mb.branch_id = :bid OR mb.branch_id = :bid_raw)";
            $where[] = "mb.status = 'active'";
            $params[':bid'] = $branchId;
            $params[':bid_raw'] = $branchId;
        }

        if ($status !== null && $status !== '') {
            $where[] = "m.status = :status";
            $params[':status'] = $status;
        }

        if ($search !== null && $search !== '') {
            $where[] = "(m.first_name LIKE :search OR m.last_name LIKE :search OR m.email LIKE :search OR m.phone LIKE :search)";
            $params[':search'] = '%' . $search . '%';
        }

        $sql = "SELECT m.* FROM {$from} WHERE " . implode(' AND ', $where) . " ORDER BY m.last_name ASC, m.first_name ASC, m.id DESC LIMIT :limit OFFSET :offset";
        $this->db->queryStrict($sql);
        foreach ($params as $k => $v) {
            $this->db->bindStrict($k, $v);
        }
        $this->db->bindStrict(':limit', $limit, PDO::PARAM_INT);
        $this->db->bindStrict(':offset', $offset, PDO::PARAM_INT);
        return $this->db->resultSetStrict();
    }

    public function getMemberCountFiltered(string $tenantId, ?string $status = null, ?string $search = null, ?string $branchId = null): int
    {
        $params = [':tid' => $tenantId];
        $from = "members m";
        $where = ["m.tenant_id = :tid"];

        if (!empty($branchId)) {
            $from = "members m INNER JOIN member_branches mb ON mb.member_id = m.member_id AND mb.tenant_id = m.tenant_id";
            $where[] = "(mb.branch_id = :bid OR mb.branch_id = :bid_raw)";
            $where[] = "mb.status = 'active'";
            $params[':bid'] = $branchId;
            $params[':bid_raw'] = $branchId;
        }

        if ($status !== null && $status !== '') {
            $where[] = "m.status = :status";
            $params[':status'] = $status;
        }

        if ($search !== null && $search !== '') {
            $where[] = "(m.first_name LIKE :search OR m.last_name LIKE :search OR m.email LIKE :search OR m.phone LIKE :search)";
            $params[':search'] = '%' . $search . '%';
        }

        $sql = "SELECT COUNT(DISTINCT m.id) as count FROM {$from} WHERE " . implode(' AND ', $where);
        $this->db->queryStrict($sql);
        foreach ($params as $k => $v) {
            $this->db->bindStrict($k, $v);
        }
        $row = $this->db->singleStrict();
        return (int) ($row->count ?? 0);
    }

    public function getMemberByEmail($email, $tenantId)
    {
        $tenantIdPublic = $this->getPublicTenantId($tenantId);
        $this->db->query("SELECT * FROM members WHERE email = :email AND tenant_id = :tid LIMIT 1");
        $this->db->bind(':email', strtolower(trim((string) $email)));
        $this->db->bind(':tid', $tenantIdPublic);
        return $this->db->single();
    }

    /**
     * Contact details may be reused by independent memberships in other tenants.
     * This check only reports a boolean and never returns another tenant's data.
     */
    public function hasMemberContactConflict(string $tenantId, ?string $email, ?string $phone, ?string $excludeMemberId = null): bool
    {
        $email = $email !== null ? strtolower(trim($email)) : null;
        $phone = $phone !== null ? trim($phone) : null;
        if (($email === null || $email === '') && ($phone === null || $phone === '')) {
            return false;
        }

        $sql = "SELECT 1 FROM members WHERE tenant_id = :tenant_id AND ((:email IS NOT NULL AND email = :email_match) OR (:phone IS NOT NULL AND phone = :phone_match))";
        if ($excludeMemberId !== null) {
            $sql .= " AND member_id <> :exclude_member_id";
        }
        $sql .= " LIMIT 1";

        $this->db->query($sql);
        $this->db->bind(':tenant_id', $this->getPublicTenantId($tenantId));
        $this->db->bind(':email', $email !== '' ? $email : null);
        $this->db->bind(':email_match', $email !== '' ? $email : null);
        $this->db->bind(':phone', $phone !== '' ? $phone : null);
        $this->db->bind(':phone_match', $phone !== '' ? $phone : null);
        if ($excludeMemberId !== null) {
            $this->db->bind(':exclude_member_id', $excludeMemberId);
        }
        $this->db->single();
        return $this->db->rowCount() > 0;
    }

    /**
     * Return only whether a contact appears in a different tenant.
     * Never expose the matching tenant, member, or any associated history.
     */
    public function hasMemberContactInOtherTenant(string $tenantId, ?string $email, ?string $phone): bool
    {
        $email = $email !== null ? strtolower(trim($email)) : null;
        $phone = $phone !== null ? trim($phone) : null;
        if (($email === null || $email === '') && ($phone === null || $phone === '')) {
            return false;
        }

        $this->db->query("SELECT 1 FROM members WHERE tenant_id <> :tenant_id AND ((:email IS NOT NULL AND email = :email_match) OR (:phone IS NOT NULL AND phone = :phone_match)) LIMIT 1");
        $this->db->bind(':tenant_id', $this->getPublicTenantId($tenantId));
        $this->db->bind(':email', $email !== '' ? $email : null);
        $this->db->bind(':email_match', $email !== '' ? $email : null);
        $this->db->bind(':phone', $phone !== '' ? $phone : null);
        $this->db->bind(':phone_match', $phone !== '' ? $phone : null);
        $this->db->single();
        return $this->db->rowCount() > 0;
    }

    public function getMemberById($id, $tenantId)
    {
        $this->db->query("SELECT * FROM members WHERE member_id = :id AND tenant_id = :tid");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function validateMembersBelongToTenant(array $memberIds, string $tenantId): array
    {
        if (empty($memberIds)) {
            return [];
        }
        $uniqueIds = array_values(array_unique($memberIds));
        $placeholders = [];
        $params = [':tenant_id' => $tenantId];
        foreach ($uniqueIds as $i => $id) {
            $p = ':mid_' . $i;
            $placeholders[] = $p;
            $params[$p] = $id;
        }
        $sql = "SELECT member_id FROM members WHERE tenant_id = :tenant_id AND member_id IN (" . implode(',', $placeholders) . ")";
        $this->db->queryStrict($sql);
        foreach ($params as $k => $v) {
            $this->db->bindStrict($k, $v);
        }
        $rows = $this->db->resultSetStrict();
        $found = [];
        foreach ($rows as $r) {
            $found[$r->member_id] = true;
        }
        $missing = [];
        foreach ($uniqueIds as $id) {
            if (!isset($found[$id])) {
                $missing[] = $id;
            }
        }
        return $missing;
    }

    
    public function getEmailRecipientsByIds(array $memberIds, string $tenantId, ?string $branchId = null)
    {
        if ($memberIds === []) return [];

        $placeholders = [];
        foreach (array_values($memberIds) as $index => $memberId) {
            $placeholders[] = ':member_' . $index;
        }

        $sql = "SELECT m.member_id, m.first_name, m.last_name, m.email, m.phone FROM members m WHERE m.tenant_id = :tenant_id AND (m.status IS NULL OR m.status NOT IN ('archived', 'deleted')) AND m.member_id IN (" . implode(', ', $placeholders) . ")";
        if ($branchId !== null) {
            $sql .= " AND EXISTS (SELECT 1 FROM member_branches mb WHERE mb.member_id = m.member_id AND mb.tenant_id = m.tenant_id AND mb.branch_id = :branch_id AND mb.status = 'active')";
        }
        $sql .= ' ORDER BY m.last_name ASC, m.first_name ASC';

        $this->db->queryStrict($sql);
        $this->db->bindStrict(':tenant_id', $tenantId);
        foreach (array_values($memberIds) as $index => $memberId) {
            $this->db->bindStrict(':member_' . $index, $memberId);
        }
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        return $this->db->resultSetStrict();
    }

    public function getMembersWithEmail(string $tenantId, ?string $branchId = null, int $limit = 500)
    {
        $sql = "SELECT m.member_id, m.first_name, m.last_name, m.email, m.phone FROM members m WHERE m.tenant_id = :tenant_id AND m.status = 'active' AND m.email IS NOT NULL AND m.email != ''";
        if ($branchId !== null) {
            $sql .= " AND EXISTS (SELECT 1 FROM member_branches mb WHERE mb.member_id = m.member_id AND mb.tenant_id = m.tenant_id AND mb.branch_id = :branch_id AND mb.status = 'active')";
        }
        $sql .= ' ORDER BY m.last_name ASC, m.first_name ASC LIMIT :limit';

        $this->db->queryStrict($sql);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $this->db->bindStrict(':limit', $limit);
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        return $this->db->resultSetStrict();
    }

    public function getSmsRecipientsByIds(array $memberIds, string $tenantId, ?string $branchId = null)
    {
        if ($memberIds === []) return [];

        $placeholders = [];
        foreach (array_values($memberIds) as $index => $memberId) {
            $placeholders[] = ':member_' . $index;
        }

        $sql = 'SELECT m.member_id, m.first_name, m.last_name, m.phone, m.email FROM members m WHERE m.tenant_id = :tenant_id AND m.status = \'active\' AND m.member_id IN (' . implode(', ', $placeholders) . ')';
        if ($branchId !== null) {
            $sql .= " AND EXISTS (SELECT 1 FROM member_branches mb WHERE mb.member_id = m.member_id AND mb.tenant_id = m.tenant_id AND mb.branch_id = :branch_id AND mb.status = 'active')";
        }
        $sql .= ' ORDER BY m.last_name ASC, m.first_name ASC';

        $this->db->queryStrict($sql);
        $this->db->bindStrict(':tenant_id', $tenantId);
        foreach (array_values($memberIds) as $index => $memberId) {
            $this->db->bindStrict(':member_' . $index, $memberId);
        }
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        return $this->db->resultSetStrict();
    }

    /**
     * SMS dispatch requires an explicit tenant/member/channel opt-in record.
     * Missing records and query failures are treated as no consent.
     */
    public function hasMemberCommunicationConsent(string $memberId, string $tenantId, string $channel = 'sms'): bool
    {
        if (!in_array($channel, ['sms', 'whatsapp'], true)) {
            return false;
        }

        try {
            $this->db->queryStrict("SELECT consent_status FROM member_communication_consents
                                    WHERE tenant_id = :tenant_id
                                      AND member_id = :member_id
                                      AND channel = :channel
                                    LIMIT 1");
            $this->db->bindStrict(':tenant_id', $tenantId);
            $this->db->bindStrict(':member_id', $memberId);
            $this->db->bindStrict(':channel', $channel);
            $consent = $this->db->singleStrict();
            return $consent && ($consent->consent_status ?? '') === 'opted_in';
        } catch (Throwable $e) {
            error_log('Member communication consent lookup failed closed: ' . $e->getMessage());
            return false;
        }
    }

    public function getTenantSmsGateway(string $tenantId)
    {
        $this->db->queryStrict('SELECT sms_gateway_id, tenant_id, provider, credential_ciphertext, credential_iv, credential_tag, sender_identity, api_url, enabled FROM tenant_sms_gateways WHERE tenant_id = :tenant_id LIMIT 1');
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->singleStrict();
    }

    public function saveTenantSmsGateway(array $gateway): bool
    {
        $this->db->queryStrict('INSERT INTO tenant_sms_gateways (sms_gateway_id, tenant_id, provider, credential_ciphertext, credential_iv, credential_tag, sender_identity, api_url, enabled) VALUES (:sms_gateway_id, :tenant_id, :provider, :credential_ciphertext, :credential_iv, :credential_tag, :sender_identity, :api_url, :enabled) ON DUPLICATE KEY UPDATE provider = VALUES(provider), credential_ciphertext = VALUES(credential_ciphertext), credential_iv = VALUES(credential_iv), credential_tag = VALUES(credential_tag), sender_identity = VALUES(sender_identity), api_url = VALUES(api_url), enabled = VALUES(enabled), updated_at = NOW()');
        $this->db->bindStrict(':sms_gateway_id', $gateway['sms_gateway_id']);
        $this->db->bindStrict(':tenant_id', $gateway['tenant_id']);
        $this->db->bindStrict(':provider', $gateway['provider']);
        $this->db->bindStrict(':credential_ciphertext', $gateway['credential_ciphertext']);
        $this->db->bindStrict(':credential_iv', $gateway['credential_iv']);
        $this->db->bindStrict(':credential_tag', $gateway['credential_tag']);
        $this->db->bindStrict(':sender_identity', $gateway['sender_identity']);
        $this->db->bindStrict(':api_url', $gateway['api_url']);
        $this->db->bindStrict(':enabled', $gateway['enabled'] ? 1 : 0);
        return $this->db->executeStrict();
    }

    public function getSmsCampaignBranchId(string $tenantId, string $requestId)
    {
        $this->db->queryStrict('SELECT branch_id FROM sms_messages WHERE tenant_id = :tenant_id AND request_id = :request_id LIMIT 1');
        $this->db->bindStrict(':tenant_id', $tenantId);
        $this->db->bindStrict(':request_id', $requestId);
        $row = $this->db->singleStrict();
        return $row ? $row->branch_id : null;
    }

    public function getSmsCampaignMessages(string $tenantId, string $requestId, ?string $branchId = null)
    {
        $sql = 'SELECT sms.sms_message_id, sms.request_id, sms.tenant_id, sms.branch_id, sms.member_id, member.first_name, member.last_name, sms.recipient, sms.message_body, sms.provider, sms.provider_message_id, sms.status, sms.error_code, sms.error_message, sms.created_at, sms.sent_at, sms.failed_at FROM sms_messages sms LEFT JOIN members member ON member.member_id = sms.member_id AND member.tenant_id = sms.tenant_id WHERE sms.tenant_id = :tenant_id AND sms.request_id = :request_id';
        if ($branchId !== null) {
            $sql .= ' AND sms.branch_id = :branch_id';
        }
        $sql .= ' ORDER BY sms.created_at ASC';
        $this->db->queryStrict($sql);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $this->db->bindStrict(':request_id', $requestId);
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        return $this->db->resultSetStrict();
    }

    public function createSmsMessage(array $message)
    {
        try {
            $smsMessageId = $this->publicId();
            $this->db->queryStrict("INSERT INTO sms_messages (sms_message_id, request_id, tenant_id, branch_id, member_id, user_id, recipient, message_body, provider, status, created_at) VALUES (:sms_message_id, :request_id, :tenant_id, :branch_id, :member_id, :user_id, :recipient, :message_body, 'httpsms', 'sending', NOW())");
            $this->db->bindStrict(':sms_message_id', $smsMessageId);
            $this->db->bindStrict(':request_id', $message['request_id']);
            $this->db->bindStrict(':tenant_id', $message['tenant_id']);
            $this->db->bindStrict(':branch_id', $message['branch_id']);
            $this->db->bindStrict(':member_id', $message['member_id']);
            $this->db->bindStrict(':user_id', $message['user_id']);
            $this->db->bindStrict(':recipient', $message['recipient']);
            $this->db->bindStrict(':message_body', $message['message_body']);
            return $this->db->executeStrict() ? $smsMessageId : false;
        } catch (Throwable $error) {
            error_log('SMS history insert failed: ' . $error->getMessage());
            return false;
        }
    }

    public function updateSmsMessageStatus(string $smsMessageId, string $tenantId, array $result): bool
    {
        $status = ($result['accepted'] ?? false) === true ? 'queued' : 'failed';
        $this->db->queryStrict('UPDATE sms_messages SET status = :status, provider_message_id = :provider_message_id, error_code = :error_code, error_message = :error_message, failed_at = CASE WHEN :failed_status = \'failed\' THEN NOW() ELSE NULL END WHERE sms_message_id = :sms_message_id AND tenant_id = :tenant_id');
        $this->db->bindStrict(':status', $status);
        $this->db->bindStrict(':provider_message_id', $result['provider_message_id'] ?? null);
        $this->db->bindStrict(':error_code', $result['error_code'] ?? null);
        $this->db->bindStrict(':error_message', $result['error_message'] ?? null);
        $this->db->bindStrict(':failed_status', $status);
        $this->db->bindStrict(':sms_message_id', $smsMessageId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->executeStrict();
    }

    public function getSmsHistory(string $tenantId, ?string $branchId, int $limit = 50)
    {
        $limit = max(1, min(100, $limit));
        $sql = 'SELECT sms.sms_message_id, sms.request_id, sms.tenant_id, sms.branch_id, sms.member_id, member.first_name, member.last_name, sms.recipient, sms.message_body, sms.provider, sms.provider_message_id, sms.status, sms.error_code, sms.error_message, sms.created_at, sms.sent_at, sms.failed_at FROM sms_messages sms LEFT JOIN members member ON member.member_id = sms.member_id AND member.tenant_id = sms.tenant_id WHERE sms.tenant_id = :tenant_id';
        if ($branchId !== null) {
            $sql .= ' AND sms.branch_id = :branch_id';
        }
        $sql .= ' ORDER BY sms.created_at DESC LIMIT ' . $limit;
        $this->db->queryStrict($sql);
        $this->db->bindStrict(':tenant_id', $tenantId);
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        return $this->db->resultSetStrict();
    }

    public function getMemberForUser($userId, $tenantId)
    {
        $this->db->query("SELECT * FROM members WHERE user_id = :uid AND tenant_id = :tid LIMIT 1");
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function getMemberPublicById($id)
    {
        $joinColumn = $this->tableHasColumn('users', 'user_id') ? 'u.user_id' : 'u.id';
        $where = $this->tableHasColumn('members', 'member_id') ? "m.member_id = :id" : "m.id = :id";
        $this->db->query("SELECT m.id, " . ($this->tableHasColumn('members', 'member_id') ? "m.member_id, " : "") . "m.first_name, m.last_name, m.gender, m.created_at as joined_at, u.role
                          FROM members m
                          LEFT JOIN users u ON m.user_id = {$joinColumn}
                          WHERE {$where}");
        $this->db->bind(':id', $id);
        return $this->db->single();
    }

    public function addMember($data)
    {
        $tenantId = $this->getPublicTenantId($data['tenant_id']);
        $userId = isset($data['user_id']) && !empty($data['user_id']) ? $this->getPublicUserId($data['user_id']) : null;
        $email = isset($data['email']) && trim((string) $data['email']) !== ''
            ? strtolower(trim((string) $data['email']))
            : null;
        $phone = isset($data['phone']) && trim((string) $data['phone']) !== ''
            ? trim((string) $data['phone'])
            : null;

        $dob = null;
        if (!empty($data['date_of_birth'])) {
            $dob = $data['date_of_birth'];
        } elseif (!empty($data['birth_month']) && !empty($data['birth_day'])) {
            $m = str_pad((string)(int)$data['birth_month'], 2, '0', STR_PAD_LEFT);
            $d = str_pad((string)(int)$data['birth_day'], 2, '0', STR_PAD_LEFT);
            $y = !empty($data['birth_year']) ? (int)$data['birth_year'] : 2000;
            $dob = "{$y}-{$m}-{$d}";
        }

        if ($this->tableHasColumn('members', 'member_id')) {
            $this->db->query("INSERT INTO members (member_id, tenant_id, user_id, email, phone, date_of_birth, first_name, last_name, status, created_at) VALUES (:member_id, :tenant_id, :user_id, :email, :phone, :dob, :first_name, :last_name, :status, NOW())");
            $this->db->bind(':member_id', $data['member_id'] ?? $this->publicId());
            $this->db->bind(':user_id', $userId);
        } else {
            $this->db->query("INSERT INTO members (tenant_id, email, phone, date_of_birth, first_name, last_name, status, created_at) VALUES (:tenant_id, :email, :phone, :dob, :first_name, :last_name, :status, NOW())");
        }
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':email', $email);
        $this->db->bind(':phone', $phone);
        $this->db->bind(':dob', $dob);
        $this->db->bind(':first_name', $data['first_name']);
        $this->db->bind(':last_name', $data['last_name'] ?? '');
        $this->db->bind(':status', $data['status'] ?? 'active');
        return $this->db->execute();
    }

    public function updateMember($id, $tenantId, $data)
    {
        $fields = [];
        $values = [];

        if (!empty($data['birth_month']) && !empty($data['birth_day'])) {
            $m = str_pad((string)(int)$data['birth_month'], 2, '0', STR_PAD_LEFT);
            $d = str_pad((string)(int)$data['birth_day'], 2, '0', STR_PAD_LEFT);
            $y = !empty($data['birth_year']) ? (int)$data['birth_year'] : 2000;
            $data['date_of_birth'] = "{$y}-{$m}-{$d}";
        }

        foreach (['first_name', 'last_name', 'email', 'phone', 'status', 'date_of_birth'] as $field) {
            if (array_key_exists($field, $data)) {
                $fields[] = "{$field} = :{$field}";
                $value = $data[$field];
                if ($field === 'email') {
                    $value = is_string($value) && trim($value) !== '' ? strtolower(trim($value)) : null;
                } elseif ($field === 'phone') {
                    $value = is_string($value) && trim($value) !== '' ? trim($value) : null;
                }
                $values[":{$field}"] = $value;
            }
        }

        if ($fields) {
            $this->db->query('UPDATE members SET ' . implode(', ', $fields) . ' WHERE member_id = :id AND tenant_id = :tid');
            foreach ($values as $placeholder => $value) {
                $this->db->bind($placeholder, $value);
            }
            $this->db->bind(':id', $id);
            $this->db->bind(':tid', $tenantId);
            if (!$this->db->execute()) {
                return false;
            }
        } elseif (!array_key_exists('department_id', $data)) {
            return true;
        }

        if (array_key_exists('department_id', $data)) {
            $selectedDepartmentId = trim((string) ($data['department_id'] ?? ''));
            $currentDepartments = $this->getMemberDepartments((string) $id, (string) $tenantId);
            foreach ($currentDepartments as $department) {
                if ((string) $department->department_id !== $selectedDepartmentId
                    && !$this->removeMemberFromDepartment((string) $id, (string) $tenantId, (string) $department->department_id)) {
                    return false;
                }
            }

            $hasSelectedDepartment = false;
            foreach ($currentDepartments as $department) {
                if ((string) $department->department_id === $selectedDepartmentId) {
                    $hasSelectedDepartment = true;
                    break;
                }
            }
            if ($selectedDepartmentId !== '' && !$hasSelectedDepartment
                && !$this->assignMemberToDepartment((string) $id, (string) $tenantId, $selectedDepartmentId)) {
                return false;
            }
        }

        return true;
    }

    public function removeMember($id, $tenantId)
    {
        $this->db->query("DELETE FROM members WHERE member_id = :id AND tenant_id = :tid");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->execute();
    }

    public function getDepartmentsByTenant($tenantId)
    {
        $this->db->query("SELECT * FROM departments WHERE tenant_id = :id");
        $this->db->bind(':id', $tenantId);
        return $this->db->resultSet();
    }

    public function addDepartment($tenantId, $name, $userId, $leaderMemberId = null)
    {
        if ($this->tableHasColumn('departments', 'department_id')) {
            $this->db->query("INSERT INTO departments (department_id, tenant_id, user_id, name, leader_member_id, created_at) VALUES (:department_id, :tid, :user_id, :name, :leader, NOW())");
            $this->db->bind(':department_id', $this->publicId());
            $this->db->bind(':user_id', $userId);
            $this->db->bind(':leader', $leaderMemberId);
        } else {
            $this->db->query("INSERT INTO departments (tenant_id, name, created_at) VALUES (:tid, :name, NOW())");
        }
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':name', $name);
        return $this->db->execute();
    }

    public function removeDepartment($id, $tenantId)
    {
        $this->db->query("DELETE FROM departments WHERE department_id = :id AND tenant_id = :tid");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->execute();
    }

    public function getDepartmentById($id, $tenantId)
    {
        $this->db->query("SELECT * FROM departments WHERE department_id = :id AND tenant_id = :tid");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function getDepartmentByName($tenantId, $name, $excludeId = null)
    {
        $excludeSql = $excludeId === null ? '' : ' AND department_id != :exclude_id';
        $this->db->query("SELECT department_id FROM departments WHERE tenant_id = :tid AND name = :name{$excludeSql} LIMIT 1");
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':name', trim((string)$name));
        if ($excludeId !== null) {
            $this->db->bind(':exclude_id', $excludeId);
        }
        return $this->db->single();
    }

    public function createDepartmentRecord($tenantId, $data)
    {
        if ($this->tableHasColumn('departments', 'department_id')) {
            $departmentPublicId = $this->publicId();
            $this->db->query("INSERT INTO departments (department_id, tenant_id, user_id, name, description, leader_member_id, status, created_at, updated_at) VALUES (:department_id, :tid, :user_id, :name, :desc, :leader, :status, NOW(), NOW())");
            $this->db->bind(':department_id', $departmentPublicId);
            $this->db->bind(':user_id', $data['user_id']);
            
        } else {
            $departmentPublicId = null;
            $this->db->query("INSERT INTO departments (tenant_id, name, description, leader_id, status, created_at, updated_at) VALUES (:tid, :name, :desc, :leader, :status, NOW(), NOW())");
        }
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':name', $data['name']);
        $this->db->bind(':desc', $data['description'] ?? null);
        $this->db->bind(':leader', $data['leader_id'] ?? null);
        $this->db->bind(':status', $data['status'] ?? 'active');
        
        if ($this->db->execute()) {
            return $departmentPublicId ?? $this->db->lastInsertId();
        }
        return false;
    }

    public function updateDepartmentRecord($id, $tenantId, $data)
    {
        $this->db->query("UPDATE departments SET name = :name, description = :desc, leader_member_id = :leader, status = :status, updated_at = NOW() WHERE department_id = :id AND tenant_id = :tid");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':name', $data['name']);
        $this->db->bind(':desc', $data['description'] ?? null);
        $this->db->bind(':leader', $data['leader_id'] ?? null);
        $this->db->bind(':status', $data['status'] ?? 'active');
        return $this->db->execute();
    }

    public function deleteDepartmentRecord($id, $tenantId)
    {
        $this->db->query("UPDATE departments SET status = 'inactive', updated_at = NOW() WHERE department_id = :id AND tenant_id = :tid");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->execute();
    }

    /**
     * Finance
     */
    public function getTransactionsByTenant($tenantId)
    {
        $this->db->query("SELECT * FROM finances WHERE tenant_id = :id ORDER BY transaction_date DESC, id DESC");
        $this->db->bind(':id', $tenantId);
        return $this->db->resultSet();
    }

    public function getTransactionsByTenantPaginated(string $tenantId, int $limit = 50, int $offset = 0, ?string $type = null, ?string $accountId = null, ?string $branchId = null): array
    {
        $where = ["tenant_id = :tid"];
        $params = [':tid' => $tenantId];

        if (!empty($branchId)) {
            if (!$this->supportsBranchScopedFinanceData()) {
                throw new RuntimeException('Branch-scoped transactions are unavailable without finance branch ownership');
            }
            $where[] = "(branch_id = :bid OR branch_id = :bid_raw)";
            $params[':bid'] = $branchId;
            $params[':bid_raw'] = $branchId;
        }

        if ($type !== null && in_array($type, ['income', 'expense'], true)) {
            $where[] = "type = :type";
            $params[':type'] = $type;
        }

        if ($accountId !== null && $accountId !== '') {
            $where[] = "account_id = :account_id";
            $params[':account_id'] = $accountId;
        }

        $sql = "SELECT * FROM finances WHERE " . implode(' AND ', $where) . " ORDER BY transaction_date DESC, id DESC LIMIT :limit OFFSET :offset";
        $this->db->queryStrict($sql);
        foreach ($params as $k => $v) {
            $this->db->bindStrict($k, $v);
        }
        $this->db->bindStrict(':limit', $limit, PDO::PARAM_INT);
        $this->db->bindStrict(':offset', $offset, PDO::PARAM_INT);
        return $this->db->resultSetStrict();
    }

    public function getTransactionsCount(string $tenantId, ?string $type = null, ?string $accountId = null, ?string $branchId = null): int
    {
        $where = ["tenant_id = :tid"];
        $params = [':tid' => $tenantId];

        if (!empty($branchId)) {
            if (!$this->supportsBranchScopedFinanceData()) {
                throw new RuntimeException('Branch-scoped transaction counts are unavailable without finance branch ownership');
            }
            $where[] = "(branch_id = :bid OR branch_id = :bid_raw)";
            $params[':bid'] = $branchId;
            $params[':bid_raw'] = $branchId;
        }

        if ($type !== null && in_array($type, ['income', 'expense'], true)) {
            $where[] = "type = :type";
            $params[':type'] = $type;
        }

        if ($accountId !== null && $accountId !== '') {
            $where[] = "account_id = :account_id";
            $params[':account_id'] = $accountId;
        }

        $sql = "SELECT COUNT(*) as count FROM finances WHERE " . implode(' AND ', $where);
        $this->db->queryStrict($sql);
        foreach ($params as $k => $v) {
            $this->db->bindStrict($k, $v);
        }
        $row = $this->db->singleStrict();
        return (int) ($row->count ?? 0);
    }

    public function addTransaction($data)
    {
        if ($this->tableHasColumn('finances', 'transaction_id')) {
            $this->db->query("
                INSERT INTO finances 
                    (transaction_id, tenant_id, user_id, amount, type, category_id, description, transaction_date, account_id, reference_number, status, created_at) 
                VALUES 
                    (:transaction_id, :tid, :uid, :amt, :type, :cat, :desc, :date, :aid, :ref, 'completed', NOW())
            ");
            $this->db->bind(':transaction_id', $data['transaction_id'] ?? $this->publicId());
        } else {
            $this->db->query("
                INSERT INTO finances 
                    (tenant_id, amount, type, category_id, description, transaction_date, account_id, reference_number, created_by, status, created_at) 
                VALUES 
                    (:tid, :amt, :type, :cat, :desc, :date, :aid, :ref, :uid, 'completed', NOW())
            ");
        }
        $this->db->bind(':tid', $data['tenant_id']);
        $this->db->bind(':amt', $data['amount']);
        $this->db->bind(':type', $data['type']);
        $this->db->bind(':cat', $data['category_id'] ?? null);
        $this->db->bind(':desc', $data['description'] ?? '');
        $this->db->bind(':date', $data['date']);
        $this->db->bind(':aid', $data['account_id'] ?? null);
        $this->db->bind(':ref', $data['reference_number'] ?? null);
        $this->db->bind(':uid', $data['recorded_by'] ?? null);
        return $this->db->execute();
    }

    public function getOrCreateMainAccount($tenantId, $userId)
    {
        $this->db->query("SELECT * FROM finance_accounts WHERE tenant_id = :tid AND account_type = 'main' AND status = 'active' LIMIT 1");
        $this->db->bind(':tid', $tenantId);
        $main = $this->db->single();
        if ($main) {
            return $main->account_id;
        }

        // Auto-create a default main account
        $data = [
            'account_name' => 'Main Treasury Account',
            'account_type' => 'main',
            'opening_balance' => 0.00
        ];
        return $this->createFinanceAccount($tenantId, $userId, $data);
    }

    public function updateAccountBalance($accountId, $tenantId, $amount, $type)
    {
        $operator = ($type === 'income') ? '+' : '-';
        
        $this->db->query("
            UPDATE finance_accounts 
            SET current_balance = current_balance {$operator} :amount 
            WHERE id = :id AND tenant_id = :tid
        ");
        $this->db->bind(':id', $accountId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':amount', $amount);
        return $this->db->execute();
    }

    public function recordTransactionAtomically($data)
    {
        if (!empty($data['branch_id']) && !$this->supportsBranchScopedFinanceData(true)) {
            throw new RuntimeException('Branch-scoped transaction writes are unavailable without finance and account branch ownership');
        }

        try {
            $this->db->beginTransaction();

            $this->db->query("SELECT id, status, current_balance FROM finance_accounts WHERE account_id = :id AND tenant_id = :tid FOR UPDATE");
            $this->db->bind(':id', $data['account_id']);
            $this->db->bind(':tid', $data['tenant_id']);
            $account = $this->db->single();
            if (!$account || $account->status !== 'active') {
                throw new RuntimeException('Finance account not found or inactive');
            }
            if ($data['type'] === 'expense' && !empty($data['strict_mode']) && (float) $account->current_balance < (float) $data['amount']) {
                throw new RuntimeException('Strict balance limit exceeded');
            }

            $columns = [];
            $values = [];
            $bindings = [];
            if ($this->tableHasColumn('finances', 'transaction_id')) {
                $columns[] = 'transaction_id';
                $values[] = ':transaction_id';
                $bindings[':transaction_id'] = $data['transaction_id'] ?? $this->publicId();
            }
            $columns[] = 'tenant_id'; $values[] = ':tid'; $bindings[':tid'] = $data['tenant_id'];
            if (!empty($data['branch_id'])) {
                $columns[] = 'branch_id'; $values[] = ':branch_id'; $bindings[':branch_id'] = $data['branch_id'];
            }
            if ($this->tableHasColumn('finances', 'user_id')) {
                $columns[] = 'user_id'; $values[] = ':uid'; $bindings[':uid'] = $data['recorded_by'] ?? null;
            }
            $columns[] = 'amount'; $values[] = ':amt'; $bindings[':amt'] = $data['amount'];
            $columns[] = 'type'; $values[] = ':type'; $bindings[':type'] = $data['type'];
            $columns[] = 'category_id'; $values[] = ':cat'; $bindings[':cat'] = $data['category_id'] ?? null;
            $columns[] = 'description'; $values[] = ':desc'; $bindings[':desc'] = $data['description'] ?? '';
            $columns[] = 'transaction_date'; $values[] = ':date'; $bindings[':date'] = $data['date'];
            $columns[] = 'account_id'; $values[] = ':aid'; $bindings[':aid'] = $data['account_id'];
            $columns[] = 'reference_number'; $values[] = ':ref'; $bindings[':ref'] = $data['reference_number'] ?? null;
            if (!$this->tableHasColumn('finances', 'user_id') && $this->tableHasColumn('finances', 'created_by')) {
                $columns[] = 'created_by'; $values[] = ':uid'; $bindings[':uid'] = $data['recorded_by'] ?? null;
            }
            if ($this->tableHasColumn('finances', 'receipt_path')) {
                $columns[] = 'receipt_path'; $values[] = ':receipt_path'; $bindings[':receipt_path'] = $data['receipt_path'] ?? null;
            }
            if ($this->tableHasColumn('finances', 'receipt_mime_type')) {
                $columns[] = 'receipt_mime_type'; $values[] = ':receipt_mime_type'; $bindings[':receipt_mime_type'] = $data['receipt_mime_type'] ?? null;
            }
            $columns[] = 'status'; $values[] = "'completed'";
            $columns[] = 'created_at'; $values[] = 'NOW()';
            $this->db->queryStrict('INSERT INTO finances (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ')');
            foreach ($bindings as $placeholder => $value) {
                $this->db->bindStrict($placeholder, $value);
            }
            $this->db->executeStrict();

            $operator = $data['type'] === 'income' ? '+' : '-';
            $this->db->query("UPDATE finance_accounts SET current_balance = current_balance {$operator} :amount, updated_at = NOW() WHERE id = :id AND tenant_id = :tid AND status = 'active'");
            $this->db->bind(':amount', $data['amount']);
            $this->db->bind(':id', $account->id);
            $this->db->bind(':tid', $data['tenant_id']);
            if (!$this->db->executeStrict() || $this->db->rowCount() !== 1) {
                throw new RuntimeException('Finance account balance could not be updated');
            }

            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Atomic finance transaction failed: ' . $e->getMessage());
            return false;
        }
    }

    public function supportsFinanceReceiptProofs(): bool
    {
        return $this->tableHasColumn('finances', 'receipt_path')
            && $this->tableHasColumn('finances', 'receipt_mime_type');
    }

    public function getFinanceReceipt(string $transactionId, string $tenantId, ?string $branchId = null)
    {
        if ($branchId !== null && !$this->supportsBranchScopedFinanceData()) {
            throw new RuntimeException('Branch-scoped receipt access is unavailable without finance branch ownership');
        }

        $branchFilter = $branchId !== null ? ' AND branch_id = :branch_id' : '';
        $this->db->queryStrict('SELECT receipt_path, receipt_mime_type FROM finances WHERE transaction_id = :transaction_id AND tenant_id = :tenant_id' . $branchFilter . ' LIMIT 1');
        $this->db->bindStrict(':transaction_id', $transactionId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        return $this->db->singleStrict();
    }

    public function getFinanceSummary($tenantId, $branchId = null)
    {
        $hasBranch = $this->tableHasColumn('finances', 'branch_id');
        $where = "WHERE tenant_id = :id";
        $params = [':id' => $tenantId];
        if (!empty($branchId)) {
            if (!$hasBranch) {
                throw new RuntimeException('Branch-scoped financial totals are unavailable without finance branch ownership');
            }
            $where .= " AND branch_id = :bid";
            $params[':bid'] = $branchId;
        }

        $this->db->query("SELECT 
            SUM(CASE WHEN type = 'income' THEN amount ELSE 0 END) as total_income,
            SUM(CASE WHEN type = 'expense' THEN amount ELSE 0 END) as total_expense
            FROM finances {$where}");
        foreach ($params as $k => $v) {
            $this->db->bind($k, $v);
        }
        return $this->db->single();
    }

    public function getFinanceCategories($tenantId)
    {
        $this->db->query("SELECT *, is_active as status FROM fund_categories WHERE tenant_id = :tid AND is_active = 1 ORDER BY is_default DESC, id ASC");
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    public function createDefaultFinanceCategories($tenantId)
    {
        $tenantId = $this->getPublicTenantId($tenantId);
        $defaults = [
            'income' => [
                'Offering',
                'Tithe',
                'Donation',
                'Event Contribution',
                'Welfare Contribution',
                'Other Income'
            ],
            'expense' => [
                'Welfare',
                'Transport',
                'Event Cost',
                'Equipment',
                'Media',
                'Rent',
                'Feeding',
                'Miscellaneous'
            ]
        ];

        foreach ($defaults as $type => $names) {
            foreach ($names as $name) {
                if ($this->financeCategoryExists($tenantId, $name, $type)) {
                    continue;
                }

                $created = $this->createFinanceCategory($tenantId, [
                    'name' => $name,
                    'type' => $type,
                    'description' => 'Default ' . str_replace('_', ' ', $type) . ' category',
                    'is_default' => 1
                ]);

                if (!$created) {
                    return false;
                }
            }
        }

        return true;
    }

    private function financeCategoryExists($tenantId, $name, $type)
    {
        $this->db->query("SELECT id FROM fund_categories WHERE tenant_id = :tid AND name = :name AND type = :type LIMIT 1");
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':name', $name);
        $this->db->bind(':type', $type);
        return (bool) $this->db->single();
    }

    /**
     * Events & Attendance
     */
    public function getEventsByTenant($tenantId)
    {
        $this->db->query("SELECT * FROM events WHERE tenant_id = :id ORDER BY CASE WHEN event_date >= NOW() THEN 0 ELSE 1 END ASC, CASE WHEN event_date >= NOW() THEN event_date END ASC, CASE WHEN event_date < NOW() THEN event_date END DESC, id DESC");
        $this->db->bind(':id', $tenantId);
        return $this->db->resultSet();
    }

    public function getEventsByTenantPaginated(string $tenantId, int $limit = 50, int $offset = 0): array
    {
        $this->db->queryStrict("SELECT * FROM events WHERE tenant_id = :id ORDER BY CASE WHEN event_date >= NOW() THEN 0 ELSE 1 END ASC, CASE WHEN event_date >= NOW() THEN event_date END ASC, CASE WHEN event_date < NOW() THEN event_date END DESC, id DESC LIMIT :limit OFFSET :offset");
        $this->db->bindStrict(':id', $tenantId);
        $this->db->bindStrict(':limit', $limit, PDO::PARAM_INT);
        $this->db->bindStrict(':offset', $offset, PDO::PARAM_INT);
        return $this->db->resultSetStrict();
    }

    public function getEventsCount(string $tenantId): int
    {
        $this->db->queryStrict("SELECT COUNT(*) as count FROM events WHERE tenant_id = :id");
        $this->db->bindStrict(':id', $tenantId);
        $row = $this->db->singleStrict();
        return (int) ($row->count ?? 0);
    }

    public function getEventById($id, $tenantId)
    {
        $this->db->query("SELECT * FROM events WHERE event_id = :id AND tenant_id = :tid");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function getPublicEventById($id)
    {
        $this->db->query("SELECT events.*, tenants.name AS organization_name, tenants.location AS organization_location, tenants.website AS organization_website, tenants.contact_email AS organization_contact_email, tenants.contact_phone AS organization_contact_phone FROM events LEFT JOIN tenants ON tenants.tenant_id = events.tenant_id WHERE events.event_id = :id LIMIT 1");
        $this->db->bind(':id', $id);
        return $this->db->single();
    }

    public function eventGuestRegistrationExists($eventId, $email)
    {
        if (!$this->tableHasColumn('event_guest_registrations', 'id') && !$this->tableHasColumn('event_guest_registrations', 'registration_id')) {
            return false;
        }

        $this->db->query("SELECT registration_id FROM event_guest_registrations WHERE event_id = :event_id AND LOWER(email) = LOWER(:email) LIMIT 1");
        $this->db->bind(':event_id', $eventId);
        $this->db->bind(':email', $email);
        return (bool) $this->db->single();
    }

    public function getEventGuestRegistrations($eventId, $tenantId)
    {
        if (!$this->tableHasColumn('event_guest_registrations', 'registration_id')) {
            return [];
        }

        $this->db->queryStrict("SELECT registration_id, guest_name, email, phone, status, created_at, updated_at FROM event_guest_registrations WHERE event_id = :event_id AND tenant_id = :tenant_id ORDER BY created_at DESC");
        $this->db->bindStrict(':event_id', $eventId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->resultSetStrict();
    }

    public function markGuestRegistrationCheckedIn($registrationId, $eventId, $tenantId)
    {
        if (!$this->tableHasColumn('event_guest_registrations', 'registration_id')) {
            return false;
        }

        $this->db->queryStrict("UPDATE event_guest_registrations SET status = 'checked_in', updated_at = NOW() WHERE registration_id = :registration_id AND event_id = :event_id AND tenant_id = :tenant_id AND status = 'registered'");
        $this->db->bindStrict(':registration_id', $registrationId);
        $this->db->bindStrict(':event_id', $eventId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        if ($this->db->executeStrict() && $this->db->rowCount() === 1) {
            return true;
        }

        $this->db->queryStrict("SELECT status FROM event_guest_registrations WHERE registration_id = :registration_id AND event_id = :event_id AND tenant_id = :tenant_id LIMIT 1");
        $this->db->bindStrict(':registration_id', $registrationId);
        $this->db->bindStrict(':event_id', $eventId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $registration = $this->db->singleStrict();
        return $registration && $registration->status === 'checked_in' ? 'already_checked_in' : false;
    }

    public function createPublicEventRegistration(array $registration)
    {
        if (!$this->tableHasColumn('event_guest_registrations', 'registration_id') && !$this->tableHasColumn('event_guest_registrations', 'id')) {
            return false;
        }

        $eventId = $registration['event_id'];
        $tenantId = $registration['tenant_id'];
        $name = $registration['guest_name'];
        $email = $registration['email'];
        $phone = $registration['phone'];
        $dob = $registration['date_of_birth'];
        $status = $registration['status'] ?? 'registered';
        $source = $registration['source'] ?? 'public';
        $registrationId = $this->publicId();

        $this->db->query("INSERT INTO event_guest_registrations (registration_id, event_id, tenant_id, guest_name, email, phone, date_of_birth, status, source, created_at, updated_at) VALUES (:registration_id, :event_id, :tenant_id, :guest_name, :email, :phone, :date_of_birth, :status, :source, NOW(), NOW())");
        $this->db->bind(':registration_id', $registrationId);
        $this->db->bind(':event_id', $eventId);
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':guest_name', $name);
        $this->db->bind(':email', $email);
        $this->db->bind(':phone', $phone);
        $this->db->bind(':date_of_birth', $dob);
        $this->db->bind(':status', $status);
        $this->db->bind(':source', $source);
        return $this->db->execute() ? $registrationId : false;
    }

    public function addEvent($data)
    {
        $columns = ['tenant_id', 'title', 'description', 'event_date', 'type', 'status', 'created_at'];
        $placeholders = [':tid', ':title', ':desc', ':date', ':type', ':status', 'NOW()'];

        if ($this->tableHasColumn('events', 'event_id')) {
            array_unshift($columns, 'event_id');
            array_unshift($placeholders, ':event_id');
        }

        if ($this->tableHasColumn('events', 'user_id')) {
            $columns[] = 'user_id';
            $placeholders[] = ':user_id';
        }

        if ($this->tableHasColumn('events', 'location')) {
            $columns[] = 'location';
            $placeholders[] = ':location';
        }

        if ($this->tableHasColumn('events', 'image_url')) {
            $columns[] = 'image_url';
            $placeholders[] = ':image_url';
        }

        if ($this->tableHasColumn('events', 'thumbnail_url')) {
            $columns[] = 'thumbnail_url';
            $placeholders[] = ':thumbnail_url';
        }

        if ($this->tableHasColumn('events', 'cover_image_url')) {
            $columns[] = 'cover_image_url';
            $placeholders[] = ':cover_image_url';
        }

        $sql = 'INSERT INTO events (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')';
        $this->db->query($sql);

        if ($this->tableHasColumn('events', 'event_id')) {
            $this->db->bind(':event_id', $data['event_id'] ?? $this->publicId());
        }

        $this->db->bind(':tid', $data['tenant_id']);
        $this->db->bind(':title', $data['title']);
        $this->db->bind(':desc', $data['description'] ?? '');
        $this->db->bind(':date', $data['event_date']);
        $this->db->bind(':type', $data['type'] ?? 'Service');
        $this->db->bind(':status', $data['status'] ?? 'scheduled');

        if ($this->tableHasColumn('events', 'user_id')) {
            $this->db->bind(':user_id', $data['user_id'] ?? null);
        }

        if ($this->tableHasColumn('events', 'location')) {
            $this->db->bind(':location', $data['location'] ?? null);
        }

        if ($this->tableHasColumn('events', 'image_url')) {
            $this->db->bind(':image_url', $data['image_url'] ?? null);
        }

        if ($this->tableHasColumn('events', 'thumbnail_url')) {
            $this->db->bind(':thumbnail_url', $data['thumbnail_url'] ?? $data['image_url'] ?? null);
        }

        if ($this->tableHasColumn('events', 'cover_image_url')) {
            $this->db->bind(':cover_image_url', $data['cover_image_url'] ?? $data['image_url'] ?? null);
        }

        return $this->db->execute();
    }

    public function updateEventRecord($eventId, $tenantId, $data)
    {
        if (empty($data)) {
            return true;
        }

        $updates = [];
        $binds = [':tenant_id' => $tenantId, ':event_id' => $eventId];

        $fields = [
            'title' => 'title',
            'description' => 'description',
            'event_date' => 'event_date',
            'type' => 'type',
            'status' => 'status',
            'location' => 'location',
            'image_url' => 'image_url',
            'thumbnail_url' => 'thumbnail_url',
            'cover_image_url' => 'cover_image_url',
        ];

        foreach ($fields as $inputKey => $columnName) {
            if (!array_key_exists($inputKey, $data)) {
                continue;
            }
            if (!$this->tableHasColumn('events', $columnName)) {
                continue;
            }
            $updates[] = "{$columnName} = :{$columnName}";
            $binds[":{$columnName}"] = $data[$inputKey];
        }

        if (empty($updates)) {
            return true;
        }

        $updates[] = 'updated_at = NOW()';
        $sql = 'UPDATE events SET ' . implode(', ', $updates) . ' WHERE event_id = :event_id AND tenant_id = :tenant_id';
        $this->db->query($sql);

        foreach ($binds as $key => $value) {
            $this->db->bind($key, $value);
        }

        return $this->db->execute();
    }

    public function updateRSVP($tenantId, $userId, $eventId, $status)
    {
        $member = $this->getMemberForUser($userId, $tenantId);
        if (!$member) {
            return false;
        }
        $memberId = $member->member_id;
        if (!$this->getMemberById($memberId, $tenantId) || !$this->getEventById($eventId, $tenantId)) {
            return false;
        }
        if ($this->tableHasColumn('event_registrations', 'registration_id')) {
            $this->db->query("
                INSERT INTO event_registrations (registration_id, tenant_id, user_id, member_id, event_id, status, created_at, updated_at)
                VALUES (:registration_id, :tid, :user_id, :mid, :eid, :status, NOW(), NOW())
                ON DUPLICATE KEY UPDATE status = :status, updated_at = NOW()
            ");
            $this->db->bind(':registration_id', $this->publicId());
            $this->db->bind(':user_id', $userId);
        } else {
            $this->db->query("
                INSERT INTO event_registrations (tenant_id, member_id, event_id, status, created_at, updated_at)
                VALUES (:tid, :mid, :eid, :status, NOW(), NOW())
                ON DUPLICATE KEY UPDATE status = :status, updated_at = NOW()
            ");
        }
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':mid', $memberId);
        $this->db->bind(':eid', $eventId);
        $this->db->bind(':status', $status);
        return $this->db->execute();
    }

    public function getEventAttendance($eventId, $tenantId)
    {
        $attendanceIdColumn = $this->tableHasColumn('attendance', 'attendance_id') ? 'a.attendance_id' : 'NULL AS attendance_id';
        $this->db->queryStrict("SELECT $attendanceIdColumn, a.event_id, a.member_id, m.first_name, m.last_name, m.email, 'checked_in' AS status, a.created_at FROM attendance a INNER JOIN members m ON m.member_id = a.member_id AND m.tenant_id = a.tenant_id WHERE a.event_id = :event_id AND a.tenant_id = :tenant_id AND a.status IN ('present', 'late') ORDER BY a.created_at DESC");
        $this->db->bindStrict(':event_id', $eventId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->resultSetStrict();
    }

    public function markAttendance($memberId, $eventId, $tenantId, $userId)
    {
        try {
            $this->db->beginTransaction();

            $this->db->queryStrict('SELECT event_id FROM events WHERE event_id = :event_id AND tenant_id = :tenant_id FOR UPDATE');
            $this->db->bindStrict(':event_id', $eventId);
            $this->db->bindStrict(':tenant_id', $tenantId);
            if (!$this->db->singleStrict()) {
                $this->db->rollBack();
                return false;
            }

            $this->db->queryStrict("SELECT attendance_id FROM attendance WHERE event_id = :event_id AND member_id = :member_id AND tenant_id = :tenant_id AND status IN ('present', 'late') LIMIT 1");
            $this->db->bindStrict(':event_id', $eventId);
            $this->db->bindStrict(':member_id', $memberId);
            $this->db->bindStrict(':tenant_id', $tenantId);
            if ($this->db->singleStrict()) {
                $this->db->rollBack();
                return 'already_checked_in';
            }

            if ($this->tableHasColumn('attendance', 'attendance_id')) {
                $this->db->queryStrict("INSERT INTO attendance (attendance_id, member_id, event_id, tenant_id, user_id, status, created_at) VALUES (:attendance_id, :member_id, :event_id, :tenant_id, :user_id, 'present', NOW())");
                $this->db->bindStrict(':attendance_id', $this->publicId());
                $this->db->bindStrict(':user_id', $userId);
            } else {
                $this->db->queryStrict("INSERT INTO attendance (member_id, event_id, tenant_id, status, created_at) VALUES (:member_id, :event_id, :tenant_id, 'present', NOW())");
            }
            $this->db->bindStrict(':member_id', $memberId);
            $this->db->bindStrict(':event_id', $eventId);
            $this->db->bindStrict(':tenant_id', $tenantId);

            if (!$this->db->executeStrict() || !$this->db->commit()) {
                $this->db->rollBack();
                return false;
            }

            return 'checked_in';
        } catch (Throwable $error) {
            $this->db->rollBack();
            error_log('Event check-in failed: ' . $error->getMessage());
            return false;
        }
    }

    /**
     * Announcements
     */
    public function getAnnouncements($tenantId)
    {
        $this->db->query("SELECT * FROM announcements WHERE tenant_id = :id AND status = 'published' ORDER BY created_at DESC");
        $this->db->bind(':id', $tenantId);
        return $this->db->resultSet();
    }

    /**
     * Notifications
     */
    public function getNotifications($userId, $tenantId = null)
    {
        $sql = "SELECT * FROM notifications WHERE user_id = :id";
        if ($tenantId !== null) {
            $sql .= " AND tenant_id = :tid";
        }
        $sql .= " ORDER BY created_at DESC";
        $this->db->query($sql);
        $this->db->bind(':id', $userId);
        if ($tenantId !== null) {
            $this->db->bind(':tid', $tenantId);
        }
        return $this->db->resultSet();
    }

    public function createNotification($userId, $tenantId, $type, $title, $message)
    {
        // Avoid duplicate spam
        $this->db->query("SELECT id FROM notifications WHERE user_id = :uid AND tenant_id = :tid AND type = :type AND message = :msg AND created_at > (NOW() - INTERVAL 1 MINUTE)");
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':type', $type);
        $this->db->bind(':msg', $message);
        if ($this->db->rowCount() > 0) return true;

        if ($this->tableHasColumn('notifications', 'notification_id')) {
            $this->db->query("INSERT INTO notifications (notification_id, user_id, tenant_id, title, message, type, is_read, created_at, updated_at) VALUES (:nid, :uid, :tid, :title, :msg, :type, 0, NOW(), NOW())");
            $this->db->bind(':nid', $this->publicId());
        } else {
            $this->db->query("INSERT INTO notifications (user_id, tenant_id, title, message, type, is_read, created_at, updated_at) VALUES (:uid, :tid, :title, :msg, :type, 0, NOW(), NOW())");
        }
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':title', $title);
        $this->db->bind(':msg', $message);
        $this->db->bind(':type', $type);
        return $this->db->execute();
    }

    public function getUsersByRole($tenantId, $roles)
    {
        if (!is_array($roles)) {
            $roles = [$roles];
        }
        $inQuery = implode(',', array_fill(0, count($roles), '?'));
        $select = $this->tableHasColumn('users', 'user_id') ? "id, user_id, email, role" : "id, email, role";
        $this->db->query("SELECT {$select} FROM users WHERE tenant_id = ? AND role IN ($inQuery) AND status = 'active'");
        
        $this->db->bind(1, $tenantId);
        $index = 2;
        foreach ($roles as $role) {
            $this->db->bind($index, $role);
            $index++;
        }
        return $this->db->resultSet();
    }

    public function markNotificationAsRead($id, $userId, $tenantId = null)
    {
        $where = $this->tableHasColumn('notifications', 'notification_id') ? "(id = :id OR notification_id = :id)" : "id = :id";
        $sql = "UPDATE notifications SET is_read = 1 WHERE {$where} AND user_id = :uid";
        if ($tenantId !== null) {
            $sql .= " AND tenant_id = :tid";
        }
        $this->db->query($sql);
        $this->db->bind(':id', $id);
        $this->db->bind(':uid', $userId);
        if ($tenantId !== null) {
            $this->db->bind(':tid', $tenantId);
        }
        return $this->db->execute();
    }

    public function getNotificationForUser($id, $userId, $tenantId)
    {
        if ($this->tableHasColumn('notifications', 'notification_id')) {
            $this->db->query('SELECT * FROM notifications WHERE notification_id = :id AND user_id = :uid AND tenant_id = :tid LIMIT 1');
            $this->db->bind(':id', $id);
            $this->db->bind(':uid', $userId);
            $this->db->bind(':tid', $tenantId);
            $notification = $this->db->single();
            if ($notification || !ctype_digit((string) $id)) {
                return $notification;
            }
        }

        $this->db->query('SELECT * FROM notifications WHERE id = :id AND user_id = :uid AND tenant_id = :tid LIMIT 1');
        $this->db->bind(':id', $id);
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function markNotificationRecordAsRead($notificationDbId, $userId, $tenantId)
    {
        $this->db->query('UPDATE notifications SET is_read = 1 WHERE id = :id AND user_id = :uid AND tenant_id = :tid');
        $this->db->bind(':id', $notificationDbId);
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->execute();
    }

    public function markAllNotificationsAsRead($userId, $tenantId = null)
    {
        $sql = "UPDATE notifications SET is_read = 1 WHERE user_id = :uid";
        if ($tenantId !== null) {
            $sql .= " AND tenant_id = :tid";
        }
        $this->db->query($sql);
        $this->db->bind(':uid', $userId);
        if ($tenantId !== null) {
            $this->db->bind(':tid', $tenantId);
        }
        return $this->db->execute();
    }

    public function getOnboardingStatus($tenantId)
    {
        $tenant = $this->resolveOnboardingTenant($tenantId);
        if (!$tenant) {
            return false;
        }
        $this->db->queryStrict("SELECT onboarding_step, onboarding_completed FROM tenants WHERE id = :id");
        $this->db->bindStrict(':id', $tenant['id'], PDO::PARAM_INT);
        return $this->db->singleStrict();
    }

    public function initializeDepartments($tenantId, $departments)
    {
        $tenant = $this->resolveOnboardingTenant($tenantId);
        if (!$tenant || !is_array($departments)) {
            return false;
        }

        try {
            $this->db->beginTransaction();
            foreach ($departments as $department) {
                if (!is_string($department) || trim($department) === '') {
                    continue;
                }
                $departmentName = trim($department);
                $this->db->queryStrict("SELECT id FROM departments WHERE tenant_id = :tid AND name = :name LIMIT 1");
                $this->db->bindStrict(':tid', $tenant['tenant_id']);
                $this->db->bindStrict(':name', $departmentName);
                if ($this->db->singleStrict()) {
                    continue;
                }
                if ($this->tableHasColumnStrict('departments', 'department_id')) {
                    $hasUpdatedAt = $this->tableHasColumnStrict('departments', 'updated_at');
                    $columns = $hasUpdatedAt ? 'department_id, tenant_id, name, created_at, updated_at' : 'department_id, tenant_id, name, created_at';
                    $values = $hasUpdatedAt ? ':did, :tid, :name, NOW(), NOW()' : ':did, :tid, :name, NOW()';
                    $this->db->queryStrict("INSERT INTO departments ({$columns}) VALUES ({$values})");
                    $this->db->bindStrict(':did', $this->publicId());
                } else {
                    $this->db->queryStrict("INSERT INTO departments (tenant_id, name, created_at) VALUES (:tid, :name, NOW())");
                }
                $this->db->bindStrict(':tid', $tenant['tenant_id']);
                $this->db->bindStrict(':name', $departmentName);
                if (!$this->db->executeStrict()) {
                    throw new RuntimeException('Department initialization failed');
                }
            }

            $this->db->queryStrict("UPDATE tenants SET onboarding_step = GREATEST(COALESCE(onboarding_step, 1), 2) WHERE id = :id");
            $this->db->bindStrict(':id', $tenant['id'], PDO::PARAM_INT);
            if (!$this->db->executeStrict()) {
                throw new RuntimeException('Tenant onboarding step update failed');
            }

            return $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Onboarding department initialization failed: ' . $e->getMessage());
            return false;
        }
    }

    public function completeOnboarding($tenantId)
    {
        $tenant = $this->resolveOnboardingTenant($tenantId);
        if (!$tenant) {
            return false;
        }
        try {
            $this->db->queryStrict("UPDATE tenants SET onboarding_completed = 1, onboarding_step = 3, status = 'active' WHERE id = :id");
            $this->db->bindStrict(':id', $tenant['id'], PDO::PARAM_INT);
            if (!$this->db->executeStrict() || $this->db->rowCountStrict() === 0) {
                $this->db->queryStrict("SELECT id FROM tenants WHERE id = :id AND onboarding_completed = 1 AND onboarding_step = 3 AND status = 'active'");
                $this->db->bindStrict(':id', $tenant['id'], PDO::PARAM_INT);
                return (bool) $this->db->singleStrict();
            }
            return true;
        } catch (Throwable $e) {
            error_log('Onboarding completion failed: ' . $e->getMessage());
            return false;
        }
    }

    private function resolveOnboardingTenant($tenantId)
    {
        if ($tenantId === null || $tenantId === '') {
            return null;
        }

        $this->db->queryStrict("SELECT id, tenant_id FROM tenants WHERE tenant_id = :tenant_id LIMIT 1");
        $this->db->bindStrict(':tenant_id', (string) $tenantId);
        $tenant = $this->db->singleStrict();
        if ($tenant) {
            return ['id' => (int) $tenant->id, 'tenant_id' => (string) $tenant->tenant_id];
        }

        // Support legacy internal numeric IDs only when the public-ID lookup did not match.
        if (is_numeric($tenantId)) {
            $this->db->queryStrict("SELECT id, tenant_id FROM tenants WHERE id = :id LIMIT 1");
            $this->db->bindStrict(':id', (int) $tenantId, PDO::PARAM_INT);
            $tenant = $this->db->singleStrict();
            if ($tenant) {
                return ['id' => (int) $tenant->id, 'tenant_id' => (string) $tenant->tenant_id];
            }
        }

        return null;
    }

    /**
     * Chat and Private Messaging
     */
    public function getOrCreateChat($userId1, $userId2, $tenantId)
    {
        $this->db->query("SELECT * FROM chats WHERE tenant_id = :tid AND ((user_id_1 = :u1a AND user_id_2 = :u2a) OR (user_id_1 = :u2b AND user_id_2 = :u1b))");
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':u1a', $userId1);
        $this->db->bind(':u2a', $userId2);
        $this->db->bind(':u2b', $userId2);
        $this->db->bind(':u1b', $userId1);
        $chat = $this->db->single();
        if ($chat) {
            return $chat;
        }

        $this->db->query("INSERT INTO chats (chat_id, user_id, tenant_id, user_id_1, user_id_2, created_at, updated_at) VALUES (:chat_id, :owner_id, :tid, :u1, :u2, NOW(), NOW())");
        $this->db->bind(':chat_id', $this->publicId());
        $this->db->bind(':owner_id', $userId1);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':u1', $userId1);
        $this->db->bind(':u2', $userId2);
        if ($this->db->execute()) {
            $chatId = $this->db->lastInsertId();
            $this->db->query("SELECT * FROM chats WHERE id = :id AND tenant_id = :tid");
            $this->db->bind(':id', $chatId);
            $this->db->bind(':tid', $tenantId);
            return $this->db->single();
        }
        return false;
    }

    public function getUnreadMessageCount($userId, $tenantId)
    {
        $this->db->query("SELECT COUNT(*) as count FROM messages m INNER JOIN chats c ON m.chat_id = c.chat_id AND m.tenant_id = c.tenant_id WHERE c.tenant_id = :tid AND m.user_id = :recipient_id AND m.sender_user_id != :sender_id AND m.is_read = 0");
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':recipient_id', $userId);
        $this->db->bind(':sender_id', $userId);
        $row = $this->db->single();
        return $row ? (int)$row->count : 0;
    }

    public function markMessagesAsRead($chatId, $userId, $tenantId)
    {
        $this->db->query("UPDATE messages m INNER JOIN chats c ON c.chat_id = m.chat_id AND c.tenant_id = m.tenant_id SET m.is_read = 1 WHERE c.chat_id = :cid AND c.tenant_id = :tid AND (c.user_id_1 = :participant_1 OR c.user_id_2 = :participant_2) AND m.user_id = :recipient_id AND m.sender_user_id != :sender_id AND m.is_read = 0");
        $this->db->bind(':cid', $chatId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':participant_1', $userId);
        $this->db->bind(':participant_2', $userId);
        $this->db->bind(':recipient_id', $userId);
        $this->db->bind(':sender_id', $userId);
        return $this->db->execute();
    }

    public function getChatsByUserId($userId, $tenantId)
    {
        $this->db->query("SELECT * FROM chats WHERE tenant_id = :tid AND (user_id_1 = :uid1 OR user_id_2 = :uid2) ORDER BY created_at DESC");
        $this->db->bind(':uid1', $userId);
        $this->db->bind(':uid2', $userId);
        $this->db->bind(':tid', $tenantId);
        $chats = $this->db->resultSet();

        if (empty($chats)) {
            return [];
        }

        // 1. Batch fetch other users (eliminates N user queries)
        $otherUserIds = [];
        $chatIds = [];
        foreach ($chats as $chat) {
            $otherUserId = ($chat->user_id_1 == $userId) ? $chat->user_id_2 : $chat->user_id_1;
            if (!empty($otherUserId)) {
                $otherUserIds[$otherUserId] = $otherUserId;
            }
            if (!empty($chat->chat_id)) {
                $chatIds[$chat->chat_id] = $chat->chat_id;
            }
        }

        $userMap = [];
        if (!empty($otherUserIds)) {
            $uPlaceholders = [];
            $uParams = [':tid' => $tenantId];
            $idx = 0;
            foreach ($otherUserIds as $ouid) {
                $p = ':ouid_' . $idx++;
                $uPlaceholders[] = $p;
                $uParams[$p] = $ouid;
            }
            $this->db->queryStrict("SELECT * FROM users WHERE tenant_id = :tid AND user_id IN (" . implode(',', $uPlaceholders) . ") AND status = 'active'");
            foreach ($uParams as $k => $v) {
                $this->db->bindStrict($k, $v);
            }
            $users = $this->db->resultSetStrict();
            foreach ($users as $u) {
                $userMap[$u->user_id] = $u;
            }
        }

        // 2. Batch fetch latest messages (eliminates N message queries)
        $lastMessageMap = [];
        if (!empty($chatIds)) {
            $cPlaceholders = [];
            $cParams = [':tid' => $tenantId];
            $idx = 0;
            foreach ($chatIds as $cid) {
                $p = ':cid_' . $idx++;
                $cPlaceholders[] = $p;
                $cParams[$p] = $cid;
            }
            $this->db->queryStrict("SELECT * FROM messages WHERE tenant_id = :tid AND chat_id IN (" . implode(',', $cPlaceholders) . ") ORDER BY created_at DESC");
            foreach ($cParams as $k => $v) {
                $this->db->bindStrict($k, $v);
            }
            $messages = $this->db->resultSetStrict();
            foreach ($messages as $msg) {
                if (!isset($lastMessageMap[$msg->chat_id])) {
                    $lastMessageMap[$msg->chat_id] = $msg;
                }
            }
        }

        foreach ($chats as $chat) {
            $otherUserId = ($chat->user_id_1 == $userId) ? $chat->user_id_2 : $chat->user_id_1;
            $chat->other_user = $userMap[$otherUserId] ?? null;
            $chat->last_message = $lastMessageMap[$chat->chat_id] ?? null;
        }

        return $chats;
    }

    public function savePersonalMessage($data, $senderId, $tenantId)
    {
        if (empty($data['chatId']) || empty($data['message'])) {
            return false;
        }
        $this->db->query("INSERT INTO messages (message_id, user_id, tenant_id, chat_id, sender_user_id, message, is_read, created_at) SELECT :message_id, IF(c.user_id_1 = :sender_recipient_id, c.user_id_2, c.user_id_1), c.tenant_id, c.chat_id, :sender_write_id, :message, 0, NOW() FROM chats c WHERE c.chat_id = :chat_id AND c.tenant_id = :tenant_id AND (c.user_id_1 = :sender_match_1 OR c.user_id_2 = :sender_match_2)");
        $this->db->bind(':message_id', $this->publicId());
        $this->db->bind(':sender_recipient_id', $senderId);
        $this->db->bind(':sender_write_id', $senderId);
        $this->db->bind(':sender_match_1', $senderId);
        $this->db->bind(':sender_match_2', $senderId);
        $this->db->bind(':message', $data['message']);
        $this->db->bind(':chat_id', $data['chatId']);
        $this->db->bind(':tenant_id', $tenantId);
        return $this->db->execute();
    }

    public function getMessagesByChatId($chatId, $userId, $tenantId)
    {
        $this->db->query("SELECT m.* FROM messages m INNER JOIN chats c ON c.chat_id = m.chat_id AND c.tenant_id = m.tenant_id WHERE c.chat_id = :cid AND c.tenant_id = :tid AND (c.user_id_1 = :uid1 OR c.user_id_2 = :uid2) ORDER BY m.created_at ASC");
        $this->db->bind(':cid', $chatId);
        $this->db->bind(':uid1', $userId);
        $this->db->bind(':uid2', $userId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    public function getAttendanceSummary($tenantId)
    {
        $this->db->query("SELECT COUNT(*) as count FROM events WHERE tenant_id = :tid");
        $this->db->bind(':tid', $tenantId);
        $totalEvents = (int)($this->db->single()->count ?? 0);

        $this->db->query("SELECT COUNT(*) as count FROM attendance WHERE tenant_id = :tid AND status IN ('present', 'late')");
        $this->db->bind(':tid', $tenantId);
        $totalCheckedIn = (int)($this->db->single()->count ?? 0);

        $this->db->query("SELECT status, COUNT(*) as count FROM attendance WHERE tenant_id = :tid GROUP BY status");
        $this->db->bind(':tid', $tenantId);
        $statusCounts = $this->db->resultSet();
        
        $attendanceByStatus = [
            'present' => 0,
            'late' => 0,
            'excused' => 0,
            'absent' => 0
        ];
        foreach ($statusCounts as $row) {
            if (isset($attendanceByStatus[$row->status])) {
                $attendanceByStatus[$row->status] = (int)$row->count;
            }
        }

        $this->db->query("
            SELECT e.id, e.title, e.event_date, COUNT(a.id) as attendance_count 
            FROM events e 
            LEFT JOIN attendance a ON e.id = a.event_id AND a.status IN ('present', 'late')
            WHERE e.tenant_id = :tid 
            GROUP BY e.id 
            ORDER BY e.event_date DESC 
            LIMIT 5
        ");
        $this->db->bind(':tid', $tenantId);
        $recentTrends = $this->db->resultSet();

        return [
            'total_events' => $totalEvents,
            'total_attendance_records' => $totalCheckedIn,
            'average_attendance' => $totalEvents > 0 ? round($totalCheckedIn / $totalEvents, 1) : 0,
            'attendance_by_status' => $attendanceByStatus,
            'recent_trends' => $recentTrends
        ];
    }

    public function getLeadershipMetrics($tenantId)
    {
        // Combined member metrics
        $this->db->query("SELECT COUNT(*) as total_count, SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_count FROM members WHERE tenant_id = :tid");
        $this->db->bind(':tid', $tenantId);
        $mRow = $this->db->single();
        $totalMembers = (int)($mRow->total_count ?? 0);
        $activeMembers = (int)($mRow->active_count ?? 0);

        $this->db->query("SELECT COUNT(*) as count FROM departments WHERE tenant_id = :tid");
        $this->db->bind(':tid', $tenantId);
        $totalDepartments = (int)($this->db->single()->count ?? 0);

        $this->db->query("SELECT COUNT(*) as count FROM events WHERE tenant_id = :tid");
        $this->db->bind(':tid', $tenantId);
        $totalEvents = (int)($this->db->single()->count ?? 0);

        // Combined finance metrics
        $this->db->query("SELECT SUM(CASE WHEN type = 'income' THEN amount ELSE 0 END) as total_income, SUM(CASE WHEN type = 'expense' THEN amount ELSE 0 END) as total_expense FROM finances WHERE tenant_id = :tid AND status = 'completed'");
        $this->db->bind(':tid', $tenantId);
        $fRow = $this->db->single();
        $totalIncome = (float)($fRow->total_income ?? 0.0);
        $totalExpense = (float)($fRow->total_expense ?? 0.0);

        return [
            'active_members' => $activeMembers,
            'total_members' => $totalMembers,
            'total_departments' => $totalDepartments,
            'total_events' => $totalEvents,
            'total_income' => $totalIncome,
            'total_expense' => $totalExpense,
            'net_balance' => $totalIncome - $totalExpense,
            'retention_rate' => $totalMembers > 0 ? round(($activeMembers / $totalMembers) * 100, 1) : 0
        ];
    }

    public function getFinanceIntelligence($tenantId, $branchId = null)
    {
        if (!empty($branchId) && !$this->supportsBranchScopedFinanceData()) {
            throw new RuntimeException('Branch-scoped financial intelligence is unavailable without finance branch ownership');
        }

        $branchFilter = !empty($branchId) ? ' AND branch_id = :branch_id' : '';
        $branchFilterWithAlias = !empty($branchId) ? ' AND f.branch_id = :branch_id' : '';
        $this->db->query("SELECT type, SUM(amount) as total FROM finances WHERE tenant_id = :tid AND status = 'completed'{$branchFilter} GROUP BY type");
        $this->db->bind(':tid', $tenantId);
        if (!empty($branchId)) {
            $this->db->bind(':branch_id', $branchId);
        }
        $totals = $this->db->resultSet();
        $income = 0.0;
        $expense = 0.0;
        foreach ($totals as $row) {
            if ($row->type === 'income') $income = (float)$row->total;
            if ($row->type === 'expense') $expense = (float)$row->total;
        }

        $this->db->query("
            SELECT c.name, c.type, SUM(f.amount) as total 
            FROM finances f 
            JOIN fund_categories c ON f.category_id = c.category_id AND c.tenant_id = f.tenant_id
            WHERE f.tenant_id = :tid AND f.status = 'completed'{$branchFilterWithAlias}
            GROUP BY c.id
        ");
        $this->db->bind(':tid', $tenantId);
        if (!empty($branchId)) {
            $this->db->bind(':branch_id', $branchId);
        }
        $categories = $this->db->resultSet();

        $this->db->query("SELECT payment_method, COUNT(*) as count, SUM(amount) as total FROM finances WHERE tenant_id = :tid AND status = 'completed'{$branchFilter} GROUP BY payment_method");
        $this->db->bind(':tid', $tenantId);
        if (!empty($branchId)) {
            $this->db->bind(':branch_id', $branchId);
        }
        $payments = $this->db->resultSet();

        $this->db->query("
            SELECT DATE_FORMAT(transaction_date, '%Y-%m') as month, type, SUM(amount) as total 
            FROM finances 
            WHERE tenant_id = :tid AND status = 'completed' AND transaction_date >= DATE_SUB(NOW(), INTERVAL 6 MONTH){$branchFilter}
            GROUP BY DATE_FORMAT(transaction_date, '%Y-%m'), type 
            ORDER BY month ASC
        ");
        $this->db->bind(':tid', $tenantId);
        if (!empty($branchId)) {
            $this->db->bind(':branch_id', $branchId);
        }
        $monthlyTrends = $this->db->resultSet();

        return [
            'summary' => [
                'total_income' => $income,
                'total_expense' => $expense,
                'net_savings' => $income - $expense
            ],
            'categories' => $categories,
            'payment_methods' => $payments,
            'monthly_trends' => $monthlyTrends
        ];
    }

    /**
     * Attendance Sessions & Records
     */
    public function getAttendanceSessions($tenantId)
    {
        $this->db->query("SELECT * FROM attendance_sessions WHERE tenant_id = :tid ORDER BY session_date DESC, id DESC");
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    public function getAttendanceSessionsPaginated(string $tenantId, int $limit = 50, int $offset = 0): array
    {
        $this->db->queryStrict("SELECT * FROM attendance_sessions WHERE tenant_id = :tid ORDER BY session_date DESC, id DESC LIMIT :limit OFFSET :offset");
        $this->db->bindStrict(':tid', $tenantId);
        $this->db->bindStrict(':limit', $limit, PDO::PARAM_INT);
        $this->db->bindStrict(':offset', $offset, PDO::PARAM_INT);
        return $this->db->resultSetStrict();
    }

    public function getAttendanceSessionsCount(string $tenantId): int
    {
        $this->db->queryStrict("SELECT COUNT(*) as count FROM attendance_sessions WHERE tenant_id = :tid");
        $this->db->bindStrict(':tid', $tenantId);
        $row = $this->db->singleStrict();
        return (int) ($row->count ?? 0);
    }

    public function createAttendanceSession($tenantId, $userId, $data)
    {
        if ($this->tableHasColumn('attendance_sessions', 'session_id')) {
            $sessionPublicId = $this->publicId();
            $this->db->query("INSERT INTO attendance_sessions (session_id, tenant_id, user_id, event_id, title, session_date, type, created_at, updated_at) VALUES (:session_id, :tid, :uid, :eid, :title, :sdate, :type, NOW(), NOW())");
            $this->db->bind(':session_id', $sessionPublicId);
        } else {
            $sessionPublicId = null;
            $this->db->query("INSERT INTO attendance_sessions (tenant_id, event_id, title, session_date, type, created_by, created_at, updated_at) VALUES (:tid, :eid, :title, :sdate, :type, :uid, NOW(), NOW())");
        }
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':eid', $data['event_id'] ?? null);
        $this->db->bind(':title', $data['title']);
        $this->db->bind(':sdate', $data['session_date']);
        $this->db->bind(':type', $data['type']);
        $this->db->bind(':uid', $userId);
        
        if ($this->db->execute()) {
            return $sessionPublicId ?? $this->db->lastInsertId();
        }
        return false;
    }

    public function getAttendanceSessionById($id, $tenantId)
    {
        $this->db->query("SELECT * FROM attendance_sessions WHERE session_id = :id AND tenant_id = :tid");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function getAttendanceRecordsBySession($sessionId, $tenantId)
    {
        $this->db->query("
            SELECT r.*, m.first_name, m.last_name, m.email 
            FROM attendance_records r 
            JOIN members m ON r.member_id = m.member_id AND m.tenant_id = r.tenant_id
            WHERE r.session_id = :sid AND r.tenant_id = :tid
        ");
        $this->db->bind(':sid', $sessionId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    public function markAttendanceRecords($tenantId, $userId, $sessionId, $records)
    {
        try {
            foreach ($records as $record) {
                if ($this->tableHasColumn('attendance_records', 'record_id')) {
                    $this->db->query("
                        INSERT INTO attendance_records (record_id, tenant_id, session_id, member_id, status, marked_by_user_id, user_id, created_at, updated_at) 
                        VALUES (:record_id, :tid, :sid, :mid, :status, :uid, :uid, NOW(), NOW())
                        ON DUPLICATE KEY UPDATE 
                            status = VALUES(status), 
                            marked_by_user_id = VALUES(marked_by_user_id),
                            updated_at = NOW()
                    ");
                    $this->db->bind(':record_id', $this->publicId());
                } else {
                    $this->db->query("
                        INSERT INTO attendance_records (tenant_id, session_id, member_id, status, marked_by, created_at, updated_at) 
                        VALUES (:tid, :sid, :mid, :status, :uid, NOW(), NOW())
                        ON DUPLICATE KEY UPDATE 
                            status = VALUES(status), 
                            marked_by = VALUES(marked_by),
                            updated_at = NOW()
                    ");
                }
                $this->db->bind(':tid', $tenantId);
                $this->db->bind(':sid', $sessionId);
                $this->db->bind(':mid', $record['member_id']);
                $this->db->bind(':status', $record['status']);
                $this->db->bind(':uid', $userId);
                $this->db->execute();
            }
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public function getMemberAttendanceHistory($memberId, $tenantId)
    {
        $this->db->query("
            SELECT r.id, r.status, r.created_at, s.title as session_title, s.session_date, s.type as session_type 
            FROM attendance_records r
            JOIN attendance_sessions s ON r.session_id = s.session_id AND s.tenant_id = r.tenant_id
            WHERE r.member_id = :mid AND r.tenant_id = :tid
            ORDER BY s.session_date DESC, s.session_id DESC
        ");
        $this->db->bind(':mid', $memberId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    public function getAttendanceSummaryStats($tenantId, $branchId = null)
    {
        $hasBranch = $this->tableHasColumn('attendance_records', 'branch_id');
        $where = "WHERE tenant_id = :tid";
        $params = [':tid' => $tenantId];
        if (!empty($branchId) && $hasBranch) {
            $where .= " AND branch_id = :bid";
            $params[':bid'] = $branchId;
        }

        $this->db->query("SELECT status, COUNT(*) as count FROM attendance_records {$where} GROUP BY status");
        foreach ($params as $k => $v) {
            $this->db->bind($k, $v);
        }
        $rows = $this->db->resultSet();

        $stats = [
            'present' => 0,
            'absent' => 0,
            'excused' => 0,
            'total' => 0,
            'attendance_rate' => 0.0
        ];

        foreach ($rows as $row) {
            if (isset($stats[$row->status])) {
                $stats[$row->status] = (int)$row->count;
                $stats['total'] += (int)$row->count;
            }
        }

        if ($stats['total'] > 0) {
            $stats['attendance_rate'] = round(($stats['present'] / $stats['total']) * 100, 1);
        }

        return $stats;
    }

    /**
     * Chart of Accounts / Finance Accounts
     */
    public function getFinanceAccounts($tenantId, $branchId = null)
    {
        if (!empty($branchId) && !$this->supportsBranchScopedFinanceData(true)) {
            throw new RuntimeException('Branch-scoped finance accounts are unavailable without finance and account branch ownership');
        }

        $branchFilter = !empty($branchId) ? ' AND branch_id = :branch_id' : '';
        $this->db->query("SELECT * FROM finance_accounts WHERE tenant_id = :tid{$branchFilter} ORDER BY id ASC");
        $this->db->bind(':tid', $tenantId);
        if (!empty($branchId)) {
            $this->db->bind(':branch_id', $branchId);
        }
        return $this->db->resultSet();
    }

    public function getFinanceAccountById($id, $tenantId)
    {
        $this->db->query("SELECT * FROM finance_accounts WHERE account_id = :id AND tenant_id = :tid");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function createFinanceAccount($tenantId, $userId, $data)
    {
        if ($this->tableHasColumn('finance_accounts', 'account_id')) {
            $accountPublicId = $data['account_id'] ?? $this->publicId();
            $this->db->query("
                INSERT INTO finance_accounts 
                    (account_id, tenant_id, user_id, parent_account_id, department_id, account_name, account_code, account_type, opening_balance, current_balance, status, created_at, updated_at) 
                VALUES 
                    (:account_id, :tid, :uid, :pid, :did, :name, :code, :type, :op_bal, :curr_bal, :status, NOW(), NOW())
            ");
            $this->db->bind(':account_id', $accountPublicId);
        } else {
            $accountPublicId = null;
            $this->db->query("
                INSERT INTO finance_accounts 
                    (tenant_id, parent_id, department_id, account_name, account_code, account_type, opening_balance, current_balance, status, created_by, created_at, updated_at) 
                VALUES 
                    (:tid, :pid, :did, :name, :code, :type, :op_bal, :curr_bal, :status, :uid, NOW(), NOW())
            ");
        }
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':pid', $data['parent_id'] ?? null);
        $this->db->bind(':did', $data['department_id'] ?? null);
        $this->db->bind(':name', $data['account_name']);
        $this->db->bind(':code', $data['account_code'] ?? null);
        $this->db->bind(':type', $data['account_type']);
        $this->db->bind(':op_bal', $data['opening_balance'] ?? 0);
        $this->db->bind(':curr_bal', $data['opening_balance'] ?? 0);
        $this->db->bind(':status', $data['status'] ?? 'active');
        $this->db->bind(':uid', $userId);

        if ($this->db->execute()) {
            return $accountPublicId ?? $this->db->lastInsertId();
        }
        return false;
    }

    public function updateFinanceAccount($id, $tenantId, $data)
    {
        $this->db->query("
            UPDATE finance_accounts 
            SET 
                parent_account_id = :pid, 
                department_id = :did, 
                account_name = :name, 
                account_code = :code, 
                account_type = :type, 
                status = :status, 
                updated_at = NOW() 
            WHERE account_id = :id AND tenant_id = :tid
        ");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':pid', $data['parent_id'] ?? null);
        $this->db->bind(':did', $data['department_id'] ?? null);
        $this->db->bind(':name', $data['account_name']);
        $this->db->bind(':code', $data['account_code'] ?? null);
        $this->db->bind(':type', $data['account_type']);
        $this->db->bind(':status', $data['status'] ?? 'active');
        
        return $this->db->execute();
    }

    public function deleteFinanceAccount($id, $tenantId)
    {
        $this->db->query("UPDATE finance_accounts SET status = 'inactive', updated_at = NOW() WHERE account_id = :id AND tenant_id = :tid");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->execute();
    }

    public function getTransactionsByDepartment($departmentId, $tenantId, $limit = 5)
    {
        $this->db->query("
            SELECT f.*, c.name as category_name 
            FROM finances f 
            INNER JOIN finance_accounts a ON a.account_id = f.account_id AND a.tenant_id = f.tenant_id
            LEFT JOIN fund_categories c ON f.category_id = c.category_id AND c.tenant_id = f.tenant_id
            WHERE f.tenant_id = :tid AND a.department_id = :department_id
            ORDER BY f.transaction_date DESC, f.id DESC 
            LIMIT :limit
        ");
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':department_id', $departmentId);
        $this->db->bind(':limit', $limit);
        return $this->db->resultSet();
    }

    public function getRecentTransactions($tenantId, $limit = 5, $branchId = null)
    {
        if (!empty($branchId) && !$this->supportsBranchScopedFinanceData()) {
            throw new RuntimeException('Branch-scoped recent transactions are unavailable without finance branch ownership');
        }

        $branchFilter = !empty($branchId) ? ' AND f.branch_id = :branch_id' : '';
        $this->db->query("
            SELECT f.*, c.name as category_name 
            FROM finances f 
            LEFT JOIN fund_categories c ON f.category_id = c.category_id AND c.tenant_id = f.tenant_id
            WHERE f.tenant_id = :tid{$branchFilter}
            ORDER BY f.transaction_date DESC, f.id DESC 
            LIMIT :limit
        ");
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':limit', $limit);
        if (!empty($branchId)) {
            $this->db->bind(':branch_id', $branchId);
        }
        return $this->db->resultSet();
    }



    public function getFinanceCategoryById($id, $tenantId)
    {
        $this->db->query("SELECT *, is_active as status FROM fund_categories WHERE category_id = :id AND tenant_id = :tid");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function createFinanceCategory($tenantId, $data)
    {
        if ($this->tableHasColumn('fund_categories', 'category_id')) {
            $categoryPublicId = $data['category_id'] ?? $this->publicId();
            $this->db->query("
                INSERT INTO fund_categories 
                    (category_id, tenant_id, user_id, name, type, description, is_default, is_active, created_at, updated_at) 
                VALUES 
                    (:category_id, :tid, :user_id, :name, :type, :desc, :is_default, 1, NOW(), NOW())
            ");
            $this->db->bind(':category_id', $categoryPublicId);
            $this->db->bind(':user_id', $data['user_id'] ?? null);
        } else {
            $categoryPublicId = null;
            $this->db->query("
                INSERT INTO fund_categories 
                    (tenant_id, name, type, description, is_default, is_active, created_at, updated_at) 
                VALUES 
                    (:tid, :name, :type, :desc, :is_default, 1, NOW(), NOW())
            ");
        }
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':name', $data['name']);
        $this->db->bind(':type', $data['type']);
        $this->db->bind(':desc', $data['description'] ?? null);
        $this->db->bind(':is_default', !empty($data['is_default']) ? 1 : 0);

        if ($this->db->execute()) {
            return $categoryPublicId ?? $this->db->lastInsertId();
        }
        return false;
    }

    public function updateFinanceCategory($id, $tenantId, $data)
    {
        $this->db->query("
            UPDATE fund_categories 
            SET 
                name = :name, 
                type = :type, 
                description = :desc, 
                is_active = :status, 
                updated_at = NOW() 
            WHERE category_id = :id AND tenant_id = :tid AND is_default = 0
        ");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':name', $data['name']);
        $this->db->bind(':type', $data['type']);
        $this->db->bind(':desc', $data['description'] ?? null);
        $this->db->bind(':status', (($data['status'] ?? 'active') === 'inactive') ? 0 : 1);
        
        return $this->db->execute();
    }

    public function deleteFinanceCategory($id, $tenantId)
    {
        $this->db->query("UPDATE fund_categories SET is_active = 0, updated_at = NOW() WHERE category_id = :id AND tenant_id = :tid AND is_default = 0");
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->execute();
    }

    /**
     * Budget Requests
     */
    public function getBudgetRequests($tenantId)
    {
        $this->db->query("SELECT * FROM budget_requests WHERE tenant_id = :tid ORDER BY id DESC");
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    public function getBudgetRequestById($id, $tenantId)
    {
        if ($this->tableHasColumn('budget_requests', 'request_id')) {
            $this->db->query("SELECT * FROM budget_requests WHERE (request_id = :id OR id = :id) AND tenant_id = :tid");
        } else {
            $this->db->query("SELECT * FROM budget_requests WHERE id = :id AND tenant_id = :tid");
        }
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function getBudgetRequestItems($requestId, $tenantId = null)
    {
        $tenantWhere = ($tenantId !== null && $this->tableHasColumn('budget_request_items', 'tenant_id')) ? ' AND tenant_id = :tid' : '';
        if ($this->tableHasColumn('budget_request_items', 'request_id')) {
            $this->db->query("SELECT * FROM budget_request_items WHERE request_id = :rid{$tenantWhere} ORDER BY id ASC");
        } else {
            $this->db->query("SELECT * FROM budget_request_items WHERE budget_request_id = :rid{$tenantWhere} ORDER BY id ASC");
        }
        $this->db->bind(':rid', $requestId);
        if ($tenantWhere !== '') {
            $this->db->bind(':tid', $tenantId);
        }
        return $this->db->resultSet();
    }

    public function createBudgetRequest($tenantId, $userId, $data)
    {
        if ($this->tableHasColumn('budget_requests', 'request_id')) {
            $requestPublicId = $data['request_id'] ?? $this->publicId();
            $this->db->query("
                INSERT INTO budget_requests 
                    (request_id, tenant_id, user_id, department_id, account_id, requested_by_user_id, title, description, amount, purpose, status, current_stage, created_at, updated_at) 
                VALUES 
                    (:request_id, :tid, :uid, :did, :aid, :uid, :title, :desc, :amount, :purpose, 'draft', 'unit_head', NOW(), NOW())
            ");
            $this->db->bind(':request_id', $requestPublicId);
        } else {
            $requestPublicId = null;
            $this->db->query("
                INSERT INTO budget_requests 
                    (tenant_id, department_id, account_id, requested_by, title, description, amount, purpose, status, current_stage, created_at, updated_at) 
                VALUES 
                    (:tid, :did, :aid, :uid, :title, :desc, :amount, :purpose, 'draft', 'unit_head', NOW(), NOW())
            ");
        }
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':did', $data['department_id'] ?? null);
        $this->db->bind(':aid', $data['account_id'] ?? null);
        $this->db->bind(':uid', $userId);
        $this->db->bind(':title', $data['title']);
        $this->db->bind(':desc', $data['description'] ?? null);
        $this->db->bind(':amount', $data['amount']);
        $this->db->bind(':purpose', $data['purpose']);
        
        if ($this->db->execute()) {
            return $requestPublicId ?? $this->db->lastInsertId();
        }
        return false;
    }

    public function createBudgetRequestItem($requestId, $item, $tenantId = null, $userId = null)
    {
        $total = $item['quantity'] * $item['unit_cost'];
        if ($this->tableHasColumn('budget_request_items', 'item_id')) {
            $this->db->query("
                INSERT INTO budget_request_items 
                    (item_id, tenant_id, user_id, request_id, item_name, quantity, unit_cost, total, created_at) 
                VALUES 
                    (:item_id, :tid, :uid, :rid, :name, :qty, :cost, :total, NOW())
            ");
            $this->db->bind(':item_id', $item['item_id'] ?? $this->publicId());
            $this->db->bind(':tid', $tenantId ?? $item['tenant_id'] ?? '');
            $this->db->bind(':uid', $userId ?? $item['user_id'] ?? null);
        } else {
            $this->db->query("
                INSERT INTO budget_request_items 
                    (budget_request_id, item_name, quantity, unit_cost, total, created_at) 
                VALUES 
                    (:rid, :name, :qty, :cost, :total, NOW())
            ");
        }
        $this->db->bind(':rid', $requestId);
        $this->db->bind(':name', $item['item_name']);
        $this->db->bind(':qty', $item['quantity']);
        $this->db->bind(':cost', $item['unit_cost']);
        $this->db->bind(':total', $total);
        return $this->db->execute();
    }

    public function updateBudgetRequestStatus($id, $tenantId, $status, $stage, $fields = [])
    {
        if ($this->tableHasColumn('budget_requests', 'request_id')) {
            $mapped = [];
            foreach ($fields as $key => $value) {
                $mapped[
                    [
                        'reviewed_by' => 'reviewed_by_user_id',
                        'approved_by' => 'approved_by_user_id',
                        'declined_by' => 'declined_by_user_id'
                    ][$key] ?? $key
                ] = $value;
            }
            $fields = $mapped;
        }
        $sets = ["status = :status", "current_stage = :stage", "updated_at = NOW()"];
        foreach (array_keys($fields) as $key) {
            $sets[] = "{$key} = :{$key}";
        }
        
        $idWhere = $this->tableHasColumn('budget_requests', 'request_id') ? "(id = :id OR request_id = :id)" : "id = :id";
        $sql = "UPDATE budget_requests SET " . implode(', ', $sets) . " WHERE {$idWhere} AND tenant_id = :tid";
        $this->db->query($sql);
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':status', $status);
        $this->db->bind(':stage', $stage);
        
        foreach ($fields as $key => $val) {
            $this->db->bind(":{$key}", $val);
        }
        return $this->db->execute();
    }

    /**
     * Approval Logs
     */
    public function createApprovalLog($tenantId, $entityType, $entityId, $action, $stage, $comment, $actedBy)
    {
        $actedByPublic = $this->getPublicUserId($actedBy);
        if ($this->tableHasColumn('approval_logs', 'log_id')) {
            $this->db->query("
                INSERT INTO approval_logs 
                    (log_id, tenant_id, user_id, entity_type, entity_id, action, stage, comment, acted_by_user_id, created_at) 
                VALUES 
                    (:log_id, :tid, :uid, :type, :eid, :action, :stage, :comment, :uid, NOW())
            ");
            $this->db->bind(':log_id', $this->publicId());
        } else {
            $this->db->query("
                INSERT INTO approval_logs 
                    (tenant_id, entity_type, entity_id, action, stage, comment, acted_by, created_at) 
                VALUES 
                    (:tid, :type, :eid, :action, :stage, :comment, :uid, NOW())
            ");
        }
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':type', $entityType);
        $this->db->bind(':eid', $entityId);
        $this->db->bind(':action', $action);
        $this->db->bind(':stage', $stage);
        $this->db->bind(':comment', $comment);
        $this->db->bind(':uid', $actedByPublic);
        return $this->db->execute();
    }

    public function getApprovalLogsForEntity($tenantId, $entityType, $entityId)
    {
        $entityIds = [$entityId];
        if ($entityType === 'budget_request' && $this->tableHasColumn('budget_requests', 'request_id')) {
            $request = $this->getBudgetRequestById($entityId, $tenantId);
            if ($request) {
                $entityIds[] = $request->request_id;
                $entityIds[] = $request->id;
                $entityIds = array_values(array_unique(array_filter($entityIds, static function ($value) {
                    return $value !== null && $value !== '';
                })));
            }
        }
        $placeholders = [];
        foreach ($entityIds as $index => $unused) {
            $placeholders[] = ':eid' . $index;
        }
        $entityWhere = implode(',', $placeholders);

        if ($this->tableHasColumn('approval_logs', 'acted_by_user_id')) {
            $this->db->query("
                SELECT a.*, u.name as actor_name, u.email as actor_email, u.role as actor_role 
                FROM approval_logs a 
                LEFT JOIN users u ON a.acted_by_user_id = u.user_id 
                WHERE a.tenant_id = :tid AND a.entity_type = :type AND a.entity_id IN ({$entityWhere})
                ORDER BY a.id ASC
            ");
        } else {
            $this->db->query("
                SELECT a.*, u.name as actor_name, u.email as actor_email, u.role as actor_role 
                FROM approval_logs a 
                LEFT JOIN users u ON a.acted_by = u.id 
                WHERE a.tenant_id = :tid AND a.entity_type = :type AND a.entity_id IN ({$entityWhere})
                ORDER BY a.id ASC
            ");
        }
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':type', $entityType);
        foreach ($entityIds as $index => $value) {
            $this->db->bind(':eid' . $index, $value);
        }
        return $this->db->resultSet();
    }

    public function getPendingApprovalsForRole($tenantId, $role, $userId)
    {
        if ($role === 'super_admin') {
            $this->db->query("SELECT * FROM budget_requests WHERE tenant_id = :tid AND current_stage = 'president' AND status = 'under_review' ORDER BY id DESC");
        } elseif ($role === 'secretary' || $role === 'fellowship_admin') {
            $this->db->query("SELECT * FROM budget_requests WHERE tenant_id = :tid AND current_stage = 'secretary' AND status = 'submitted' ORDER BY id DESC");
        } else {
            if ($this->tableHasColumn('budget_requests', 'requested_by_user_id')) {
                $this->db->query("SELECT * FROM budget_requests WHERE tenant_id = :tid AND requested_by_user_id = :uid AND current_stage = 'unit_head' ORDER BY id DESC");
            } else {
                $this->db->query("SELECT * FROM budget_requests WHERE tenant_id = :tid AND requested_by = :uid AND current_stage = 'unit_head' ORDER BY id DESC");
            }
            $this->db->bind(':uid', $userId);
        }
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    /**
     * Saved Flows
     */
    public function getFlowsByTenant($tenantId, $type = null, $status = null)
    {
        $where = ["tenant_id = :tid"];
        if (!empty($type)) {
            $where[] = "type = :type";
        }
        if (!empty($status)) {
            $where[] = "status = :status";
        }

        $this->db->query("SELECT * FROM flows WHERE " . implode(' AND ', $where) . " ORDER BY updated_at DESC, id DESC");
        $this->db->bind(':tid', $tenantId);
        if (!empty($type)) {
            $this->db->bind(':type', $type);
        }
        if (!empty($status)) {
            $this->db->bind(':status', $status);
        }

        return $this->decodeFlowRows($this->db->resultSet());
    }

    public function getFlowById($id, $tenantId)
    {
        if ($this->tableHasColumn('flows', 'flow_id')) {
            $this->db->query("SELECT * FROM flows WHERE (id = :id OR flow_id = :id) AND tenant_id = :tid");
        } else {
            $this->db->query("SELECT * FROM flows WHERE id = :id AND tenant_id = :tid");
        }
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->decodeFlowRow($this->db->single());
    }

    public function getFlowByKey($tenantId, $flowKey)
    {
        $this->db->query("SELECT * FROM flows WHERE tenant_id = :tid AND flow_key = :flow_key");
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':flow_key', $flowKey);
        return $this->decodeFlowRow($this->db->single());
    }

    public function createFlow($tenantId, $userId, $data)
    {
        if ($this->tableHasColumn('flows', 'flow_id')) {
            $flowPublicId = $data['flow_id'] ?? $this->publicId();
            $this->db->query("
                INSERT INTO flows
                    (flow_id, tenant_id, user_id, flow_key, name, type, description, status, flow_json, created_at, updated_at)
                VALUES
                    (:flow_id, :tid, :created_by, :flow_key, :name, :type, :description, :status, :flow_json, NOW(), NOW())
            ");
            $this->db->bind(':flow_id', $flowPublicId);
        } else {
            $flowPublicId = null;
            $this->db->query("
                INSERT INTO flows
                    (tenant_id, flow_key, name, type, description, status, flow_json, created_by, updated_by, created_at, updated_at)
                VALUES
                    (:tid, :flow_key, :name, :type, :description, :status, :flow_json, :created_by, :updated_by, NOW(), NOW())
            ");
        }
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':flow_key', $data['flow_key']);
        $this->db->bind(':name', $data['name']);
        $this->db->bind(':type', $data['type']);
        $this->db->bind(':description', $data['description'] ?? null);
        $this->db->bind(':status', $data['status']);
        $this->db->bind(':flow_json', $data['flow_json']);
        $this->db->bind(':created_by', $userId);
        $this->db->bind(':updated_by', $userId);

        if ($this->db->execute()) {
            return $flowPublicId ?? $this->db->lastInsertId();
        }

        return false;
    }

    public function updateFlow($id, $tenantId, $userId, $data)
    {
        if ($this->tableHasColumn('flows', 'flow_id')) {
            $this->db->query("
                UPDATE flows
                SET flow_key = :flow_key, name = :name, type = :type, description = :description,
                    status = :status, flow_json = :flow_json, user_id = :updated_by, updated_at = NOW()
                WHERE (id = :id OR flow_id = :id) AND tenant_id = :tid
            ");
        } else {
            $this->db->query("
                UPDATE flows
                SET flow_key = :flow_key, name = :name, type = :type, description = :description,
                    status = :status, flow_json = :flow_json, updated_by = :updated_by, updated_at = NOW()
                WHERE id = :id AND tenant_id = :tid
            ");
        }
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':flow_key', $data['flow_key']);
        $this->db->bind(':name', $data['name']);
        $this->db->bind(':type', $data['type']);
        $this->db->bind(':description', $data['description'] ?? null);
        $this->db->bind(':status', $data['status']);
        $this->db->bind(':flow_json', $data['flow_json']);
        $this->db->bind(':updated_by', $userId);
        return $this->db->execute();
    }

    public function updateFlowStatus($id, $tenantId, $status)
    {
        if ($this->tableHasColumn('flows', 'flow_id')) {
            $this->db->query("UPDATE flows SET status = :status, updated_at = NOW() WHERE (id = :id OR flow_id = :id) AND tenant_id = :tid");
        } else {
            $this->db->query("UPDATE flows SET status = :status, updated_at = NOW() WHERE id = :id AND tenant_id = :tid");
        }
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':status', $status);
        return $this->db->execute();
    }

    public function deleteFlow($id, $tenantId)
    {
        if ($this->tableHasColumn('flows', 'flow_id')) {
            $this->db->query("DELETE FROM flows WHERE (id = :id OR flow_id = :id) AND tenant_id = :tid");
        } else {
            $this->db->query("DELETE FROM flows WHERE id = :id AND tenant_id = :tid");
        }
        $this->db->bind(':id', $id);
        $this->db->bind(':tid', $tenantId);
        return $this->db->execute();
    }

    private function decodeFlowRows($rows)
    {
        foreach ($rows as $row) {
            $this->decodeFlowRow($row);
        }
        return $rows;
    }

    private function decodeFlowRow($row)
    {
        if ($row && isset($row->flow_json)) {
            $row->definition = json_decode($row->flow_json);
            unset($row->flow_json);
        }
        return $row;
    }

    /**
     * Reports & Summaries Metrics
     */
    public function getMemberCount($tenantId, $branchId = null)
    {
        if (!empty($branchId)) {
            $this->db->query("
                SELECT COUNT(DISTINCT m.member_id) as count 
                FROM members m
                INNER JOIN member_branches mb ON mb.member_id = m.member_id AND mb.tenant_id = m.tenant_id
                WHERE m.tenant_id = :tid AND mb.branch_id = :bid AND mb.status = 'active'
            ");
            $this->db->bind(':tid', $tenantId);
            $this->db->bind(':bid', $branchId);
            return intval($this->db->single()->count ?? 0);
        }
        $this->db->query("SELECT COUNT(*) as count FROM members WHERE tenant_id = :tid");
        $this->db->bind(':tid', $tenantId);
        return intval($this->db->single()->count ?? 0);
    }

    public function getEventCount($tenantId, $branchId = null)
    {
        $hasBranch = $this->tableHasColumn('events', 'branch_id');
        if (!empty($branchId) && $hasBranch) {
            $this->db->query("SELECT COUNT(*) as count FROM events WHERE tenant_id = :tid AND branch_id = :bid");
            $this->db->bind(':tid', $tenantId);
            $this->db->bind(':bid', $branchId);
            return intval($this->db->single()->count ?? 0);
        }
        $this->db->query("SELECT COUNT(*) as count FROM events WHERE tenant_id = :tid");
        $this->db->bind(':tid', $tenantId);
        return intval($this->db->single()->count ?? 0);
    }

    public function getFinanceSummaryStats($tenantId, $branchId = null)
    {
        if (!empty($branchId) && !$this->supportsBranchScopedFinanceData(true)) {
            throw new RuntimeException('Branch-scoped financial summaries are unavailable without finance and account branch ownership');
        }

        $hasBranchFin = $this->tableHasColumn('finances', 'branch_id');
        $hasBranchAcc = $this->tableHasColumn('finance_accounts', 'branch_id');

        $finWhere = "tenant_id = :tid";
        $finParams = [':tid' => $tenantId];
        if (!empty($branchId) && $hasBranchFin) {
            $finWhere .= " AND branch_id = :bid";
            $finParams[':bid'] = $branchId;
        }

        $this->db->query("
            SELECT 
                SUM(CASE WHEN type = 'income' THEN amount ELSE 0 END) as total_income,
                SUM(CASE WHEN type = 'expense' THEN amount ELSE 0 END) as total_expense
            FROM finances 
            WHERE {$finWhere}
        ");
        foreach ($finParams as $k => $v) {
            $this->db->bind($k, $v);
        }
        $res = $this->db->single();
        
        $accWhere = "tenant_id = :tid AND status = 'active'";
        $accParams = [':tid' => $tenantId];
        if (!empty($branchId) && $hasBranchAcc) {
            $accWhere .= " AND branch_id = :bid";
            $accParams[':bid'] = $branchId;
        }

        $this->db->query("SELECT SUM(current_balance) as balance FROM finance_accounts WHERE {$accWhere}");
        foreach ($accParams as $k => $v) {
            $this->db->bind($k, $v);
        }
        $balRes = $this->db->single();
        
        return [
            'total_income' => floatval($res->total_income ?? 0),
            'total_expense' => floatval($res->total_expense ?? 0),
            'current_balance' => floatval($balRes->balance ?? 0)
        ];
    }

    public function getPendingBudgetRequestsCount($tenantId, $branchId = null)
    {
        $hasBranchBud = $this->tableHasColumn('budget_requests', 'branch_id');
        $where = "tenant_id = :tid AND status = 'submitted'";
        $params = [':tid' => $tenantId];
        if (!empty($branchId) && $hasBranchBud) {
            $where .= " AND branch_id = :bid";
            $params[':bid'] = $branchId;
        }
        $this->db->query("SELECT COUNT(*) as count FROM budget_requests WHERE {$where}");
        foreach ($params as $k => $v) {
            $this->db->bind($k, $v);
        }
        return intval($this->db->single()->count ?? 0);
    }

    public function getGeneralAttendanceRate($tenantId, $branchId = null)
    {
        $hasBranchAtt = $this->tableHasColumn('attendance_records', 'branch_id');
        $where = "tenant_id = :tid";
        $params = [':tid' => $tenantId];
        if (!empty($branchId) && $hasBranchAtt) {
            $where .= " AND branch_id = :bid";
            $params[':bid'] = $branchId;
        }

        $this->db->query("
            SELECT 
                SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) as present,
                COUNT(*) as total
            FROM attendance_records 
            WHERE {$where}
        ");
        foreach ($params as $k => $v) {
            $this->db->bind($k, $v);
        }
        $res = $this->db->single();
        $total = intval($res->total ?? 0);
        if ($total === 0) return 0;
        return round((intval($res->present ?? 0) / $total) * 100, 2);
    }

    public function getFinanceReport($tenantId, $startDate, $endDate, $accountId = null, $categoryId = null, $branchId = null)
    {
        if (!empty($branchId) && !$this->supportsBranchScopedFinanceData(true)) {
            throw new RuntimeException('Branch-scoped financial reports are unavailable without finance and account branch ownership');
        }

        $where = ["f.tenant_id = :tid", "f.transaction_date >= :start", "f.transaction_date <= :end"];
        $params = [
            ':tid' => $tenantId,
            ':start' => $startDate,
            ':end' => $endDate
        ];

        if (!empty($branchId)) {
            $where[] = "f.branch_id = :branch_id";
            $params[':branch_id'] = $branchId;
        }

        if ($accountId !== null && $accountId !== '') {
            $where[] = "f.account_id = :account_id";
            $params[':account_id'] = $accountId;
        }

        if ($categoryId !== null && $categoryId !== '') {
            $where[] = "f.category_id = :category_id";
            $params[':category_id'] = $categoryId;
        }

        $whereClause = implode(" AND ", $where);

        $this->db->query("
            SELECT 
                SUM(CASE WHEN f.type = 'income' THEN f.amount ELSE 0 END) as total_income,
                SUM(CASE WHEN f.type = 'expense' THEN f.amount ELSE 0 END) as total_expense
            FROM finances f
            WHERE {$whereClause}
        ");
        foreach ($params as $k => $v) {
            $this->db->bind($k, $v);
        }
        $totals = $this->db->single();

        $this->db->query("
            SELECT c.name as category_name, SUM(f.amount) as total 
            FROM finances f 
            LEFT JOIN fund_categories c ON f.category_id = c.category_id AND c.tenant_id = f.tenant_id
            WHERE {$whereClause} AND f.type = 'income'
            GROUP BY f.category_id
        ");
        foreach ($params as $k => $v) {
            $this->db->bind($k, $v);
        }
        $incomeByCat = $this->db->resultSet();

        $this->db->query("
            SELECT c.name as category_name, SUM(f.amount) as total 
            FROM finances f 
            LEFT JOIN fund_categories c ON f.category_id = c.category_id AND c.tenant_id = f.tenant_id
            WHERE {$whereClause} AND f.type = 'expense'
            GROUP BY f.category_id
        ");
        foreach ($params as $k => $v) {
            $this->db->bind($k, $v);
        }
        $expenseByCat = $this->db->resultSet();

        $this->db->query("
            SELECT f.*, c.name as category_name, a.account_name 
            FROM finances f 
            LEFT JOIN fund_categories c ON f.category_id = c.category_id AND c.tenant_id = f.tenant_id
            LEFT JOIN finance_accounts a ON f.account_id = a.account_id AND a.tenant_id = f.tenant_id
            WHERE {$whereClause}
            ORDER BY f.transaction_date DESC, f.id DESC
        ");
        foreach ($params as $k => $v) {
            $this->db->bind($k, $v);
        }
        $txs = $this->db->resultSet();

        $accountWhere = "tenant_id = :tid AND status = 'active'";
        $this->db->query("
            SELECT account_id, account_name, account_type, opening_balance, current_balance 
            FROM finance_accounts 
            WHERE {$accountWhere}" . (!empty($branchId) ? " AND branch_id = :branch_id" : "") . "
        ");
        $this->db->bind(':tid', $tenantId);
        if (!empty($branchId)) {
            $this->db->bind(':branch_id', $branchId);
        }
        $accounts = $this->db->resultSet();

        return [
            'total_income' => floatval($totals->total_income ?? 0),
            'total_expense' => floatval($totals->total_expense ?? 0),
            'balance' => floatval(($totals->total_income ?? 0) - ($totals->total_expense ?? 0)),
            'income_by_category' => $incomeByCat,
            'expense_by_category' => $expenseByCat,
            'transactions' => $txs,
            'account_breakdown' => $accounts
        ];
    }

    public function getAttendanceReport($tenantId, $startDate, $endDate, $deptId = null)
    {
        $where = ["r.tenant_id = :tid", "s.session_date >= :start", "s.session_date <= :end"];
        $params = [
            ':tid' => $tenantId,
            ':start' => $startDate,
            ':end' => $endDate
        ];

        $deptJoin = "";
        if ($deptId !== null && $deptId !== '') {
            $deptJoin = "INNER JOIN member_departments md ON r.member_id = md.member_id AND md.tenant_id = r.tenant_id AND md.department_id = :dept_id";
            $params[':dept_id'] = $deptId;
        }

        $whereClause = implode(" AND ", $where);

        $this->db->query("
            SELECT 
                SUM(CASE WHEN r.status = 'present' THEN 1 ELSE 0 END) as total_present,
                SUM(CASE WHEN r.status = 'absent' THEN 1 ELSE 0 END) as total_absent,
                SUM(CASE WHEN r.status = 'excused' THEN 1 ELSE 0 END) as total_excused,
                COUNT(r.id) as total
            FROM attendance_records r
            LEFT JOIN attendance_sessions s ON r.session_id = s.session_id AND s.tenant_id = r.tenant_id
            {$deptJoin}
            WHERE {$whereClause}
        ");
        foreach ($params as $k => $v) {
            $this->db->bind($k, $v);
        }
        $tallies = $this->db->single();

        $totalCount = intval($tallies->total ?? 0);
        $presentCount = intval($tallies->total_present ?? 0);
        $rate = $totalCount > 0 ? round(($presentCount / $totalCount) * 100, 2) : 0;

        $memberSummariesQuery = "
            SELECT 
                m.member_id,
                m.first_name,
                m.last_name,
                SUM(CASE WHEN r.status = 'present' THEN 1 ELSE 0 END) as present_count,
                SUM(CASE WHEN r.status = 'absent' THEN 1 ELSE 0 END) as absent_count,
                SUM(CASE WHEN r.status = 'excused' THEN 1 ELSE 0 END) as excused_count,
                COUNT(r.id) as total_sessions
            FROM members m
        ";

        if ($deptId !== null && $deptId !== '') {
            $memberSummariesQuery .= " INNER JOIN member_departments md ON m.member_id = md.member_id AND md.tenant_id = m.tenant_id AND md.department_id = :dept_id ";
        }

        $memberSummariesQuery .= "
            LEFT JOIN attendance_records r ON m.member_id = r.member_id AND r.tenant_id = m.tenant_id
            LEFT JOIN attendance_sessions s ON r.session_id = s.session_id AND s.tenant_id = r.tenant_id
            WHERE m.tenant_id = :tid 
                            AND (s.session_date >= :start OR s.session_id IS NULL) 
                            AND (s.session_date <= :end OR s.session_id IS NULL)
                        GROUP BY m.member_id
            ORDER BY m.last_name ASC, m.first_name ASC
        ";

        $this->db->query($memberSummariesQuery);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':start', $startDate);
        $this->db->bind(':end', $endDate);
        if ($deptId !== null && $deptId !== '') {
            $this->db->bind(':dept_id', $deptId);
        }
        $memberSummaries = $this->db->resultSet();

        return [
            'total_present' => intval($tallies->total_present ?? 0),
            'total_absent' => intval($tallies->total_absent ?? 0),
            'total_excused' => intval($tallies->total_excused ?? 0),
            'attendance_rate' => $rate,
            'member_attendance_summary' => $memberSummaries
        ];
    }

    public function getEventsReport($tenantId)
    {
        $this->db->query("
            SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN event_date >= CURDATE() THEN 1 ELSE 0 END) as upcoming,
                SUM(CASE WHEN event_date < CURDATE() THEN 1 ELSE 0 END) as past
            FROM events
            WHERE tenant_id = :tid
        ");
        $this->db->bind(':tid', $tenantId);
        $counts = $this->db->single();

        $this->db->query("
            SELECT * FROM events 
            WHERE tenant_id = :tid AND event_date >= CURDATE() 
            ORDER BY event_date ASC LIMIT 10
        ");
        $this->db->bind(':tid', $tenantId);
        $upcomingList = $this->db->resultSet();

        $this->db->query("
            SELECT * FROM events 
            WHERE tenant_id = :tid AND event_date < CURDATE() 
            ORDER BY event_date DESC LIMIT 10
        ");
        $this->db->bind(':tid', $tenantId);
        $pastList = $this->db->resultSet();

        $this->db->query("
            SELECT 
                e.event_id,
                e.title as event_title,
                e.event_date,
                s.title as session_title,
                SUM(CASE WHEN r.status = 'present' THEN 1 ELSE 0 END) as present_count,
                COUNT(r.id) as total_records
            FROM events e
            INNER JOIN attendance_sessions s ON e.event_id = s.event_id AND s.tenant_id = e.tenant_id
            INNER JOIN attendance_records r ON s.session_id = r.session_id AND r.tenant_id = s.tenant_id
            WHERE e.tenant_id = :tid
            GROUP BY s.session_id
            ORDER BY e.event_date DESC
        ");
        $this->db->bind(':tid', $tenantId);
        $eventAttendance = $this->db->resultSet();

        foreach ($eventAttendance as $ea) {
            $total = intval($ea->total_records ?? 0);
            $present = intval($ea->present_count ?? 0);
            $ea->attendance_rate = $total > 0 ? round(($present / $total) * 100, 2) : 0;
        }

        return [
            'total_events' => intval($counts->total ?? 0),
            'upcoming_events_count' => intval($counts->upcoming ?? 0),
            'past_events_count' => intval($counts->past ?? 0),
            'upcoming_events' => $upcomingList,
            'past_events' => $pastList,
            'event_attendance_summary' => $eventAttendance
        ];
    }

    public function getDepartmentsReport($tenantId)
    {
        $this->db->query("SELECT COUNT(*) as count FROM departments WHERE tenant_id = :tid");
        $this->db->bind(':tid', $tenantId);
        $deptCount = $this->db->single()->count;

        $this->db->query("
            SELECT 
                d.department_id,
                d.name as department_name,
                COUNT(md.id) as member_count
            FROM departments d
            LEFT JOIN member_departments md ON d.department_id = md.department_id AND md.tenant_id = d.tenant_id
            WHERE d.tenant_id = :tid
            GROUP BY d.department_id
            ORDER BY d.name ASC
        ");
        $this->db->bind(':tid', $tenantId);
        $membersByDept = $this->db->resultSet();

        $this->db->query("
            SELECT 
                d.department_id,
                d.name as department_name,
                a.account_id,
                a.account_name,
                a.opening_balance,
                a.current_balance
            FROM departments d
            INNER JOIN finance_accounts a ON d.department_id = a.department_id AND a.tenant_id = d.tenant_id
            WHERE d.tenant_id = :tid AND a.status = 'active'
            ORDER BY d.name ASC
        ");
        $this->db->bind(':tid', $tenantId);
        $financeSummary = $this->db->resultSet();

        return [
            'department_count' => intval($deptCount ?? 0),
            'members_by_department' => $membersByDept,
            'department_finance_summary' => $financeSummary
        ];
    }

    /**
     * Roles & Permissions Model Helpers
     */
    public function getAvailableRoles()
    {
        return [
            (object)['id' => 1, 'name' => 'super_admin', 'description' => 'Organization owner with full access'],
            (object)['id' => 2, 'name' => 'pastor', 'description' => 'Pastoral oversight and approvals'],
            (object)['id' => 3, 'name' => 'fellowship_admin', 'description' => 'Administrative access'],
            (object)['id' => 4, 'name' => 'president', 'description' => 'Leadership review access'],
            (object)['id' => 5, 'name' => 'secretary', 'description' => 'Secretary review access'],
            (object)['id' => 6, 'name' => 'finance_officer', 'description' => 'Finance operations access'],
            (object)['id' => 7, 'name' => 'unit_head', 'description' => 'Unit budget request access'],
            (object)['id' => 8, 'name' => 'department_leader', 'description' => 'Department leadership access'],
            (object)['id' => 9, 'name' => 'member', 'description' => 'Standard member access']
        ];
    }

    public function assignUserRole($userId, $tenantId, $role)
    {
        $userIdPublic = $this->getPublicUserId($userId);
        $userIdInt = $this->getIntegerUserId($userId);
        $tenantIdPublic = $this->getPublicTenantId($tenantId);
        $tenantIdInt = $this->getIntegerTenantId($tenantId);

        // 1. Update users table role field for backward compatibility
        if ($this->tableHasColumn('users', 'user_id')) {
            $this->db->query("UPDATE users SET role = :role WHERE user_id = :user_id AND tenant_id = :tid");
            $this->db->bind(':user_id', $userIdPublic);
            $this->db->bind(':tid', $tenantIdPublic);
        } else {
            $this->db->query("UPDATE users SET role = :role WHERE id = :user_id AND tenant_id = :tid");
            $this->db->bind(':user_id', $userIdInt);
            $this->db->bind(':tid', $tenantIdInt);
        }
        $this->db->bind(':role', $role);
        $this->db->execute();

        // 2. Insert or Update user_roles table
        return $this->saveUserRole($tenantIdPublic, $userIdPublic, $role);
    }

    public function removeUserRole($userId, $tenantId, $role)
    {
        $userIdPublic = $this->getPublicUserId($userId);
        $userIdInt = $this->getIntegerUserId($userId);
        $tenantIdPublic = $this->getPublicTenantId($tenantId);
        $tenantIdInt = $this->getIntegerTenantId($tenantId);

        // 1. Delete from user_roles table using public IDs
        $this->db->query("DELETE FROM user_roles WHERE user_id = :user_id AND tenant_id = :tid AND role = :role");
        $this->db->bind(':user_id', $userIdPublic);
        $this->db->bind(':tid', $tenantIdPublic);
        $this->db->bind(':role', $role);
        $this->db->execute();

        // 2. Revert active users table role field back to 'member' if the revoked role was active
        if ($this->tableHasColumn('users', 'user_id')) {
            $this->db->query("UPDATE users SET role = 'member' WHERE user_id = :user_id AND tenant_id = :tid AND role = :role");
            $this->db->bind(':user_id', $userIdPublic);
            $this->db->bind(':tid', $tenantIdPublic);
        } else {
            $this->db->query("UPDATE users SET role = 'member' WHERE id = :user_id AND tenant_id = :tid AND role = :role");
            $this->db->bind(':user_id', $userIdInt);
            $this->db->bind(':tid', $tenantIdInt);
        }
        $this->db->bind(':role', $role);
        return $this->db->execute();
    }

    public function getUserRolesAndPermissions($userId, $tenantId)
    {
        if ($this->tableHasColumn('users', 'user_id')) {
            $this->db->query("SELECT id, user_id, name, email, role FROM users WHERE (user_id = :id OR id = :id) AND tenant_id = :tid");
        } else {
            $this->db->query("SELECT id, name, email, role FROM users WHERE id = :id AND tenant_id = :tid");
        }
        $this->db->bind(':id', $userId);
        $this->db->bind(':tid', $tenantId);
        $user = $this->db->single();
        
        if (!$user) {
            return null;
        }

        $permissionsByRole = [
            'super_admin' => ['*'],
            'pastor' => ['members.read', 'events.read', 'finance.read', 'approvals.review', 'reports.read'],
            'fellowship_admin' => ['members.manage', 'events.manage', 'finance.manage', 'reports.read'],
            'president' => ['members.read', 'finance.read', 'approvals.review', 'reports.read'],
            'secretary' => ['members.read', 'approvals.review', 'reports.read'],
            'finance_officer' => ['finance.manage', 'reports.read'],
            'unit_head' => ['budget_requests.create', 'budget_requests.read'],
            'department_leader' => ['members.read', 'attendance.manage'],
            'member' => ['profile.read']
        ];
        $permissions = $permissionsByRole[$user->role] ?? $permissionsByRole['member'];

        return [
            'id' => intval($user->id),
            'user_id' => $user->user_id ?? intval($user->id),
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'permissions' => $permissions
        ];
    }

    private function saveUserRole($tenantId, $userId, $role)
    {
        $tenantIdPublic = $this->getPublicTenantId($tenantId);
        $userIdPublic = $this->getPublicUserId($userId);

        if ($this->tableHasColumn('user_roles', 'organization_id')) {
            $this->db->query("
                INSERT INTO user_roles (user_id, organization_id, tenant_id, role)
                VALUES (:user_id, :org_id, :tid, :role)
                ON DUPLICATE KEY UPDATE role = :role_update
            ");
            $this->db->bind(':user_id', $userIdPublic);
            $this->db->bind(':org_id', $tenantIdPublic);
            $this->db->bind(':tid', $tenantIdPublic);
            $this->db->bind(':role', $role);
            $this->db->bind(':role_update', $role);
            return $this->db->execute();
        }

        $this->db->query("
            INSERT INTO user_roles (tenant_id, user_id, role)
            VALUES (:tid, :user_id, :role)
            ON DUPLICATE KEY UPDATE role = :role_update
        ");
        $this->db->bind(':tid', $tenantIdPublic);
        $this->db->bind(':user_id', $userIdPublic);
        $this->db->bind(':role', $role);
        $this->db->bind(':role_update', $role);
        return $this->db->execute();
    }

    public function getPublicUserId($id)
    {
        if (empty($id)) return null;
        if (!is_numeric($id)) return $id; // already a public string ID
        $this->db->query("SELECT user_id FROM users WHERE id = :id");
        $this->db->bind(':id', $id);
        $res = $this->db->single();
        return $res ? $res->user_id : $id;
    }

    public function getPublicTenantId($id)
    {
        if (empty($id)) return null;
        if (!is_numeric($id)) return $id; // already a public string ID
        $this->db->query("SELECT tenant_id FROM tenants WHERE id = :id");
        $this->db->bind(':id', $id);
        $res = $this->db->single();
        return $res ? $res->tenant_id : $id;
    }

    public function getIntegerUserId($id)
    {
        if (empty($id)) return null;
        if (is_numeric($id)) return intval($id); // already an integer ID
        $this->db->query("SELECT id FROM users WHERE user_id = :id");
        $this->db->bind(':id', $id);
        $res = $this->db->single();
        return $res ? intval($res->id) : null;
    }

    public function getIntegerTenantId($id)
    {
        if (empty($id)) return null;
        if (is_numeric($id)) return intval($id); // already an integer ID
        $this->db->query("SELECT id FROM tenants WHERE tenant_id = :id");
        $this->db->bind(':id', $id);
        $res = $this->db->single();
        return $res ? intval($res->id) : null;
    }

    private function publicId()
    {
        return hash('sha256', uniqid('', true) . microtime(true) . random_int(1000, 9999));
    }

    public function supportsBranchScopedFinanceData(bool $requireAccountBranch = false): bool
    {
        if (!$this->tableHasColumn('finances', 'branch_id')) {
            return false;
        }

        return !$requireAccountBranch || $this->tableHasColumn('finance_accounts', 'branch_id');
    }

    private static $columnCache = [];

    public static function clearColumnCache(): void
    {
        self::$columnCache = [];
    }

    protected function tableHasColumn($table, $column)
    {
        $cacheKey = $table . '.' . $column;
        if (array_key_exists($cacheKey, self::$columnCache)) {
            return self::$columnCache[$cacheKey];
        }
        $this->db->query("
            SELECT COUNT(*) as count
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table_name
              AND COLUMN_NAME = :column_name
        ");
        $this->db->bind(':table_name', $table);
        $this->db->bind(':column_name', $column);
        $row = $this->db->single();
        return self::$columnCache[$cacheKey] = (intval($row->count ?? 0) > 0);
    }

    private function tableHasColumnStrict($table, $column)
    {
        $cacheKey = $table . '.' . $column;
        if (array_key_exists($cacheKey, self::$columnCache)) {
            return self::$columnCache[$cacheKey];
        }
        $this->db->queryStrict("SELECT COUNT(*) as count FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name");
        $this->db->bindStrict(':table_name', $table);
        $this->db->bindStrict(':column_name', $column);
        $row = $this->db->singleStrict();
        return self::$columnCache[$cacheKey] = ((int) ($row->count ?? 0) > 0);
    }


    public function getFollowUpCampaigns(string $tenantId, ?string $branchId = null, ?string $status = null, int $limit = 50, int $offset = 0): array
    {
        $sql = "SELECT c.*, 
                       (SELECT COUNT(*) FROM follow_up_steps s WHERE s.campaign_id = c.campaign_id) as steps_count,
                       (SELECT COUNT(*) FROM follow_up_executions e WHERE e.campaign_id = c.campaign_id) as executions_count,
                       (SELECT MAX(e.created_at) FROM follow_up_executions e WHERE e.campaign_id = c.campaign_id) as last_activity_at,
                       (SELECT COUNT(*) FROM follow_up_executions e WHERE e.campaign_id = c.campaign_id AND e.status = 'delivered') as delivered_count,
                       (SELECT COUNT(*) FROM follow_up_executions e WHERE e.campaign_id = c.campaign_id AND e.status = 'failed') as failed_count
                FROM follow_up_campaigns c
                WHERE c.tenant_id = :tenant_id";
        if ($branchId !== null) {
            $sql .= " AND (c.branch_id = :branch_id OR c.branch_id IS NULL)";
        }
        if ($status !== null) {
            $sql .= " AND c.status = :status";
        }
        $sql .= " ORDER BY c.created_at DESC LIMIT :limit OFFSET :offset";

        $this->db->queryStrict($sql);
        $this->db->bindStrict(':tenant_id', $tenantId);
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        if ($status !== null) {
            $this->db->bindStrict(':status', $status);
        }
        $this->db->bindStrict(':limit', $limit, PDO::PARAM_INT);
        $this->db->bindStrict(':offset', $offset, PDO::PARAM_INT);
        $rows = $this->db->resultSetStrict();
        foreach ($rows as $row) {
            $deliv = (int) ($row->delivered_count ?? 0);
            $failed = (int) ($row->failed_count ?? 0);
            $totalAttempts = $deliv + $failed;
            $row->delivery_rate = $totalAttempts > 0 ? round(($deliv / $totalAttempts) * 100, 1) : 0.0;
        }
        return $rows;
    }

    public function countFollowUpCampaigns(string $tenantId, ?string $branchId = null, ?string $status = null): int
    {
        $sql = "SELECT COUNT(*) as total FROM follow_up_campaigns WHERE tenant_id = :tenant_id";
        if ($branchId !== null) {
            $sql .= " AND (branch_id = :branch_id OR branch_id IS NULL)";
        }
        if ($status !== null) {
            $sql .= " AND status = :status";
        }
        $this->db->queryStrict($sql);
        $this->db->bindStrict(':tenant_id', $tenantId);
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        if ($status !== null) {
            $this->db->bindStrict(':status', $status);
        }
        $row = $this->db->singleStrict();
        return (int) ($row->total ?? 0);
    }

    public function getFollowUpCampaignById(string $campaignId, string $tenantId)
    {
        $this->db->queryStrict("SELECT * FROM follow_up_campaigns WHERE campaign_id = :campaign_id AND tenant_id = :tenant_id LIMIT 1");
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->singleStrict();
    }

    public function getFollowUpSteps(string $campaignId, string $tenantId): array
    {
        $this->db->queryStrict("SELECT * FROM follow_up_steps WHERE campaign_id = :campaign_id AND tenant_id = :tenant_id ORDER BY step_order ASC");
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->resultSetStrict();
    }

    public function getFollowUpAudience(string $campaignId, string $tenantId)
    {
        $this->db->queryStrict("SELECT * FROM follow_up_audiences WHERE campaign_id = :campaign_id AND tenant_id = :tenant_id LIMIT 1");
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->singleStrict();
    }

    public function createFollowUpCampaign(array $campaignData, array $stepsData, array $audienceData): ?string
    {
        $campaignId = $campaignData['campaign_id'] ?? $this->publicId();
        $tenantId = $campaignData['tenant_id'];

        $hasTriggerConfig = $this->tableHasColumnStrict('follow_up_campaigns', 'trigger_config');
        $triggerConfigJson = !empty($campaignData['trigger_config']) ? (is_string($campaignData['trigger_config']) ? $campaignData['trigger_config'] : json_encode($campaignData['trigger_config'])) : null;

        if ($hasTriggerConfig) {
            $this->db->queryStrict("INSERT INTO follow_up_campaigns (campaign_id, tenant_id, branch_id, name, description, audience_type, status, trigger_type, trigger_config, channel, schedule_type, scheduled_at, timezone, created_by, created_at) VALUES (:campaign_id, :tenant_id, :branch_id, :name, :description, :audience_type, :status, :trigger_type, :trigger_config, :channel, :schedule_type, :scheduled_at, :timezone, :created_by, NOW())");
            $this->db->bindStrict(':trigger_config', $triggerConfigJson);
        } else {
            $this->db->queryStrict("INSERT INTO follow_up_campaigns (campaign_id, tenant_id, branch_id, name, description, audience_type, status, trigger_type, channel, schedule_type, scheduled_at, timezone, created_by, created_at) VALUES (:campaign_id, :tenant_id, :branch_id, :name, :description, :audience_type, :status, :trigger_type, :channel, :schedule_type, :scheduled_at, :timezone, :created_by, NOW())");
        }
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $this->db->bindStrict(':branch_id', $campaignData['branch_id'] ?? null);
        $this->db->bindStrict(':name', $campaignData['name']);
        $this->db->bindStrict(':description', $campaignData['description'] ?? null);
        $this->db->bindStrict(':audience_type', $campaignData['audience_type'] ?? 'selected');
        $this->db->bindStrict(':status', $campaignData['status'] ?? 'draft');
        $this->db->bindStrict(':trigger_type', $campaignData['trigger_type'] ?? 'manual');
        $this->db->bindStrict(':channel', $campaignData['channel'] ?? 'email');
        $this->db->bindStrict(':schedule_type', $campaignData['schedule_type'] ?? 'immediate');
        $this->db->bindStrict(':scheduled_at', $campaignData['scheduled_at'] ?? null);
        $this->db->bindStrict(':timezone', $campaignData['timezone'] ?? 'UTC');
        $this->db->bindStrict(':created_by', $campaignData['created_by']);
        if (!$this->db->executeStrict()) {
            return null;
        }

        $audienceId = $this->publicId();
        $this->db->queryStrict("INSERT INTO follow_up_audiences (audience_id, campaign_id, tenant_id, audience_type, member_id, selected_member_ids, filter_definition, created_at) VALUES (:audience_id, :campaign_id, :tenant_id, :audience_type, :member_id, :selected_member_ids, :filter_definition, NOW())");
        $this->db->bindStrict(':audience_id', $audienceId);
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $this->db->bindStrict(':audience_type', $audienceData['audience_type'] ?? 'selected');
        $this->db->bindStrict(':member_id', $audienceData['member_id'] ?? null);
        $this->db->bindStrict(':selected_member_ids', $audienceData['selected_member_ids'] ?? null);
        $this->db->bindStrict(':filter_definition', $audienceData['filter_definition'] ?? null);
        $this->db->executeStrict();

        foreach ($stepsData as $step) {
            $stepId = $step['step_id'] ?? $this->publicId();
            $this->db->queryStrict("INSERT INTO follow_up_steps (step_id, campaign_id, tenant_id, step_order, delay_amount, delay_unit, message_template, is_active, created_at) VALUES (:step_id, :campaign_id, :tenant_id, :step_order, :delay_amount, :delay_unit, :message_template, :is_active, NOW())");
            $this->db->bindStrict(':step_id', $stepId);
            $this->db->bindStrict(':campaign_id', $campaignId);
            $this->db->bindStrict(':tenant_id', $tenantId);
            $this->db->bindStrict(':step_order', $step['step_order'] ?? 1);
            $this->db->bindStrict(':delay_amount', $step['delay_amount'] ?? 0);
            $this->db->bindStrict(':delay_unit', $step['delay_unit'] ?? 'minutes');
            $this->db->bindStrict(':message_template', $step['message_template']);
            $this->db->bindStrict(':is_active', $step['is_active'] ?? 1);
            $this->db->executeStrict();
        }

        return $campaignId;
    }

    public function updateFollowUpCampaign(string $campaignId, string $tenantId, array $data): bool
    {
        $fields = [];
        $params = [':campaign_id' => $campaignId, ':tenant_id' => $tenantId];

        if (array_key_exists('name', $data)) {
            $fields[] = 'name = :name';
            $params[':name'] = $data['name'];
        }
        if (array_key_exists('description', $data)) {
            $fields[] = 'description = :description';
            $params[':description'] = $data['description'];
        }
        if (array_key_exists('status', $data)) {
            $fields[] = 'status = :status';
            $params[':status'] = $data['status'];
        }
        if (array_key_exists('channel', $data)) {
            $fields[] = 'channel = :channel';
            $params[':channel'] = $data['channel'];
        }
        if (array_key_exists('trigger_type', $data)) {
            $fields[] = 'trigger_type = :trigger_type';
            $params[':trigger_type'] = $data['trigger_type'];
        }
        if (array_key_exists('trigger_config', $data) && $this->tableHasColumnStrict('follow_up_campaigns', 'trigger_config')) {
            $fields[] = 'trigger_config = :trigger_config';
            $params[':trigger_config'] = !empty($data['trigger_config']) ? (is_string($data['trigger_config']) ? $data['trigger_config'] : json_encode($data['trigger_config'])) : null;
        }
        if (array_key_exists('schedule_type', $data)) {
            $fields[] = 'schedule_type = :schedule_type';
            $params[':schedule_type'] = $data['schedule_type'];
        }
        if (array_key_exists('scheduled_at', $data)) {
            $fields[] = 'scheduled_at = :scheduled_at';
            $params[':scheduled_at'] = $data['scheduled_at'];
        }
        if (array_key_exists('timezone', $data)) {
            $fields[] = 'timezone = :timezone';
            $params[':timezone'] = $data['timezone'];
        }

        if (empty($fields)) {
            return true;
        }

        $fields[] = 'updated_at = NOW()';
        $sql = "UPDATE follow_up_campaigns SET " . implode(', ', $fields) . " WHERE campaign_id = :campaign_id AND tenant_id = :tenant_id";
        $this->db->queryStrict($sql);
        foreach ($params as $k => $v) {
            $this->db->bindStrict($k, $v);
        }
        return $this->db->executeStrict();
    }

    public function hasFollowUpExecutions(string $campaignId, string $tenantId): bool
    {
        $this->db->queryStrict("SELECT 1 FROM follow_up_executions
                                WHERE campaign_id = :campaign_id AND tenant_id = :tenant_id
                                LIMIT 1");
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return (bool) $this->db->singleStrict();
    }

    public function updateFollowUpCampaignStatus(string $campaignId, string $tenantId, string $newStatus): bool
    {
        $this->db->queryStrict("UPDATE follow_up_campaigns SET status = :status, updated_at = NOW() WHERE campaign_id = :campaign_id AND tenant_id = :tenant_id");
        $this->db->bindStrict(':status', $newStatus);
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->executeStrict();
    }

    public function createFollowUpExecution(array $executionData): ?string
    {
        $executionId = $executionData['execution_id'] ?? $this->publicId();
        $this->db->queryStrict("INSERT INTO follow_up_executions (execution_id, idempotency_key, campaign_id, step_id, tenant_id, branch_id, member_id, status, scheduled_at, started_at, created_at) VALUES (:execution_id, :idempotency_key, :campaign_id, :step_id, :tenant_id, :branch_id, :member_id, :status, :scheduled_at, :started_at, NOW())");
        $this->db->bindStrict(':execution_id', $executionId);
        $this->db->bindStrict(':idempotency_key', $executionData['idempotency_key']);
        $this->db->bindStrict(':campaign_id', $executionData['campaign_id']);
        $this->db->bindStrict(':step_id', $executionData['step_id']);
        $this->db->bindStrict(':tenant_id', $executionData['tenant_id']);
        $this->db->bindStrict(':branch_id', $executionData['branch_id'] ?? null);
        $this->db->bindStrict(':member_id', $executionData['member_id']);
        $this->db->bindStrict(':status', $executionData['status'] ?? 'scheduled');
        $this->db->bindStrict(':scheduled_at', $executionData['scheduled_at'] ?? null);
        $this->db->bindStrict(':started_at', $executionData['started_at'] ?? null);
        return $this->db->executeStrict() ? $executionId : null;
    }

    public function updateFollowUpExecution(string $executionId, string $tenantId, string $status, ?string $smsMessageId = null, ?string $failureReason = null): bool
    {
        $this->db->queryStrict("UPDATE follow_up_executions SET status = :status, sms_message_id = :sms_message_id, failure_reason = :failure_reason, completed_at = NOW() WHERE execution_id = :execution_id AND tenant_id = :tenant_id");
        $this->db->bindStrict(':status', $status);
        $this->db->bindStrict(':sms_message_id', $smsMessageId);
        $this->db->bindStrict(':failure_reason', $failureReason);
        $this->db->bindStrict(':execution_id', $executionId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->executeStrict();
    }

    public function getFollowUpExecutions(string $campaignId, string $tenantId, int $limit = 50): array
    {
        $sql = "SELECT e.*, m.first_name, m.last_name, s.step_order, s.message_template,
                       sms.provider_message_id, sms.status AS sms_status, sms.sent_at AS sms_sent_at, sms.delivered_at AS sms_delivered_at
                FROM follow_up_executions e
                LEFT JOIN members m ON m.member_id = e.member_id AND m.tenant_id = e.tenant_id
                LEFT JOIN follow_up_steps s ON s.step_id = e.step_id
                LEFT JOIN sms_messages sms ON sms.sms_message_id = e.sms_message_id AND sms.tenant_id = e.tenant_id
                WHERE e.campaign_id = :campaign_id AND e.tenant_id = :tenant_id
                ORDER BY e.created_at DESC
                LIMIT :limit";
        $this->db->queryStrict($sql);
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $this->db->bindStrict(':limit', $limit, PDO::PARAM_INT);
        return $this->db->resultSetStrict();
    }

    public function getExecutionByIdempotencyKey(string $idempotencyKey, string $tenantId)
    {
        $this->db->queryStrict("SELECT * FROM follow_up_executions WHERE idempotency_key = :key AND tenant_id = :tenant_id LIMIT 1");
        $this->db->bindStrict(':key', $idempotencyKey);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->singleStrict();
    }

    public function getFilteredMemberIds(string $tenantId, ?string $branchId, array $filters): array
    {
        $sql = "SELECT member_id FROM members WHERE tenant_id = :tenant_id AND status != 'deleted'";
        if ($branchId !== null) {
            $sql .= " AND branch_id = :branch_id";
        }
        if (!empty($filters['status'])) {
            $sql .= " AND status = :status";
        }
        if (!empty($filters['gender'])) {
            $sql .= " AND gender = :gender";
        }
        if (!empty($filters['department_id'])) {
            $sql .= " AND department_id = :department_id";
        }
        $sql .= " ORDER BY last_name ASC, first_name ASC LIMIT 500";

        $this->db->queryStrict($sql);
        $this->db->bindStrict(':tenant_id', $tenantId);
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        if (!empty($filters['status'])) {
            $this->db->bindStrict(':status', $filters['status']);
        }
        if (!empty($filters['gender'])) {
            $this->db->bindStrict(':gender', $filters['gender']);
        }
        if (!empty($filters['department_id'])) {
            $this->db->bindStrict(':department_id', $filters['department_id']);
        }

        $rows = $this->db->resultSetStrict();
        $ids = [];
        foreach ($rows as $r) {
            if (!empty($r->member_id)) {
                $ids[] = $r->member_id;
            }
        }
        return $ids;
    }

    public function getFollowUpCampaignsByTrigger(?string $tenantId, string $triggerType, ?string $branchId = null): array
    {
        $sql = "SELECT * FROM follow_up_campaigns WHERE trigger_type = :trigger_type AND status = 'active'";
        if ($tenantId !== null) {
            $sql .= " AND tenant_id = :tenant_id";
        }
        if ($branchId !== null) {
            $sql .= " AND (branch_id = :branch_id OR branch_id IS NULL)";
        }
        $sql .= " ORDER BY id ASC";

        $this->db->queryStrict($sql);
        $this->db->bindStrict(':trigger_type', $triggerType);
        if ($tenantId !== null) {
            $this->db->bindStrict(':tenant_id', $tenantId);
        }
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        return $this->db->resultSetStrict();
    }

    public function getFollowUpStepById(string $stepId, string $tenantId)
    {
        $this->db->queryStrict("SELECT * FROM follow_up_steps WHERE step_id = :step_id AND tenant_id = :tenant_id LIMIT 1");
        $this->db->bindStrict(':step_id', $stepId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->singleStrict();
    }

    public function getNextFollowUpStep(string $campaignId, string $tenantId, int $currentStepOrder)
    {
        $this->db->queryStrict("SELECT * FROM follow_up_steps WHERE campaign_id = :campaign_id AND tenant_id = :tenant_id AND step_order > :current_order AND is_active = 1 ORDER BY step_order ASC LIMIT 1");
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $this->db->bindStrict(':current_order', $currentStepOrder, PDO::PARAM_INT);
        return $this->db->singleStrict();
    }

    public function getMembersWithBirthday(string $tenantId, string $targetMonthDay, ?string $branchId = null): array
    {
        $sql = "SELECT m.member_id, m.first_name, m.last_name, m.email, m.phone, m.date_of_birth
                FROM members m
                WHERE m.tenant_id = :tenant_id
                  AND m.status = 'active'
                  AND m.date_of_birth IS NOT NULL
                  AND DATE_FORMAT(m.date_of_birth, '%m-%d') = :target_md";
        if ($branchId !== null) {
            $sql .= " AND EXISTS (SELECT 1 FROM member_branches mb WHERE mb.member_id = m.member_id AND mb.tenant_id = m.tenant_id AND mb.branch_id = :branch_id AND mb.status = 'active')";
        }
        $sql .= " ORDER BY m.last_name ASC, m.first_name ASC";

        $this->db->queryStrict($sql);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $this->db->bindStrict(':target_md', $targetMonthDay);
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        return $this->db->resultSetStrict();
    }

    public function getMembersWithInactivity(string $tenantId, int $daysInactive, ?string $branchId = null, ?string $referenceDate = null): array
    {
        $refDate = $referenceDate ?: date('Y-m-d');
        $sql = "SELECT m.member_id, m.first_name, m.last_name, m.phone,
                       GREATEST(
                           COALESCE((SELECT MAX(s.session_date) 
                                     FROM attendance_records r 
                                     JOIN attendance_sessions s ON s.session_id = r.session_id 
                                     WHERE r.member_id = m.member_id AND r.tenant_id = m.tenant_id AND r.status = 'present'), '1970-01-01'),
                           COALESCE((SELECT MAX(DATE(a.created_at)) 
                                     FROM attendance a 
                                     WHERE a.member_id = m.member_id AND a.tenant_id = m.tenant_id AND a.status IN ('present', 'late')), '1970-01-01'),
                           COALESCE(m.joined_at, DATE(m.created_at), '1970-01-01')
                       ) AS last_activity_date
                FROM members m
                WHERE m.tenant_id = :tenant_id
                  AND m.status = 'active'";
        if ($branchId !== null) {
            $sql .= " AND EXISTS (SELECT 1 FROM member_branches mb WHERE mb.member_id = m.member_id AND mb.tenant_id = m.tenant_id AND mb.branch_id = :branch_id AND mb.status = 'active')";
        }
        $sql .= " HAVING DATEDIFF(:ref_date, last_activity_date) >= :days_inactive
                  ORDER BY last_activity_date ASC, m.last_name ASC";

        $this->db->queryStrict($sql);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $this->db->bindStrict(':ref_date', $refDate);
        $this->db->bindStrict(':days_inactive', $daysInactive, PDO::PARAM_INT);
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        return $this->db->resultSetStrict();
    }

    public function hasMemberAttendedEvent(string $memberId, string $eventId, string $tenantId): bool
    {
        $this->db->queryStrict("SELECT id FROM attendance WHERE member_id = :member_id AND event_id = :event_id AND tenant_id = :tenant_id AND status IN ('present', 'late') LIMIT 1");
        $this->db->bindStrict(':member_id', $memberId);
        $this->db->bindStrict(':event_id', $eventId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        if ($this->db->singleStrict()) {
            return true;
        }

        $this->db->queryStrict("SELECT id FROM event_registrations WHERE member_id = :member_id AND event_id = :event_id AND tenant_id = :tenant_id AND status = 'checked_in' LIMIT 1");
        $this->db->bindStrict(':member_id', $memberId);
        $this->db->bindStrict(':event_id', $eventId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return (bool) $this->db->singleStrict();
    }

    public function recoverStuckFollowUpExecutions(int $leaseTimeoutSeconds = 900): int
    {
        if ($this->db === null) {
            return 0;
        }
        $sql = "UPDATE follow_up_executions 
                SET status = 'scheduled', failure_reason = 'Recovered from stuck processing lease' 
                WHERE status = 'processing' 
                  AND started_at IS NOT NULL
                  AND started_at < DATE_SUB(NOW(), INTERVAL :timeout SECOND)";
        $this->db->queryStrict($sql);
        $this->db->bindStrict(':timeout', $leaseTimeoutSeconds, PDO::PARAM_INT);
        $this->db->executeStrict();
        return $this->db->rowCountStrict();
    }

    public function claimFollowUpExecution(string $executionId, string $tenantId): bool
    {
        $this->db->queryStrict("UPDATE follow_up_executions SET status = 'processing', started_at = NOW() WHERE execution_id = :execution_id AND tenant_id = :tenant_id AND status = 'scheduled'");
        $this->db->bindStrict(':execution_id', $executionId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $this->db->executeStrict();
        return $this->db->rowCountStrict() > 0;
    }

    public function getDueFollowUpExecutions(?string $tenantId = null, int $limit = 50, ?string $dueBefore = null): array
    {
        $due = $dueBefore ?: date('Y-m-d H:i:s');
        $sql = "SELECT e.* FROM follow_up_executions e 
                JOIN follow_up_campaigns c ON c.campaign_id = e.campaign_id AND c.tenant_id = e.tenant_id
                WHERE e.status = 'scheduled'
                  AND c.status = 'active'
                  AND (e.scheduled_at IS NULL OR e.scheduled_at <= :due_before)";
        if ($tenantId !== null) {
            $sql .= " AND e.tenant_id = :tenant_id";
        }
        $sql .= " ORDER BY e.scheduled_at ASC, e.id ASC LIMIT :limit";

        $this->db->queryStrict($sql);
        $this->db->bindStrict(':due_before', $due);
        if ($tenantId !== null) {
            $this->db->bindStrict(':tenant_id', $tenantId);
        }
        $this->db->bindStrict(':limit', $limit, PDO::PARAM_INT);
        return $this->db->resultSetStrict();
    }

    public function recordFollowUpExecutionRetry(string $executionId, string $tenantId, int $retryCount, string $failureReason, int $retryDelaySeconds = 300): bool
    {
        if ($retryCount > 3) {
            return $this->updateFollowUpExecution($executionId, $tenantId, 'failed', null, $failureReason);
        }

        $this->db->queryStrict("UPDATE follow_up_executions 
                                SET status = 'scheduled', 
                                    retry_count = :retry_count, 
                                    scheduled_at = DATE_ADD(NOW(), INTERVAL :delay SECOND),
                                    failure_reason = :failure_reason 
                                WHERE execution_id = :execution_id AND tenant_id = :tenant_id");
        $this->db->bindStrict(':retry_count', $retryCount, PDO::PARAM_INT);
        $this->db->bindStrict(':delay', $retryDelaySeconds, PDO::PARAM_INT);
        $this->db->bindStrict(':failure_reason', $failureReason);
        $this->db->bindStrict(':execution_id', $executionId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->executeStrict();
    }

    public function getSmsMessageByProviderMessageId(string $providerMessageId, ?string $tenantId = null)
    {
        $sql = "SELECT * FROM sms_messages WHERE provider_message_id = :provider_message_id";
        if ($tenantId !== null) {
            $sql .= " AND tenant_id = :tenant_id";
        }
        $sql .= " ORDER BY id DESC LIMIT 1";

        $this->db->queryStrict($sql);
        $this->db->bindStrict(':provider_message_id', $providerMessageId);
        if ($tenantId !== null) {
            $this->db->bindStrict(':tenant_id', $tenantId);
        }
        return $this->db->singleStrict();
    }

    public function updateSmsMessageDeliveryStatus(string $smsMessageId, string $tenantId, string $status, ?string $timestamp = null, ?string $errorMessage = null): bool
    {
        $time = $timestamp ? date('Y-m-d H:i:s', strtotime($timestamp)) : date('Y-m-d H:i:s');
        $hasDeliveredAt = $this->tableHasColumnStrict('sms_messages', 'delivered_at');

        if ($status === 'delivered') {
            if ($hasDeliveredAt) {
                $sql = "UPDATE sms_messages SET status = 'delivered', delivered_at = :delivered_at WHERE sms_message_id = :sms_message_id AND tenant_id = :tenant_id";
                $this->db->queryStrict($sql);
                $this->db->bindStrict(':delivered_at', $time);
            } else {
                $sql = "UPDATE sms_messages SET status = 'delivered' WHERE sms_message_id = :sms_message_id AND tenant_id = :tenant_id";
                $this->db->queryStrict($sql);
            }
        } elseif ($status === 'failed') {
            $sql = "UPDATE sms_messages SET status = 'failed', error_message = COALESCE(:error_message, error_message), failed_at = :failed_at WHERE sms_message_id = :sms_message_id AND tenant_id = :tenant_id";
            $this->db->queryStrict($sql);
            $this->db->bindStrict(':error_message', $errorMessage);
            $this->db->bindStrict(':failed_at', $time);
        } elseif ($status === 'sent') {
            $sql = "UPDATE sms_messages SET status = 'sent', sent_at = :sent_at WHERE sms_message_id = :sms_message_id AND tenant_id = :tenant_id";
            $this->db->queryStrict($sql);
            $this->db->bindStrict(':sent_at', $time);
        } else {
            return true;
        }

        $this->db->bindStrict(':sms_message_id', $smsMessageId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->executeStrict();
    }

    public function updateExecutionDeliveryStatus(string $smsMessageId, string $tenantId, string $status, ?string $timestamp = null, ?string $failureReason = null): bool
    {
        $time = $timestamp ? date('Y-m-d H:i:s', strtotime($timestamp)) : date('Y-m-d H:i:s');
        $hasDeliveredAt = $this->tableHasColumnStrict('follow_up_executions', 'delivered_at');

        if ($status === 'delivered') {
            if ($hasDeliveredAt) {
                $sql = "UPDATE follow_up_executions SET status = 'delivered', delivered_at = :delivered_at, completed_at = COALESCE(completed_at, :completed_at) WHERE sms_message_id = :sms_message_id AND tenant_id = :tenant_id";
                $this->db->queryStrict($sql);
                $this->db->bindStrict(':delivered_at', $time);
                $this->db->bindStrict(':completed_at', $time);
            } else {
                $sql = "UPDATE follow_up_executions SET status = 'delivered', completed_at = COALESCE(completed_at, :completed_at) WHERE sms_message_id = :sms_message_id AND tenant_id = :tenant_id";
                $this->db->queryStrict($sql);
                $this->db->bindStrict(':completed_at', $time);
            }
        } elseif ($status === 'failed') {
            $sql = "UPDATE follow_up_executions SET status = 'failed', failure_reason = COALESCE(:failure_reason, failure_reason), completed_at = :completed_at WHERE sms_message_id = :sms_message_id AND tenant_id = :tenant_id AND status = 'sent'";
            $this->db->queryStrict($sql);
            $this->db->bindStrict(':failure_reason', $failureReason);
            $this->db->bindStrict(':completed_at', $time);
        } else {
            return true;
        }

        $this->db->bindStrict(':sms_message_id', $smsMessageId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->executeStrict();
    }

    public function getSmsDeliveryEvent(string $eventId)
    {
        if (!$this->tableHasColumnStrict('sms_delivery_events', 'event_id')) {
            return null;
        }
        $this->db->queryStrict("SELECT * FROM sms_delivery_events WHERE event_id = :event_id LIMIT 1");
        $this->db->bindStrict(':event_id', $eventId);
        return $this->db->singleStrict();
    }

    public function recordSmsDeliveryEvent(array $eventData): bool
    {
        if (!$this->tableHasColumnStrict('sms_delivery_events', 'event_id')) {
            return true;
        }
        $sql = "INSERT INTO sms_delivery_events (event_id, tenant_id, sms_message_id, provider, provider_message_id, event_type, normalized_status, raw_payload, created_at) VALUES (:event_id, :tenant_id, :sms_message_id, :provider, :provider_message_id, :event_type, :normalized_status, :raw_payload, NOW()) ON DUPLICATE KEY UPDATE normalized_status = VALUES(normalized_status)";
        $this->db->queryStrict($sql);
        $this->db->bindStrict(':event_id', $eventData['event_id']);
        $this->db->bindStrict(':tenant_id', $eventData['tenant_id']);
        $this->db->bindStrict(':sms_message_id', $eventData['sms_message_id']);
        $this->db->bindStrict(':provider', $eventData['provider'] ?? 'httpsms');
        $this->db->bindStrict(':provider_message_id', $eventData['provider_message_id']);
        $this->db->bindStrict(':event_type', $eventData['event_type'] ?? 'delivery_receipt');
        $this->db->bindStrict(':normalized_status', $eventData['normalized_status']);
        $rawPayload = is_array($eventData['raw_payload'] ?? null) ? json_encode($eventData['raw_payload']) : ($eventData['raw_payload'] ?? null);
        $this->db->bindStrict(':raw_payload', $rawPayload);
        return $this->db->executeStrict();
    }

    public function getFollowUpCampaignAnalytics(string $campaignId, string $tenantId): array
    {
        $sql = "SELECT 
                    COUNT(*) as total_executions,
                    SUM(CASE WHEN status = 'scheduled' THEN 1 ELSE 0 END) as scheduled_count,
                    SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) as processing_count,
                    SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) as sent_count,
                    SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) as delivered_count,
                    SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed_count,
                    SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_count,
                    SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) as skipped_count,
                    COALESCE(SUM(retry_count), 0) as total_retries
                FROM follow_up_executions
                WHERE campaign_id = :campaign_id AND tenant_id = :tenant_id";
        $this->db->queryStrict($sql);
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $row = $this->db->singleStrict();

        $total = (int) ($row->total_executions ?? 0);
        $scheduled = (int) ($row->scheduled_count ?? 0);
        $processing = (int) ($row->processing_count ?? 0);
        $sent = (int) ($row->sent_count ?? 0);
        $delivered = (int) ($row->delivered_count ?? 0);
        $failed = (int) ($row->failed_count ?? 0);
        $cancelled = (int) ($row->cancelled_count ?? 0);
        $skipped = (int) ($row->skipped_count ?? 0);
        $retries = (int) ($row->total_retries ?? 0);

        // Eligible delivery attempts = delivered + failed + sent (attempted by provider)
        $eligibleAttempts = $delivered + $failed + $sent;
        $deliveryRate = $eligibleAttempts > 0 ? round(($delivered / $eligibleAttempts) * 100, 2) : 0.0;
        $failureRate = $eligibleAttempts > 0 ? round(($failed / $eligibleAttempts) * 100, 2) : 0.0;

        return [
            'campaign_id' => $campaignId,
            'tenant_id' => $tenantId,
            'total_executions' => $total,
            'scheduled' => $scheduled,
            'processing' => $processing,
            'sent' => $sent,
            'delivered' => $delivered,
            'failed' => $failed,
            'cancelled' => $cancelled,
            'skipped' => $skipped,
            'retry_count' => $retries,
            'eligible_delivery_attempts' => $eligibleAttempts,
            'delivery_rate' => $deliveryRate,
            'failure_rate' => $failureRate,
            'delivery_rate_percent' => $deliveryRate . '%',
            'failure_rate_percent' => $failureRate . '%',
        ];
    }

    public function getMemberFollowUpHistory(string $memberId, string $tenantId, ?string $branchId = null, int $limit = 50): array
    {
        $sql = "SELECT e.execution_id, e.campaign_id, e.step_id, e.status, e.scheduled_at, e.started_at, e.delivered_at, e.retry_count, e.failure_reason, e.created_at,
                       c.name AS campaign_name, c.trigger_type, c.status AS campaign_status,
                       s.step_order, s.message_template,
                       sms.provider_message_id, sms.status AS sms_status, sms.sent_at AS sms_sent_at, sms.delivered_at AS sms_delivered_at
                FROM follow_up_executions e
                INNER JOIN follow_up_campaigns c ON c.campaign_id = e.campaign_id AND c.tenant_id = e.tenant_id
                LEFT JOIN follow_up_steps s ON s.step_id = e.step_id
                LEFT JOIN sms_messages sms ON sms.sms_message_id = e.sms_message_id AND sms.tenant_id = e.tenant_id
                WHERE e.member_id = :member_id AND e.tenant_id = :tenant_id";
        if ($branchId !== null) {
            $sql .= " AND (e.branch_id = :branch_id OR e.branch_id IS NULL)";
        }
        $sql .= " ORDER BY e.created_at DESC LIMIT :limit";

        $this->db->queryStrict($sql);
        $this->db->bindStrict(':member_id', $memberId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        if ($branchId !== null) {
            $this->db->bindStrict(':branch_id', $branchId);
        }
        $this->db->bindStrict(':limit', $limit, PDO::PARAM_INT);
        return $this->db->resultSetStrict();
    }

    public function deleteFollowUpCampaign(string $campaignId, string $tenantId): bool
    {
        // Audit protection: Check if campaign has any historical executions
        $this->db->queryStrict("SELECT COUNT(*) as cnt FROM follow_up_executions WHERE campaign_id = :campaign_id AND tenant_id = :tenant_id");
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $row = $this->db->singleStrict();
        if (!empty($row->cnt) && (int) $row->cnt > 0) {
            return false;
        }

        // Delete associated steps
        $this->db->queryStrict("DELETE FROM follow_up_steps WHERE campaign_id = :campaign_id AND tenant_id = :tenant_id");
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $this->db->executeStrict();

        // Delete associated audience definition
        $this->db->queryStrict("DELETE FROM follow_up_audiences WHERE campaign_id = :campaign_id AND tenant_id = :tenant_id");
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        $this->db->executeStrict();

        // Delete campaign
        $this->db->queryStrict("DELETE FROM follow_up_campaigns WHERE campaign_id = :campaign_id AND tenant_id = :tenant_id");
        $this->db->bindStrict(':campaign_id', $campaignId);
        $this->db->bindStrict(':tenant_id', $tenantId);
        return $this->db->executeStrict();
    }

    public function syncFollowUpSteps(string $campaignId, string $tenantId, array $steps): bool
    {
        // Safe steps update: Preserve existing steps that have executions; delete or update others
        $existingSteps = $this->getFollowUpSteps($campaignId, $tenantId);
        $existingMap = [];
        foreach ($existingSteps as $es) {
            $existingMap[$es->step_order] = $es;
        }

        $order = 1;
        foreach ($steps as $step) {
            $stepOrder = $order++;
            $delayAmount = max(0, (int) ($step['delay_amount'] ?? 0));
            $delayUnit = $step['delay_unit'] ?? 'minutes';
            $template = $step['message_template'] ?? '';
            $isActive = !array_key_exists('is_active', $step) || filter_var($step['is_active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;

            if (isset($existingMap[$stepOrder])) {
                $stepId = $existingMap[$stepOrder]->step_id;
                $this->db->queryStrict("UPDATE follow_up_steps SET delay_amount = :delay_amount, delay_unit = :delay_unit, message_template = :message_template, is_active = :is_active WHERE step_id = :step_id AND tenant_id = :tenant_id");
                $this->db->bindStrict(':delay_amount', $delayAmount);
                $this->db->bindStrict(':delay_unit', $delayUnit);
                $this->db->bindStrict(':message_template', $template);
                $this->db->bindStrict(':is_active', $isActive);
                $this->db->bindStrict(':step_id', $stepId);
                $this->db->bindStrict(':tenant_id', $tenantId);
                $this->db->executeStrict();
                unset($existingMap[$stepOrder]);
            } else {
                $stepId = $step['step_id'] ?? $this->publicId();
                $this->db->queryStrict("INSERT INTO follow_up_steps (step_id, campaign_id, tenant_id, step_order, delay_amount, delay_unit, message_template, is_active, created_at) VALUES (:step_id, :campaign_id, :tenant_id, :step_order, :delay_amount, :delay_unit, :message_template, :is_active, NOW())");
                $this->db->bindStrict(':step_id', $stepId);
                $this->db->bindStrict(':campaign_id', $campaignId);
                $this->db->bindStrict(':tenant_id', $tenantId);
                $this->db->bindStrict(':step_order', $stepOrder);
                $this->db->bindStrict(':delay_amount', $delayAmount);
                $this->db->bindStrict(':delay_unit', $delayUnit);
                $this->db->bindStrict(':message_template', $template);
                $this->db->bindStrict(':is_active', $isActive);
                $this->db->executeStrict();
            }
        }

        // For any remaining steps that were removed: check if they have executions
        foreach ($existingMap as $remStep) {
            $this->db->queryStrict("SELECT COUNT(*) as cnt FROM follow_up_executions WHERE step_id = :step_id AND tenant_id = :tenant_id");
            $this->db->bindStrict(':step_id', $remStep->step_id);
            $this->db->bindStrict(':tenant_id', $tenantId);
            $row = $this->db->singleStrict();
            if (!empty($row->cnt) && (int) $row->cnt > 0) {
                // Keep historical record intact, mark inactive
                $this->db->queryStrict("UPDATE follow_up_steps SET is_active = 0 WHERE step_id = :step_id AND tenant_id = :tenant_id");
                $this->db->bindStrict(':step_id', $remStep->step_id);
                $this->db->bindStrict(':tenant_id', $tenantId);
                $this->db->executeStrict();
            } else {
                $this->db->queryStrict("DELETE FROM follow_up_steps WHERE step_id = :step_id AND tenant_id = :tenant_id");
                $this->db->bindStrict(':step_id', $remStep->step_id);
                $this->db->bindStrict(':tenant_id', $tenantId);
                $this->db->executeStrict();
            }
        }

        return true;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PHASE 3 — Operational Intelligence
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * GET /intelligence/attendance
     * Returns tenant-level attendance KPIs: sessions in last 30/90 days,
     * present/absent/excused tallies, per-session trend, top and bottom members.
     */
    public function getAttendanceIntelligence(string $tenantId): array
    {
        // Totals for the last 30 days
        $this->db->query("
            SELECT
                COUNT(DISTINCT s.session_id)                              AS sessions_30d,
                SUM(CASE WHEN r.status = 'present' THEN 1 ELSE 0 END)   AS present_30d,
                SUM(CASE WHEN r.status = 'absent'  THEN 1 ELSE 0 END)   AS absent_30d,
                SUM(CASE WHEN r.status = 'excused' THEN 1 ELSE 0 END)   AS excused_30d,
                COUNT(r.id)                                               AS total_records_30d
            FROM attendance_sessions s
            LEFT JOIN attendance_records r
                   ON r.session_id = s.session_id AND r.tenant_id = s.tenant_id
            WHERE s.tenant_id = :tid
              AND s.session_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        ");
        $this->db->bind(':tid', $tenantId);
        $t30 = $this->db->single();

        // Weekly trend (last 8 weeks, one row per week)
        $this->db->query("
            SELECT
                YEARWEEK(s.session_date, 1)                              AS week_key,
                MIN(s.session_date)                                      AS week_start,
                COUNT(DISTINCT s.session_id)                             AS sessions,
                SUM(CASE WHEN r.status = 'present' THEN 1 ELSE 0 END)  AS present_count,
                COUNT(r.id)                                              AS total_count
            FROM attendance_sessions s
            LEFT JOIN attendance_records r
                   ON r.session_id = s.session_id AND r.tenant_id = s.tenant_id
            WHERE s.tenant_id = :tid
              AND s.session_date >= DATE_SUB(CURDATE(), INTERVAL 8 WEEK)
            GROUP BY YEARWEEK(s.session_date, 1)
            ORDER BY week_key ASC
        ");
        $this->db->bind(':tid', $tenantId);
        $weeklyTrend = $this->db->resultSet();

        // Top 5 most consistent members (highest present ratio in last 90 days)
        $this->db->query("
            SELECT
                m.member_id,
                m.first_name,
                m.last_name,
                COUNT(r.id)                                              AS total_sessions,
                SUM(CASE WHEN r.status = 'present' THEN 1 ELSE 0 END)  AS present_count,
                SUM(CASE WHEN r.status = 'absent'  THEN 1 ELSE 0 END)  AS absent_count
            FROM members m
            INNER JOIN attendance_records r ON r.member_id = m.member_id AND r.tenant_id = m.tenant_id
            INNER JOIN attendance_sessions s ON r.session_id = s.session_id AND s.tenant_id = m.tenant_id
            WHERE m.tenant_id = :tid
              AND s.session_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
            GROUP BY m.member_id
            HAVING total_sessions >= 2
            ORDER BY (present_count / total_sessions) DESC, present_count DESC
            LIMIT 5
        ");
        $this->db->bind(':tid', $tenantId);
        $topMembers = $this->db->resultSet();

        // Bottom 5 (lowest present ratio – likely at-risk)
        $this->db->query("
            SELECT
                m.member_id,
                m.first_name,
                m.last_name,
                COUNT(r.id)                                              AS total_sessions,
                SUM(CASE WHEN r.status = 'present' THEN 1 ELSE 0 END)  AS present_count,
                SUM(CASE WHEN r.status = 'absent'  THEN 1 ELSE 0 END)  AS absent_count
            FROM members m
            INNER JOIN attendance_records r ON r.member_id = m.member_id AND r.tenant_id = m.tenant_id
            INNER JOIN attendance_sessions s ON r.session_id = s.session_id AND s.tenant_id = m.tenant_id
            WHERE m.tenant_id = :tid
              AND s.session_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
            GROUP BY m.member_id
            HAVING total_sessions >= 2
            ORDER BY (present_count / total_sessions) ASC, absent_count DESC
            LIMIT 5
        ");
        $this->db->bind(':tid', $tenantId);
        $atRiskMembers = $this->db->resultSet();

        $total30  = intval($t30->total_records_30d ?? 0);
        $present30 = intval($t30->present_30d ?? 0);
        $rate30    = $total30 > 0 ? round(($present30 / $total30) * 100, 1) : 0;

        return [
            'last_30_days' => [
                'sessions'       => intval($t30->sessions_30d ?? 0),
                'present'        => $present30,
                'absent'         => intval($t30->absent_30d ?? 0),
                'excused'        => intval($t30->excused_30d ?? 0),
                'attendance_rate'=> $rate30,
            ],
            'weekly_trend'    => $weeklyTrend,
            'top_members'     => $topMembers,
            'at_risk_members' => $atRiskMembers,
        ];
    }

    /**
     * GET /intelligence/engagement
     * Computes member engagement scores and surfaces inactivity alerts.
     * Score = weighted avg of attendance consistency + event RSVPs.
     */
    public function getMemberEngagementReport(string $tenantId, int $limit = 50): array
    {
        // Aggregate per-member: attendance rate + event rsvp count in last 90 days
        $this->db->query("
            SELECT
                m.member_id,
                m.first_name,
                m.last_name,
                m.email,
                m.phone,
                m.status,
                m.created_at,
                COUNT(DISTINCT ar.id)                                             AS attendance_records,
                SUM(CASE WHEN ar.status = 'present' THEN 1 ELSE 0 END)           AS present_count,
                COUNT(DISTINCT er.id)                                             AS event_rsvps,
                MAX(s.session_date)                                               AS last_attendance_date
            FROM members m
            LEFT JOIN attendance_records ar ON ar.member_id = m.member_id AND ar.tenant_id = m.tenant_id
            LEFT JOIN attendance_sessions s  ON ar.session_id = s.session_id AND s.tenant_id = m.tenant_id
                                            AND s.session_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
            LEFT JOIN event_rsvps er         ON er.member_id = m.member_id AND er.tenant_id = m.tenant_id
                                            AND er.created_at >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)
            WHERE m.tenant_id = :tid AND m.status = 'active'
            GROUP BY m.member_id
            ORDER BY present_count DESC, event_rsvps DESC
            LIMIT :lim
        ");
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':lim', $limit, \PDO::PARAM_INT);
        $rows = $this->db->resultSet();

        // Compute engagement score 0-100 per member
        $members = [];
        foreach ($rows as $row) {
            $total = intval($row->attendance_records ?? 0);
            $present = intval($row->present_count ?? 0);
            $rsvps = intval($row->event_rsvps ?? 0);
            $attendanceScore = $total > 0 ? (int) round(($present / $total) * 70) : 0;
            $eventScore = min(30, $rsvps * 5);
            $engagementScore = (int) ($attendanceScore + $eventScore);

            $lastDate = $row->last_attendance_date ?? null;
            $daysSinceActive = $lastDate
                ? (int) round((time() - strtotime($lastDate)) / 86400)
                : null;

            $members[] = [
                'member_id'          => $row->member_id,
                'first_name'         => $row->first_name,
                'last_name'          => $row->last_name,
                'email'              => $row->email,
                'phone'              => $row->phone,
                'attendance_rate'    => $total > 0 ? round(($present / $total) * 100, 1) : 0,
                'event_rsvps'        => $rsvps,
                'engagement_score'   => $engagementScore,
                'last_active'        => $lastDate,
                'days_since_active'  => $daysSinceActive,
                'status_label'       => $engagementScore >= 70 ? 'Highly Engaged'
                                      : ($engagementScore >= 40 ? 'Moderately Engaged'
                                      : ($engagementScore >= 10 ? 'Low Engagement' : 'Inactive')),
            ];
        }

        // Inactivity alerts: active members with no attendance in last 30 days
        $this->db->query("
            SELECT
                m.member_id,
                m.first_name,
                m.last_name,
                m.email,
                m.phone,
                MAX(s.session_date) AS last_seen
            FROM members m
            LEFT JOIN attendance_records ar ON ar.member_id = m.member_id AND ar.tenant_id = m.tenant_id AND ar.status = 'present'
            LEFT JOIN attendance_sessions s  ON ar.session_id = s.session_id AND s.tenant_id = m.tenant_id
            WHERE m.tenant_id = :tid AND m.status = 'active'
            GROUP BY m.member_id
            HAVING last_seen IS NULL OR last_seen < DATE_SUB(CURDATE(), INTERVAL 30 DAY)
            ORDER BY last_seen ASC
            LIMIT 20
        ");
        $this->db->bind(':tid', $tenantId);
        $inactiveAlerts = $this->db->resultSet();

        // Score distribution
        $high = $moderate = $low = $inactive = 0;
        foreach ($members as $m) {
            $s = $m['engagement_score'];
            if ($s >= 70) $high++;
            elseif ($s >= 40) $moderate++;
            elseif ($s >= 10) $low++;
            else $inactive++;
        }

        return [
            'members'             => $members,
            'inactivity_alerts'   => $inactiveAlerts,
            'distribution'        => [
                'highly_engaged'     => $high,
                'moderately_engaged' => $moderate,
                'low_engagement'     => $low,
                'inactive'           => $inactive,
            ],
        ];
    }

    /**
     * GET /intelligence/branches
     * Returns per-branch KPIs: member count, attendance rate, active events.
     */
    public function getBranchPerformanceMetrics(string $tenantId): array
    {
        $this->db->query("
            SELECT
                b.branch_id,
                b.name AS branch_name,
                b.status,
                COUNT(DISTINCT mb.member_id)                                     AS member_count,
                SUM(CASE WHEN ar.status = 'present' THEN 1 ELSE 0 END)          AS present_records,
                COUNT(ar.id)                                                     AS total_records
            FROM branches b
            LEFT JOIN member_branches mb ON mb.branch_id = b.branch_id AND mb.tenant_id = b.tenant_id
            LEFT JOIN attendance_records ar ON ar.member_id = mb.member_id AND ar.tenant_id = b.tenant_id
            LEFT JOIN attendance_sessions s  ON ar.session_id = s.session_id AND s.tenant_id = b.tenant_id
                                            AND s.session_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
            WHERE b.tenant_id = :tid
            GROUP BY b.branch_id
            ORDER BY member_count DESC
        ");
        $this->db->bind(':tid', $tenantId);
        $branches = $this->db->resultSet();

        $result = [];
        foreach ($branches as $b) {
            $total   = intval($b->total_records ?? 0);
            $present = intval($b->present_records ?? 0);
            $result[] = [
                'branch_id'       => $b->branch_id,
                'branch_name'     => $b->branch_name,
                'status'          => $b->status,
                'member_count'    => intval($b->member_count ?? 0),
                'attendance_rate' => $total > 0 ? round(($present / $total) * 100, 1) : 0,
            ];
        }

        return [
            'branches'      => $result,
            'total_branches'=> count($result),
        ];
    }

    /**
     * GET /reports/members
     * Returns member growth trends: new joins per month, status distribution,
     * top departments by membership, and churn indicators.
     */
    public function getMemberGrowthReport(string $tenantId, string $startDate, string $endDate): array
    {
        // New members per month in the range
        $this->db->query("
            SELECT
                DATE_FORMAT(created_at, '%Y-%m')  AS month,
                COUNT(*)                           AS new_members
            FROM members
            WHERE tenant_id = :tid
              AND created_at >= :start AND created_at <= :end
            GROUP BY DATE_FORMAT(created_at, '%Y-%m')
            ORDER BY month ASC
        ");
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':start', $startDate . ' 00:00:00');
        $this->db->bind(':end',   $endDate   . ' 23:59:59');
        $joinTrend = $this->db->resultSet();

        // Status distribution
        $this->db->query("
            SELECT status, COUNT(*) AS count
            FROM members
            WHERE tenant_id = :tid
            GROUP BY status
        ");
        $this->db->bind(':tid', $tenantId);
        $statusDist = $this->db->resultSet();

        // Aggregate totals
        $this->db->query("
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END)   AS active_count,
                SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) AS inactive_count
            FROM members
            WHERE tenant_id = :tid
        ");
        $this->db->bind(':tid', $tenantId);
        $totals = $this->db->single();

        // Top 5 departments by membership
        $this->db->query("
            SELECT d.name AS department_name, COUNT(md.id) AS member_count
            FROM departments d
            LEFT JOIN member_departments md ON md.department_id = d.department_id AND md.tenant_id = d.tenant_id
            WHERE d.tenant_id = :tid
            GROUP BY d.department_id
            ORDER BY member_count DESC
            LIMIT 5
        ");
        $this->db->bind(':tid', $tenantId);
        $topDepts = $this->db->resultSet();

        // New joins in the range
        $this->db->query("
            SELECT COUNT(*) AS new_in_range
            FROM members
            WHERE tenant_id = :tid
              AND created_at >= :start AND created_at <= :end
        ");
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':start', $startDate . ' 00:00:00');
        $this->db->bind(':end',   $endDate   . ' 23:59:59');
        $newInRange = intval($this->db->single()->new_in_range ?? 0);

        return [
            'total_members'   => intval($totals->total ?? 0),
            'active_members'  => intval($totals->active_count ?? 0),
            'inactive_members'=> intval($totals->inactive_count ?? 0),
            'new_in_range'    => $newInRange,
            'join_trend'      => $joinTrend,
            'status_distribution' => $statusDist,
            'top_departments' => $topDepts,
        ];
    }

    /**
     * Assigns a member to a department with a given role.
     */
    public function assignMemberToDepartment(string $memberId, string $tenantId, string $departmentId, string $role = 'member'): bool
    {
        if (!$this->getMemberById($memberId, $tenantId) || !$this->getDepartmentById($departmentId, $tenantId)) {
            return false;
        }

        $this->db->query("
            INSERT INTO member_departments (member_id, tenant_id, department_id, role, created_at)
            VALUES (:mid, :tid, :did, :role, NOW())
            ON DUPLICATE KEY UPDATE role = VALUES(role)
        ");
        $this->db->bind(':mid', $memberId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':did', $departmentId);
        $this->db->bind(':role', $role);
        return $this->db->execute();
    }

    /**
     * Removes a member from a department.
     */
    public function removeMemberFromDepartment(string $memberId, string $tenantId, string $departmentId): bool
    {
        $this->db->query("
            DELETE FROM member_departments
            WHERE member_id = :mid AND tenant_id = :tid AND department_id = :did
        ");
        $this->db->bind(':mid', $memberId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':did', $departmentId);
        return $this->db->execute();
    }

    /**
     * Returns all departments a member belongs to.
     */
    public function getMemberDepartments(string $memberId, string $tenantId): array
    {
        $this->db->query("
            SELECT d.department_id, d.name, d.description, md.role, md.created_at
            FROM member_departments md
            INNER JOIN departments d ON d.department_id = md.department_id AND d.tenant_id = md.tenant_id
            WHERE md.member_id = :mid AND md.tenant_id = :tid
            ORDER BY d.name ASC
        ");
        $this->db->bind(':mid', $memberId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    /**
     * Returns all members assigned to a department.
     */
    public function getMembersByDepartment(string $departmentId, string $tenantId): array
    {
        $this->db->query("
            SELECT m.*, md.role AS department_role, md.created_at AS joined_department_at
            FROM member_departments md
            INNER JOIN members m ON m.member_id = md.member_id AND m.tenant_id = md.tenant_id
            WHERE md.department_id = :did AND md.tenant_id = :tid
            ORDER BY m.last_name ASC, m.first_name ASC
        ");
        $this->db->bind(':did', $departmentId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    /**
     * Returns all active branches for a member.
     */
    public function getMemberBranches(string $memberId, string $tenantId): array
    {
        $this->db->query("
            SELECT b.branch_id, b.name AS branch_name, b.slug, b.status AS branch_status,
                   mb.status AS membership_status, mb.is_primary, mb.joined_at, mb.left_at
            FROM member_branches mb
            INNER JOIN branches b ON b.branch_id = mb.branch_id AND b.tenant_id = mb.tenant_id
            WHERE mb.member_id = :mid AND mb.tenant_id = :tid AND mb.status = 'active'
            ORDER BY mb.is_primary DESC, b.name ASC
        ");
        $this->db->bind(':mid', $memberId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet();
    }

    /**
     * Returns comprehensive member operational record:
     * personal profile + branches + departments + attendance stats + event participation + engagement + follow-up history.
     */
    public function getMemberProfileDetails(string $memberId, string $tenantId): ?object
    {
        $member = $this->getMemberById($memberId, $tenantId);
        if (!$member) {
            return null;
        }

        // Branches
        $branches = $this->getMemberBranches($memberId, $tenantId);
        $member->branches = $branches;
        $primaryBranch = null;
        foreach ($branches as $b) {
            if (!empty($b->is_primary)) {
                $primaryBranch = $b;
                break;
            }
        }
        if (!$primaryBranch && !empty($branches)) {
            $primaryBranch = $branches[0];
        }
        $member->branch_id = $primaryBranch->branch_id ?? null;
        $member->branch_name = $primaryBranch->branch_name ?? null;

        // Departments
        $departments = $this->getMemberDepartments($memberId, $tenantId);
        $member->departments = $departments;
        $firstDept = $departments[0] ?? null;
        $member->department_id = $firstDept->department_id ?? null;
        $member->department_name = $firstDept->name ?? null;

        // Attendance summary
        $this->db->query("
            SELECT
                COUNT(r.id)                                             AS total_sessions,
                SUM(CASE WHEN r.status = 'present' THEN 1 ELSE 0 END)  AS present_count,
                SUM(CASE WHEN r.status = 'absent'  THEN 1 ELSE 0 END)  AS absent_count,
                MAX(s.session_date)                                     AS last_attendance_date
            FROM attendance_records r
            INNER JOIN attendance_sessions s ON r.session_id = s.session_id AND s.tenant_id = r.tenant_id
            WHERE r.member_id = :mid AND r.tenant_id = :tid
        ");
        $this->db->bind(':mid', $memberId);
        $this->db->bind(':tid', $tenantId);
        $att = $this->db->single();

        $totSessions = intval($att->total_sessions ?? 0);
        $presCount   = intval($att->present_count ?? 0);
        $absCount    = intval($att->absent_count ?? 0);
        $attRate     = $totSessions > 0 ? round(($presCount / $totSessions) * 100, 1) : 0;

        $member->attendance_records = $totSessions;
        $member->present_count = $presCount;
        $member->absent_count = $absCount;
        $member->attendance_rate = $attRate;
        $member->last_attendance_date = $att->last_attendance_date ?? null;

        // Event RSVPs / participation
        $this->db->query("
            SELECT COUNT(id) AS event_count
            FROM event_registrations
            WHERE member_id = :mid AND tenant_id = :tid
        ");
        $this->db->bind(':mid', $memberId);
        $this->db->bind(':tid', $tenantId);
        $ev = $this->db->single();
        $member->event_rsvps = intval($ev->event_count ?? 0);

        // Engagement calculation
        $attScore = $totSessions > 0 ? (int) round(($presCount / $totSessions) * 70) : 0;
        $evScore  = min(30, $member->event_rsvps * 5);
        $engScore = (int) ($attScore + $evScore);
        $member->engagement_score = $engScore;
        $member->engagement_status = $engScore >= 70 ? 'Highly Engaged'
            : ($engScore >= 40 ? 'Moderately Engaged'
            : ($engScore >= 10 ? 'Low Engagement' : 'Inactive'));

        // Follow-up history
        $this->db->query("
            SELECT e.execution_id, e.status, e.step_id, e.scheduled_at, e.delivered_at, e.failure_reason,
                   c.name AS campaign_name, c.trigger_type, s.step_order
            FROM follow_up_executions e
            LEFT JOIN follow_up_campaigns c ON c.campaign_id = e.campaign_id AND c.tenant_id = e.tenant_id
            LEFT JOIN follow_up_steps s ON s.step_id = e.step_id AND s.tenant_id = e.tenant_id
            WHERE e.member_id = :mid AND e.tenant_id = :tid
            ORDER BY e.created_at DESC
            LIMIT 20
        ");
        $this->db->bind(':mid', $memberId);
        $this->db->bind(':tid', $tenantId);
        $member->follow_up_history = $this->db->resultSet();

        return $member;
    }


    // =========================================================================
    // REGIONAL HIERARCHY & SUPERVISOR METHODS
    // =========================================================================

    public function createRegion($tenantId, $data)
    {
        $regionId = $data['region_id'] ?? ('reg_' . bin2hex(random_bytes(10)));
        $this->db->query("
            INSERT INTO regions (region_id, tenant_id, name, code, description, status, created_at, updated_at)
            VALUES (:rid, :tid, :name, :code, :description, 'active', NOW(), NOW())
        ");
        $this->db->bind(':rid', $regionId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':name', trim($data['name']));
        $this->db->bind(':code', !empty($data['code']) ? strtoupper(trim($data['code'])) : null);
        $this->db->bind(':description', !empty($data['description']) ? trim($data['description']) : null);
        
        if ($this->db->execute()) {
            return $this->getRegionById($regionId, $tenantId);
        }
        return false;
    }

    public function getRegionsByTenant($tenantId, $includeArchived = false)
    {
        $statusWhere = $includeArchived ? '' : " AND r.status = 'active'";
        $this->db->query("
            SELECT r.*,
                   COUNT(DISTINCT b.branch_id) as branch_count,
                   COUNT(DISTINCT ur.user_id) as supervisor_count
            FROM regions r
            LEFT JOIN branches b ON b.region_id = r.region_id AND b.tenant_id = r.tenant_id AND b.status = 'active'
            LEFT JOIN user_regions ur ON ur.region_id = r.region_id AND ur.tenant_id = r.tenant_id AND ur.status = 'active'
            WHERE r.tenant_id = :tid{$statusWhere}
            GROUP BY r.id
            ORDER BY r.name ASC, r.id ASC
        ");
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet() ?: [];
    }

    public function getRegionById($regionId, $tenantId, $includeArchived = false)
    {
        $statusWhere = $includeArchived ? '' : " AND r.status = 'active'";
        $isNumeric = is_numeric($regionId);
        $idClause = $isNumeric ? "(r.region_id = :rid OR r.id = :rid_num)" : "r.region_id = :rid";
        $this->db->query("
            SELECT r.*,
                   COUNT(DISTINCT b.branch_id) as branch_count,
                   COUNT(DISTINCT ur.user_id) as supervisor_count
            FROM regions r
            LEFT JOIN branches b ON (b.region_id = r.region_id OR b.region_id = r.id) AND b.tenant_id = r.tenant_id AND b.status = 'active'
            LEFT JOIN user_regions ur ON (ur.region_id = r.region_id OR ur.region_id = r.id) AND ur.tenant_id = r.tenant_id AND ur.status = 'active'
            WHERE {$idClause} AND r.tenant_id = :tid{$statusWhere}
            GROUP BY r.id
            LIMIT 1
        ");
        $this->db->bind(':rid', (string)$regionId);
        if ($isNumeric) {
            $this->db->bind(':rid_num', (int)$regionId);
        }
        $this->db->bind(':tid', $tenantId);
        return $this->db->single();
    }

    public function getRegionByName($tenantId, $name)
    {
        $this->db->query("SELECT * FROM regions WHERE tenant_id = :tid AND name = :name LIMIT 1");
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':name', trim($name));
        return $this->db->single();
    }

    public function updateRegion($regionId, $tenantId, $data)
    {
        $this->db->query("
            UPDATE regions 
            SET name = :name, code = :code, description = :description, status = :status, updated_at = NOW()
            WHERE region_id = :rid AND tenant_id = :tid
        ");
        $this->db->bind(':rid', $regionId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':name', trim($data['name']));
        $this->db->bind(':code', !empty($data['code']) ? strtoupper(trim($data['code'])) : null);
        $this->db->bind(':description', !empty($data['description']) ? trim($data['description']) : null);
        $this->db->bind(':status', in_array($data['status'] ?? 'active', ['active', 'archived'], true) ? $data['status'] : 'active');
        return $this->db->execute();
    }

    public function archiveRegion($regionId, $tenantId)
    {
        // Safe archival policy: Detach branches from region without deleting them
        $this->db->query("UPDATE branches SET region_id = NULL, updated_at = NOW() WHERE region_id = :rid AND tenant_id = :tid");
        $this->db->bind(':rid', $regionId);
        $this->db->bind(':tid', $tenantId);
        $this->db->execute();

        // Archive region record
        $this->db->query("UPDATE regions SET status = 'archived', updated_at = NOW() WHERE region_id = :rid AND tenant_id = :tid");
        $this->db->bind(':rid', $regionId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->execute();
    }

    public function assignBranchToRegion($tenantId, $branchId, $regionId)
    {
        $canonicalRegionId = null;
        if ($regionId !== null && $regionId !== '' && $regionId !== 'unassigned') {
            $region = $this->getRegionById($regionId, $tenantId);
            if (!$region) {
                return false;
            }
            $canonicalRegionId = $region->region_id;
        }

        $branch = $this->getBranchById($branchId, $tenantId, true);
        if (!$branch) {
            return false;
        }

        $this->db->query("UPDATE branches SET region_id = :rid, updated_at = NOW() WHERE (branch_id = :bid OR id = :bid_num) AND tenant_id = :tid");
        $this->db->bind(':bid', $branch->branch_id);
        $this->db->bind(':bid_num', $branch->id);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':rid', $canonicalRegionId);
        return $this->db->execute();
    }

    public function getBranchesByRegion($regionId, $tenantId)
    {
        $this->db->query("SELECT * FROM branches WHERE region_id = :rid AND tenant_id = :tid AND status = 'active' ORDER BY name ASC");
        $this->db->bind(':rid', $regionId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet() ?: [];
    }

    public function getUnassignedBranches($tenantId)
    {
        $this->db->query("SELECT * FROM branches WHERE (region_id IS NULL OR region_id = '') AND tenant_id = :tid AND status = 'active' ORDER BY name ASC");
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet() ?: [];
    }

    public function findOrResolveUserInTenant($identifier, $tenantId)
    {
        $identifier = trim((string)$identifier);
        if ($identifier === '' || empty($tenantId)) {
            return null;
        }

        $isNumeric = is_numeric($identifier);

        // 1. Direct match in users table
        $idClause = $isNumeric ? "(user_id = :uid OR id = :uid_num OR email = :uemail)" : "(user_id = :uid OR email = :uemail)";
        $this->db->query("SELECT * FROM users WHERE {$idClause} AND tenant_id = :tid AND status = 'active' LIMIT 1");
        $this->db->bind(':uid', $identifier);
        if ($isNumeric) {
            $this->db->bind(':uid_num', (int)$identifier);
        }
        $this->db->bind(':uemail', $identifier);
        $this->db->bind(':tid', $tenantId);
        $user = $this->db->single();
        if ($user) {
            return $user;
        }

        // 2. Match in members table
        $mClause = $isNumeric ? "(member_id = :mid OR id = :mid_num OR email = :memail)" : "(member_id = :mid OR email = :memail)";
        $this->db->query("SELECT * FROM members WHERE {$mClause} AND tenant_id = :tid LIMIT 1");
        $this->db->bind(':mid', $identifier);
        if ($isNumeric) {
            $this->db->bind(':mid_num', (int)$identifier);
        }
        $this->db->bind(':memail', $identifier);
        $this->db->bind(':tid', $tenantId);
        $member = $this->db->single();

        if ($member) {
            if (!empty($member->user_id)) {
                $u = $this->getAuthenticatedUser($member->user_id, $tenantId);
                if ($u) {
                    return $u;
                }
            }

            if (!empty($member->email)) {
                $this->db->query("SELECT * FROM users WHERE email = :email AND tenant_id = :tid AND status = 'active' LIMIT 1");
                $this->db->bind(':email', $member->email);
                $this->db->bind(':tid', $tenantId);
                $existingUser = $this->db->single();
                if ($existingUser) {
                    $this->db->query("UPDATE members SET user_id = :uid WHERE id = :mid");
                    $this->db->bind(':uid', $existingUser->user_id);
                    $this->db->bind(':mid', $member->id);
                    $this->db->execute();
                    return $existingUser;
                }
            }

            // Provision login account
            $newUserPublicId = 'usr_' . bin2hex(random_bytes(10));
            $fullName = trim(($member->first_name ?? '') . ' ' . ($member->last_name ?? ''));
            if ($fullName === '') {
                $fullName = !empty($member->name) ? trim($member->name) : 'Regional Supervisor';
            }
            $email = !empty($member->email) ? trim($member->email) : ($newUserPublicId . '@gatherly.internal');
            $randomPass = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);

            $this->db->query("
                INSERT INTO users (user_id, tenant_id, email, password, role, name, status, created_at, updated_at)
                VALUES (:uid, :tid, :email, :pass, 'regional_supervisor', :name, 'active', NOW(), NOW())
            ");
            $this->db->bind(':uid', $newUserPublicId);
            $this->db->bind(':tid', $tenantId);
            $this->db->bind(':email', $email);
            $this->db->bind(':pass', $randomPass);
            $this->db->bind(':name', $fullName);
            if ($this->db->execute()) {
                $this->db->query("UPDATE members SET user_id = :uid WHERE id = :mid");
                $this->db->bind(':uid', $newUserPublicId);
                $this->db->bind(':mid', $member->id);
                $this->db->execute();

                return $this->getAuthenticatedUser($newUserPublicId, $tenantId);
            }
        }

        return null;
    }

    public function assignUserToRegion($userId, $tenantId, $regionId, $role = 'regional_supervisor')
    {
        if ($role !== 'regional_supervisor') {
            return false;
        }

        $user = $this->findOrResolveUserInTenant($userId, $tenantId);
        $region = $this->getRegionById($regionId, $tenantId);
        if (!$user || !$region) {
            return false;
        }

        $this->db->query("
            INSERT INTO user_regions (user_id, tenant_id, region_id, role, status, created_at, updated_at)
            VALUES (:uid, :tid, :rid, :role, 'active', NOW(), NOW())
            ON DUPLICATE KEY UPDATE status = 'active', role = VALUES(role), updated_at = NOW()
        ");
        $this->db->bind(':uid', $user->user_id);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':rid', $region->region_id);
        $this->db->bind(':role', $role);
        return $this->db->execute();
    }

    public function revokeUserFromRegion($userId, $tenantId, $regionId)
    {
        $user = $this->findOrResolveUserInTenant($userId, $tenantId);
        $region = $this->getRegionById($regionId, $tenantId, true);

        $targetUid = $user ? $user->user_id : $userId;
        $targetRid = $region ? $region->region_id : $regionId;

        $this->db->query("
            UPDATE user_regions 
            SET status = 'inactive', updated_at = NOW() 
            WHERE (user_id = :uid OR user_id = :raw_uid) 
              AND tenant_id = :tid 
              AND (region_id = :rid OR region_id = :raw_rid)
        ");
        $this->db->bind(':uid', $targetUid);
        $this->db->bind(':raw_uid', $userId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':rid', $targetRid);
        $this->db->bind(':raw_rid', $regionId);
        return $this->db->execute();
    }

    public function getRegionalSupervisors($regionId, $tenantId)
    {
        $region = $this->getRegionById($regionId, $tenantId, true);
        $canonicalRegionId = $region ? $region->region_id : $regionId;

        $this->db->query("
            SELECT u.user_id, u.name, u.email, u.role as user_role, ur.role as regional_role, ur.status, ur.created_at as assigned_at
            FROM user_regions ur
            INNER JOIN users u ON u.user_id = ur.user_id AND u.tenant_id = ur.tenant_id
            WHERE (ur.region_id = :rid OR ur.region_id = :raw_rid) AND ur.tenant_id = :tid AND ur.status = 'active'
            ORDER BY u.name ASC
        ");
        $this->db->bind(':rid', $canonicalRegionId);
        $this->db->bind(':raw_rid', $regionId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet() ?: [];
    }

    public function getUserAssignedRegions($userId, $tenantId)
    {
        $this->db->query("
            SELECT r.*, ur.role as regional_role
            FROM user_regions ur
            INNER JOIN regions r ON r.region_id = ur.region_id AND r.tenant_id = ur.tenant_id
            WHERE ur.user_id = :uid AND ur.tenant_id = :tid AND ur.status = 'active' AND r.status = 'active'
            ORDER BY r.name ASC
        ");
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        return $this->db->resultSet() ?: [];
    }

    public function userCanAccessRegion($userId, $tenantId, $role, $regionId)
    {
        $region = $this->getRegionById($regionId, $tenantId);
        if (!$region) {
            return false;
        }
        if (Authorization::canAccessAllTenantBranches($role)) {
            return true;
        }
        $this->db->query("
            SELECT id FROM user_regions
            WHERE user_id = :uid AND tenant_id = :tid AND region_id = :rid AND status = 'active'
            LIMIT 1
        ");
        $this->db->bind(':uid', $userId);
        $this->db->bind(':tid', $tenantId);
        $this->db->bind(':rid', $regionId);
        $hasAssignment = (bool)$this->db->single();
        return Authorization::canAccessRegion($role, $tenantId, $region->tenant_id, $hasAssignment);
    }

}
