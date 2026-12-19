<?php

class Billing extends Controller
{
    private $billingService;

    public function __construct()
    {
        parent::__construct();
        require_once APPROOT . '/services/BillingService.php';
        $this->billingService = new BillingService(null, $this->userModel);
    }

    /**
     * GET /api/billing/plans
     * Public or authenticated catalogue of available plans and pricing.
     */
    public function plans()
    {
        try {
            $plans = $this->billingService->getPlans();
            $trialDays = defined('SUBSCRIPTION_TRIAL_DAYS') ? (int)SUBSCRIPTION_TRIAL_DAYS : 30;
            $annualDiscount = defined('ANNUAL_DISCOUNT_PERCENT') ? (float)ANNUAL_DISCOUNT_PERCENT : 12.0;

            $defaultGateway = defined('PAYMENT_GATEWAY_DEFAULT') ? PAYMENT_GATEWAY_DEFAULT : 'bachs';
            $bachsEnv = defined('BACHS_ENV') ? BACHS_ENV : 'sandbox';

            ResponseHelper::success('Plans retrieved successfully', [
                'plans' => $plans,
                'currency' => 'NGN',
                'gateway' => $defaultGateway,
                'bachs_environment' => $bachsEnv,
                'trial_duration_days' => $trialDays,
                'annual_discount_percentage' => $annualDiscount,
                ]);
        } catch (Throwable $e) {
            error_log('Billing plans error: ' . $e->getMessage());
            ResponseHelper::error('Failed to retrieve plans', 500);
        }
    }

    /**
     * GET /api/billing/status
     * Returns current tenant subscription and trial status.
     */
    public function status()
    {
        $userData = $this->RouteProtecion(true);
        $this->authorizeAction('billing.view');

        try {
            $status = $this->billingService->getSubscriptionStatus($userData->tenant_id);
            ResponseHelper::success('Subscription status retrieved', $status);
        } catch (Throwable $e) {
            error_log('Billing status error: ' . $e->getMessage());
            ResponseHelper::error('Failed to retrieve subscription status', 500);
        }
    }

