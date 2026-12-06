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
            $token = $this->createSessionToken('tenant', [
                'user_id' => $user->user_id ?? $user->id,
                'tenant_id' => $user->tenant_id,
                'email' => $user->email,
                'role' => $user->role,
            ], 2 * 60 * 60);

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
                'role' => $user->role,
                'roles' => [$user->role],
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
        $userData = $this->RouteProtecion();
        
        // Fetch additional organization details if needed
        $tenant = $this->userModel->getTenantById($userData->tenant_id);
        if (isset($userData->password)) {
            unset($userData->password);
        }
        $role = $userData->role ?? null;

        require_once APPROOT . '/services/BillingService.php';
        $billingService = new BillingService($this->userModel->db ?? null, $this->userModel);
        $subStatus = $userData->tenant_id ? $billingService->getSubscriptionStatus($userData->tenant_id) : null;

        ResponseHelper::success('Profile retrieved', [
            'user' => $userData,
            'organization' => $tenant,
            'tenant' => $tenant,
            'role' => $role,
            'roles' => $role ? [$role] : [],
            'subscription' => $subStatus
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

            // Generate JWT
            $token = $this->createSessionToken('tenant', [
                'user_id' => $user->user_id ?? $user->id,
                'tenant_id' => $user->tenant_id,
                'email' => $user->email,
                'role' => $user->role,
            ], 2 * 60 * 60);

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
