<?php

class Auth extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * POST /api/auth/register
     * Register a new organization/tenant and primary administrator.
     */
    public function register()
    {
        $data = $this->getData();
        if (!is_array($data)) {
            ResponseHelper::error('A valid JSON object is required', 400);
        }

        $email = Authorization::normalizeEmail($data['email'] ?? '');
        $password = (string) ($data['password'] ?? '');
        $organizationName = trim((string) ($data['organization_name'] ?? ''));
        
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '' || $organizationName === '') {
            ResponseHelper::error('A valid email, password, and organization name are required', 422);
        }
        if (strlen($password) < 12) {
            ResponseHelper::error('Password must be at least 12 characters', 422);
        }

        if ($this->userModel->findUserByEmail($email)) {
            $this->respondToRegistrationRequest();
        }

        $registerData = [
            'user_id' => $this->generateUniqueId(),
            'tenant_id' => $this->generateUniqueId(),
            'email' => $email,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'organization_name' => $organizationName,
            'role' => 'super_admin'
        ];

        $registered = $this->userModel->registerTenantAdmin($registerData);
        if ($registered) {
            $this->respondToRegistrationRequest();
        } else {
            ResponseHelper::error('Registration failed', 500);
        }
    }

    private function respondToRegistrationRequest()
    {
        ResponseHelper::success(
            'If registration can be completed, sign in with those details.',
            ['next_step' => 'login'],
            202
        );
    }

    /**
     * POST /api/auth/login
     * Authenticate users and return a JWT token.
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
            ResponseHelper::error('A valid email and password are required', 422);
        }

        $matchingUsers = [];
        foreach ($this->userModel->getUsersByEmail($email) as $candidate) {
            if (password_verify($password, $candidate->password)) {
                if (
                    ($candidate->status ?? null) === 'active'
                    && !Authorization::isPlatformRole($candidate->role ?? null)
                ) {
                    $matchingUsers[] = $candidate;
                }
            }
        }

        if (count($matchingUsers) > 1) {
            ResponseHelper::error('Invalid credentials', 401);
        }

        if (count($matchingUsers) === 1) {
            $user = $matchingUsers[0];
            $tenant = $this->userModel->getTenantById($user->tenant_id);
            if (!$tenant || (isset($tenant->status) && $tenant->status === 'suspended')) {
                ResponseHelper::error('Invalid credentials', 401);
            }
            $roleService = $this->getRolePermissionService();
            $availableAssignments = $roleService->getUserAssignments(
                (string) $user->tenant_id,
                (string) ($user->user_id ?? $user->id)
            );
            if (!$availableAssignments) {
                ResponseHelper::error('No active organization role is assigned to this account. Contact your church Super Admin.', 403);
            }
            $defaultAssignment = null;
            foreach ($availableAssignments as $candidateAssignment) {
                if ($candidateAssignment->role_key === 'super_admin' && $candidateAssignment->scope_type === 'tenant') {
                    $defaultAssignment = $candidateAssignment;
                    break;
                }
            }
            $defaultAssignment = $defaultAssignment ?: $availableAssignments[0];

            $token = $this->createSessionToken('tenant', [
                'user_id' => $user->user_id ?? $user->id,
                'tenant_id' => $user->tenant_id,
                'email' => $user->email,
                'role' => $defaultAssignment->role_key,
            ], 2 * 60 * 60, (int) $defaultAssignment->assignment_id);

            require_once APPROOT . '/services/BillingService.php';
            $billingService = new BillingService($this->userModel->db ?? null, $this->userModel);
            $subStatus = $billingService->getSubscriptionStatus($user->tenant_id);

            ResponseHelper::success('Login successful', [
                'access_token' => $token,
                'user' => [
                    'id' => $user->id,
                    'user_id' => $user->user_id ?? $user->id,
                    'name' => $user->name ?? null,
                    'email' => $user->email,
                    'tenant_id' => $user->tenant_id,
                    'role' => $user->role
                ],
                'tenant' => $tenant,
                'organization' => $tenant,
                'role' => $defaultAssignment->role_key,
                'roles' => $availableAssignments,
                'active_assignment' => $defaultAssignment,
                'permissions' => $defaultAssignment->permissions,
                'requires_role_selection' => count($availableAssignments) > 1,
                'subscription' => $subStatus
            ]);
        } else {
            ResponseHelper::error('Invalid credentials', 401);
        }
    }

    /**
     * GET /api/auth/me
     * Retrieve the profile and organization details for the currently logged-in user.
     */
    public function me()
    {
        $userData = $this->RouteProtecion(true);
        
        // Fetch additional organization details if needed
        $tenant = $this->userModel->getTenantById($userData->tenant_id);
        if (isset($userData->password)) {
            unset($userData->password);
        }
        $context = $this->getAuthenticatedContext();
        $activeAssignment = $context['assignment'];
        $availableAssignments = $this->getRolePermissionService()->getUserAssignments(
            (string) $userData->tenant_id,
            (string) ($userData->user_id ?? $userData->id)
        );
        $role = $activeAssignment->role_key ?? null;

        require_once APPROOT . '/services/BillingService.php';
        $billingService = new BillingService($this->userModel->db ?? null, $this->userModel);
        $subStatus = $userData->tenant_id ? $billingService->getSubscriptionStatus($userData->tenant_id) : null;

        ResponseHelper::success('Profile retrieved', [
            'user' => $userData,
            'organization' => $tenant,
            'tenant' => $tenant,
            'role' => $role,
            'roles' => $availableAssignments,
            'active_assignment' => $activeAssignment,
            'permissions' => $activeAssignment->permissions ?? [],
            'subscription' => $subStatus
        ]);
    }

    /**
     * POST /api/auth/switch-role
     * Switch the active tenant role for this authenticated session.
     */
    public function switchRole()
    {
        $user = $this->getAuthenticatedUser();
        $context = $this->getAuthenticatedContext();
        $data = $this->getData();
        $assignmentId = filter_var($data['assignment_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$assignmentId || $assignmentId < 1) {
            ResponseHelper::error('A valid assignment_id is required', 422);
        }

        $assignment = $this->getRolePermissionService()->setActiveAssignment(
            (string) $context['claims']->sid,
            (string) $context['tenant_id'],
            (string) $context['user_id'],
            (int) $assignmentId
        );
        if (!$assignment) {
            ResponseHelper::error('That role assignment is unavailable or outside your organization', 403);
        }

        ResponseHelper::success('Active role switched successfully', [
            'user_id' => $context['user_id'],
            'active_assignment' => $assignment,
            'role' => $assignment->role_key,
            'permissions' => $assignment->permissions,
            'dashboard_key' => $assignment->dashboard_key,
            'scope' => [
                'type' => $assignment->scope_type,
                'id' => $assignment->scope_id
            ]
        ]);
    }

    /**
     * GET /api/auth/verify-invite/:token
     */
    public function verifyInvite($token = null)
    {
        if (!$token) {
            ResponseHelper::error('Invite token required', 400);
            return;
        }

        $invite = $this->userModel->getInviteByToken($token);
        if (!$invite) {
            ResponseHelper::error('This invitation link is invalid.', 404);
            return;
        }

        if ($invite->status === 'accepted') {
            ResponseHelper::error('This invitation has already been accepted. Please login instead.', 409);
            return;
        }

        if ($invite->status === 'expired' || strtotime($invite->expires_at) < time()) {
            ResponseHelper::error('This invitation link has expired. Please ask your fellowship admin to resend it.', 410);
            return;
        }

        if ($invite->status !== 'pending') {
            ResponseHelper::error('This invitation is no longer active.', 400);
            return;
        }

        ResponseHelper::success('Invite valid', $invite);
    }

    /**
     * POST /api/auth/accept-invite
     */
    public function acceptInvite()
    {
        $data = $this->getData();
        
        if (!is_array($data) || empty($data['token']) || empty($data['password'])) {
            ResponseHelper::error('Token and password are required', 400);
        }
        if (strlen((string) $data['password']) < 12) {
            ResponseHelper::error('Password must be at least 12 characters', 422);
            return;
        }

        // Get invite details before processing to know the email and tenant
        $invite = $this->userModel->getInviteByToken($data['token']);
        if (!$invite) {
            ResponseHelper::error('This invitation link is invalid.', 404);
            return;
        }

        if ($invite->status === 'accepted') {
            ResponseHelper::error('This invitation has already been accepted. Please login instead.', 409);
            return;
        }

        if ($invite->status === 'expired' || strtotime($invite->expires_at) < time()) {
            ResponseHelper::error('This invitation link has expired. Please ask your fellowship admin to resend it.', 410);
            return;
        }

        $email = $invite->email;
        $tenantId = $invite->tenant_id;

        $result = $this->userModel->processInvite($data['token'], password_hash($data['password'], PASSWORD_DEFAULT));
        if ($result) {
            // Retrieve newly created user details
            $matchingUsers = $this->userModel->getUsersByEmail($email, $tenantId);
            $user = count($matchingUsers) === 1 ? $matchingUsers[0] : null;
            if (!$user) {
                ResponseHelper::error('User created but failed to retrieve user data', 500);
            }

            // Retrieve tenant/organization details
            $tenant = $this->userModel->getTenantById($tenantId);

            // Resolve the role assignment created from the accepted invitation.
            $roleService = $this->getRolePermissionService();
            $availableAssignments = $roleService->getUserAssignments(
                (string) $user->tenant_id,
                (string) ($user->user_id ?? $user->id)
            );
            $activeAssignment = null;
            foreach ($availableAssignments as $candidateAssignment) {
                if (
                    $candidateAssignment->role_key === $invite->role
                    && $candidateAssignment->scope_type === ($invite->scope_type ?? (!empty($invite->branch_id) ? 'branch' : 'tenant'))
                    && (string) $candidateAssignment->scope_id === (string) ($invite->scope_id ?? ($invite->branch_id ?? ''))
                ) {
                    $activeAssignment = $candidateAssignment;
                    break;
                }
            }
            if (!$activeAssignment) {
                ResponseHelper::error('Invitation was accepted but its role assignment could not be activated', 500);
            }

            // Generate a session bound to the newly accepted role assignment.
            $token = $this->createSessionToken('tenant', [
                'user_id' => $user->user_id ?? $user->id,
                'tenant_id' => $user->tenant_id,
                'email' => $user->email,
                'role' => $activeAssignment->role_key,
            ], 2 * 60 * 60, (int) $activeAssignment->assignment_id);

            ResponseHelper::success('Invite accepted successfully', [
                'access_token' => $token,
                'token' => $token,
                'user' => [
                    'id' => $user->id,
                    'user_id' => $user->user_id ?? $user->id,
                    'email' => $user->email,
                    'tenant_id' => $user->tenant_id,
                    'role' => $user->role
                ],
                'tenant' => $tenant,
                'role' => $user->role,
                'roles' => [$user->role]
            ]);
        } else {
            ResponseHelper::error('Failed to accept invite', 500);
        }
    }

    /**
     * POST /api/auth/platform-login
     * Alias route delegating to Platform::login()
     */
    public function platformLogin()
    {
        require_once APPROOT . '/controllers/Platform.php';
        $platform = new Platform();
        $platform->login();
    }

    /**
     * POST /api/auth/logout
     * Revoke the current bearer token server-side.
     */
    public function logout()
    {
        $this->getAuthenticatedUser();
        $context = $this->getAuthenticatedContext();
        if (!$this->revokeAuthenticatedSession('tenant', $context['claims'], [
            'user_id' => $context['user_id'],
            'tenant_id' => $context['tenant_id'],
        ])) {
            ResponseHelper::error('Unable to revoke the current session', 500);
        }

        ResponseHelper::success('Logged out successfully', ['revoked' => true]);
    }

    /**
     * GET /api/auth/platform-me
     * Alias route delegating to Platform::me()
     */
    public function platformMe()
    {
        require_once APPROOT . '/controllers/Platform.php';
        $platform = new Platform();
        $platform->me();
    }
}