    /**
     * POST /api/billing/initialize-checkout
     * Initiates a payment session for a server-calculated amount.
     */
    public function initializeCheckout()
    {
        $userData = $this->RouteProtecion(true);
        $this->authorizeAction('billing.manage');
        $data = $this->getData();

        if (!is_array($data)) {
            ResponseHelper::error('A JSON object is required', 422);
        }

        $planKey = trim((string)($data['plan_key'] ?? 'starter'));
        $frequency = trim((string)($data['billing_frequency'] ?? 'monthly'));
        $branchId = trim((string)($data['branch_id'] ?? '')) ?: null;

        $payerEmail = $userData->email ?? '';
        if (!empty($data['email'])) {
            $payerEmail = trim((string)$data['email']);
        }

        $gateway = !empty($data['gateway']) ? trim((string)$data['gateway']) : null;

        try {
            $checkout = $this->billingService->initializeCheckout(
                $userData->tenant_id,
                $userData->user_id ?? $userData->id,
                $payerEmail,
                $planKey,
                $frequency,
                $branchId,
                $gateway
            );

            ResponseHelper::success('Checkout initialized successfully', $checkout, 201);
        } catch (InvalidArgumentException $e) {
            ResponseHelper::error($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            ResponseHelper::error($e->getMessage(), 409);
        } catch (Throwable $e) {
            error_log('Billing initialize checkout error: ' . $e->getMessage());
            ResponseHelper::error('Failed to initialize checkout', 500);
        }
    }

    /**
     * GET /api/billing/verify-payment/{ref}
     * Checks authoritative payment status for the authenticated tenant.
     */
    public function verifyPayment($ref = null)
    {
        $userData = $this->RouteProtecion(true);
        $this->authorizeAction('billing.view');

        if (!$ref) {
            ResponseHelper::error('Transaction reference is required', 400);
        }

        try {
            $status = $this->billingService->getPaymentStatus($ref, $userData->tenant_id);
            if (!$status) {
                ResponseHelper::error('Transaction not found', 404);
            }

            ResponseHelper::success('Payment status retrieved', $status);
        } catch (Throwable $e) {
            error_log('Billing verify payment error: ' . $e->getMessage());
            ResponseHelper::error('Failed to verify payment', 500);
        }
    }

    /**
     * POST /api/billing/cancel
     * Requests subscription cancellation at the end of the current billing cycle.
     */
    public function cancel()
    {
        $userData = $this->RouteProtecion(true);
        $this->authorizeAction('billing.manage');
        $data = $this->getData();

        $reason = is_array($data) && !empty($data['reason']) ? trim((string)$data['reason']) : null;

        try {
            $result = $this->billingService->cancelSubscription($userData->tenant_id, $reason);
            ResponseHelper::success('Subscription cancellation requested', $result);
        } catch (InvalidArgumentException $e) {
            ResponseHelper::error($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            ResponseHelper::error($e->getMessage(), 404);
        } catch (Throwable $e) {
            error_log('Billing cancel error: ' . $e->getMessage());
            ResponseHelper::error('Failed to cancel subscription', 500);
        }
    }

    /**
     * GET /api/billing/history
     * Retrieves tenant payment history.
     */
    public function history()
    {
        $userData = $this->RouteProtecion(true);
        $this->authorizeAction('billing.view');

        $limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 50;

        try {
            $history = $this->billingService->getPaymentHistory($userData->tenant_id, $limit);
            ResponseHelper::success('Payment history retrieved', $history);
        } catch (Throwable $e) {
            error_log('Billing history error: ' . $e->getMessage());
            ResponseHelper::error('Failed to retrieve payment history', 500);
        }
    }

    /**
     * GET /api/billing/network
     * Returns network billing dashboard data for coordinators and network admins.
     */
    public function network()
    {
        $userData = $this->RouteProtecion(true);
        $this->authorizeAction('billing.network.manage');

        try {
            $summary = $this->billingService->getNetworkBillingSummary($userData->tenant_id);
            ResponseHelper::success('Network billing summary retrieved', $summary);
        } catch (Throwable $e) {
            error_log('Billing network error: ' . $e->getMessage());
            ResponseHelper::error('Failed to retrieve network billing details', 500);
        }
    }

    /**
     * POST /api/billing/network-preview-transition
     * Preview consequences of switching between centralized and independent billing.
     */
    public function networkPreviewTransition()
    {
        $userData = $this->RouteProtecion(true);
        $this->authorizeAction('billing.network.manage');
        $data = $this->getData();

        $targetMode = trim((string)($data['target_mode'] ?? ''));
        if (!in_array($targetMode, ['centralized', 'independent'], true)) {
            ResponseHelper::error('Target mode must be either "centralized" or "independent"', 422);
        }

        try {
            $preview = $this->billingService->previewModeTransition($userData->tenant_id, $targetMode);
            ResponseHelper::success('Transition preview generated', $preview);
        } catch (Throwable $e) {
            error_log('Billing preview transition error: ' . $e->getMessage());
            ResponseHelper::error('Failed to preview billing transition', 500);
        }
    }

    /**
     * POST /api/billing/network-confirm-transition
     * Commit confirmed switch between centralized and independent billing.
     */
    public function networkConfirmTransition()
    {
        $userData = $this->RouteProtecion(true);
        $this->authorizeAction('billing.network.manage');
        $data = $this->getData();

        $targetMode = trim((string)($data['target_mode'] ?? ''));
        $confirmed = !empty($data['confirm']);
        $notes = trim((string)($data['notes'] ?? ''));

        if (!in_array($targetMode, ['centralized', 'independent'], true)) {
            ResponseHelper::error('Target mode must be either "centralized" or "independent"', 422);
        }

        if (!$confirmed) {
            ResponseHelper::error('Explicit confirmation is required to change network billing arrangements', 422);
        }

        try {
            $result = $this->billingService->confirmModeTransition(
                $userData->tenant_id,
                $userData->user_id ?? $userData->id,
                $targetMode,
                $notes
            );
            ResponseHelper::success($result['message'], $result);
        } catch (Throwable $e) {
            error_log('Billing confirm transition error: ' . $e->getMessage());
            ResponseHelper::error('Failed to update network billing arrangement', 500);
        }
    }

    /**
     * POST /api/billing/set-branch-billing-mode
     * Set one child organization's payer independently of the other network branches.
     */
    public function setBranchBillingMode()
    {
        $userData = $this->RouteProtecion(true);
        $this->authorizeAction('billing.network.manage');
        $data = $this->getData();
        $branchTenantId = trim((string)($data['branch_tenant_id'] ?? ''));
        $billingMode = trim((string)($data['billing_mode'] ?? ''));

        if ($branchTenantId === '' || !in_array($billingMode, ['parent', 'independent'], true)) {
            ResponseHelper::error('A branch tenant ID and billing mode (parent or independent) are required', 422);
        }

        try {
            $result = $this->billingService->setBranchBillingMode(
                $userData->tenant_id,
                $branchTenantId,
                $billingMode,
                $userData->user_id ?? $userData->id
            );
            ResponseHelper::success($result['message'], $result);
        } catch (InvalidArgumentException $e) {
            ResponseHelper::error($e->getMessage(), 422);
        } catch (RuntimeException $e) {
            ResponseHelper::error($e->getMessage(), 409);
        } catch (Throwable $e) {
            error_log('Branch billing mode update error: ' . $e->getMessage());
            ResponseHelper::error('Failed to update branch billing responsibility', 500);
        }
    }

    /**
     * POST /api/billing/invite-branch-administrator
     * Invite an administrator directly into the child tenant so that the
     * branch can later become a standalone organization without transferring
     * a parent-network user's account.
     */
    public function inviteBranchAdministrator()
    {
        $userData = $this->RouteProtecion(true);
        $this->authorizeAction('billing.network.manage');
        $data = $this->getData();

        $branchTenantId = trim((string)($data['branch_tenant_id'] ?? ''));
        $email = Authorization::normalizeEmail($data['email'] ?? '');
        $firstName = trim((string)($data['first_name'] ?? ''));

        if ($branchTenantId === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            ResponseHelper::error('A branch organization ID and valid administrator email are required', 422);
        }
        if ($branchTenantId === $userData->tenant_id) {
            ResponseHelper::error('The parent organization cannot be invited as its own branch administrator', 422);
        }

        $db = $this->userModel->db ?? null;
        if (!$db) {
            ResponseHelper::error('Invitation service is unavailable', 500);
        }

        try {
            $db->query("SELECT tenant_id, parent_tenant_id, name, status FROM tenants WHERE tenant_id = :tenant_id LIMIT 1");
            $db->bind(':tenant_id', $branchTenantId);
            $branch = $db->single();
            if (!$branch || (string)$branch->parent_tenant_id !== (string)$userData->tenant_id) {
                ResponseHelper::error('The selected organization is not an attached branch of this Enterprise parent', 404);
            }
            if (!in_array((string)$branch->status, ['active', 'trial'], true)) {
                ResponseHelper::error('Only an active branch organization can receive an administrator invitation', 409);
            }

            $db->query("SELECT os.plan_key FROM organization_subscriptions os
                        INNER JOIN tenants parent_tenant ON parent_tenant.tenant_id = os.tenant_id
                        WHERE os.tenant_id = :tenant_id AND parent_tenant.parent_tenant_id IS NULL
                        LIMIT 1");
            $db->bind(':tenant_id', $userData->tenant_id);
            $parentSubscription = $db->single();
            if (!$parentSubscription || (string)$parentSubscription->plan_key !== 'network') {
                ResponseHelper::error('Administrator invitations for standalone conversion require an Enterprise parent', 409);
            }

            $db->query("SELECT user_id, name, email FROM users
                        WHERE tenant_id = :tenant_id AND status = 'active'
                          AND user_id IS NOT NULL AND user_id <> ''
                          AND role IN ('super_admin', 'pastor', 'fellowship_admin', 'president')
                        ORDER BY id ASC LIMIT 1");
            $db->bind(':tenant_id', $branchTenantId);
            $existingAdmin = $db->single();
            if ($existingAdmin) {
                ResponseHelper::error('This branch already has an active administrator. You can proceed with conversion.', 409);
            }

            $token = method_exists($this->userModel, 'generateToken')
                ? $this->userModel->generateToken()
                : bin2hex(random_bytes(32));
            if (!$this->userModel->createInvitation($branchTenantId, $email, 'fellowship_admin', $token, null)) {
                ResponseHelper::error('Could not create the administrator invitation', 500);
            }

            $frontendUrl = rtrim(FRONTEND_URL ?: ($_SERVER['HTTP_ORIGIN'] ?? 'http://localhost:5173'), '/');
            $inviteLink = $frontendUrl . '/accept-invitation?token=' . rawurlencode($token);
            $templatePath = APPROOT . '/controllers/emails/invite_email.php';
            $emailSent = false;
            if (is_file($templatePath)) {
                $message = file_get_contents($templatePath);
                $replacements = [
                    'FIRST_NAME' => htmlspecialchars($firstName !== '' ? $firstName : explode('@', $email)[0], ENT_QUOTES, 'UTF-8'),
                    'ORGANIZATION_NAME' => htmlspecialchars((string)$branch->name, ENT_QUOTES, 'UTF-8'),
                    'ROLE_NAME' => 'Organization Administrator',
                    'INVITE_LINK' => htmlspecialchars($inviteLink, ENT_QUOTES, 'UTF-8'),
                    'EMAIL' => htmlspecialchars($email, ENT_QUOTES, 'UTF-8'),
                ];
                foreach ($replacements as $key => $value) {
                    $message = str_replace('{' . $key . '}', $value, $message);
                }
                try {
                    $emailSent = $this->sendHtmlEmailWithAttachment(
                        $email,
                        'Invitation to administer ' . (string)$branch->name . ' on Gatherly',
                        $message
                    ) === true;
                } catch (Throwable $mailError) {
                    error_log('Branch administrator invitation delivery failed: ' . $mailError->getMessage());
                }
            }

            $response = [
                'branch_tenant_id' => $branchTenantId,
                'email' => $email,
                'role' => 'fellowship_admin',
                'invitation_created' => true,
                'email_sent' => $emailSent,
                'expires_at' => date('Y-m-d H:i:s', strtotime('+' . max(1, (int)INVITE_EXPIRY_DAYS) . ' days')),
            ];
            if (APP_ENV === 'local' || APP_ENV === 'testing') {
                $response['invitation_token'] = $token;
                $response['invitation_link'] = $inviteLink;
            }

            $message = $emailSent
                ? 'Branch administrator invitation sent'
                : 'Invitation created; email delivery is not configured or failed';
            $response['message'] = $message;
            ResponseHelper::success($message, $response, 201);
        } catch (Throwable $e) {
            error_log('Branch administrator invitation error: ' . $e->getMessage());
            ResponseHelper::error('Could not invite the branch administrator', 500);
        }
    }

    /**
     * POST /api/billing/detach-branch
     * Convert a child branch tenant into an independent organization.
     */
    public function detachBranch()
    {
        $userData = $this->RouteProtecion(true);
        $this->authorizeAction('billing.network.manage');
        $data = $this->getData();

        $branchTenantId = trim((string)($data['branch_tenant_id'] ?? ''));
        $standalonePlanKey = trim((string)($data['standalone_plan_key'] ?? 'starter'));
        $confirmed = !empty($data['confirm']);
        $notes = trim((string)($data['notes'] ?? ''));

        if ($branchTenantId === '') {
            ResponseHelper::error('Branch organization ID is required', 422);
        }
        if (!$confirmed) {
            ResponseHelper::error('Explicit confirmation is required to convert this branch into a standalone organization', 422);
        }

        try {
            $result = $this->billingService->detachBranchAsOrganization(
                $userData->tenant_id,
                $branchTenantId,
                $userData->user_id ?? $userData->id,
                $standalonePlanKey,
                $notes
            );
            ResponseHelper::success($result['message'], $result);
        } catch (InvalidArgumentException $e) {
            ResponseHelper::error($e->getMessage(), 422);
        } catch (PDOException $e) {
            error_log('Branch-to-organization database error: ' . $e->getMessage());
            ResponseHelper::error('Could not convert this branch into a standalone organization', 500);
        } catch (RuntimeException $e) {
            ResponseHelper::error($e->getMessage(), 409);
        } catch (Throwable $e) {
            error_log('Branch-to-organization conversion error: ' . $e->getMessage());
            ResponseHelper::error('Could not convert this branch into a standalone organization', 500);
        }
    }

    public function entitlements()
    {
        $userData = $this->RouteProtecion(true);
        $this->authorizeAction('billing.view');
        require_once APPROOT . '/services/EntitlementService.php';
        $entitlementService = new EntitlementService($this->userModel->db ?? null, $this->billingService);
        try {
            $entitlements = $entitlementService->getEntitlements($userData->tenant_id);
            ResponseHelper::success('Entitlements retrieved successfully', $entitlements);
        } catch (Exception $e) {
            ResponseHelper::error($e->getMessage(), 500);
        }
    }

    public function setEnterpriseEntitlement()
    {
        // Check whether caller is authenticated via dedicated platform credentials or legacy token
        $token = $this->bearer();
        $claims = $token ? $this->myJsonID($token, $this->serverKey) : null;
        $actorId = 'unknown';
        $actorRole = 'platform_admin';

        if ($claims && isset($claims->aud) && $claims->aud === 'gatherly:platform') {
            $platformUser = $this->requirePlatformPermission('platform.entitlements.manage');
            $actorId = $platformUser->platform_user_id;
            $actorRole = $platformUser->role;
        } else {
            $userData = $this->RouteProtecion(true);
            $this->authorizeAction('entitlements.enterprise.manage');
            $actorId = $userData->user_id ?? $userData->id;
            $actorRole = $userData->role;
        }
        $data = $this->getData();

        $tenantId = trim((string)($data['tenant_id'] ?? ''));
        $branchLimit = (int)($data['custom_additional_branch_limit'] ?? 0);
        $memberLimit = !empty($data['custom_member_limit']) ? (int)$data['custom_member_limit'] : null;
        $notes = trim((string)($data['notes'] ?? 'Approved enterprise agreement'));

        if ($tenantId === '' || $branchLimit < 1) {
            ResponseHelper::error('Tenant ID and valid branch allowance (>= 1) are required', 422);
        }

        require_once APPROOT . '/services/EntitlementService.php';
        $entitlementService = new EntitlementService($this->userModel->db ?? null, $this->billingService);

        $approverId = $actorId;
        $success = $entitlementService->setCustomEnterpriseEntitlement($tenantId, $branchLimit, $approverId, $notes, $memberLimit);
        if (!$success) {
            ResponseHelper::error('Failed to set enterprise entitlement', 500);
        }

        // Record mandatory platform audit event
        $audit = $this->getAuditService();
        if ($audit) {
            try {
                $audit->logEvent(
                    $actorId,
                    $actorRole,
                    'platform.entitlements.update',
                    'custom_enterprise_entitlement',
                    $tenantId,
                    $tenantId,
                    'success',
                    [
                        'custom_additional_branch_limit' => $branchLimit,
                        'custom_member_limit' => $memberLimit,
                        'notes' => $notes,
                    ]
                );
            } catch (Throwable $e) {
                error_log('Platform audit logging failed during entitlement grant: ' . $e->getMessage());
            }
        }

        ResponseHelper::success('Enterprise entitlement granted successfully', $entitlementService->getEntitlements($tenantId));
    }
}
