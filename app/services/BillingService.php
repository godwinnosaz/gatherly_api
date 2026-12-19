<?php

require_once __DIR__ . '/BachsGateway.php';
class BillingService
{
    private $db;
    private $userModel;
    private $bachsGateway;

    public function __construct($db = null, $userModel = null, ?BachsGateway $bachsGateway = null)
    {
        $this->db = $db ?: new Database();
        $this->userModel = $userModel;
        $this->bachsGateway = $bachsGateway ?: new BachsGateway();
    }

    public function setBachsGateway(BachsGateway $gateway): void
    {
        $this->bachsGateway = $gateway;
    }

    public function getBachsGateway(): BachsGateway
    {
        return $this->bachsGateway;
    }

    /**
     * Get all active subscription plans.
     */
    public function getPlans()
    {
        $this->db->query("SELECT * FROM subscription_plans WHERE is_active = 1 AND is_available_for_checkout = 1 ORDER BY monthly_price ASC");
        $plans = $this->db->resultSet();

        if (empty($plans)) {
            return $this->getHardcodedFallbackPlans();
        }

        $formatted = [];
        foreach ($plans as $plan) {
            $formatted[] = $this->formatPlan($plan);
        }
        return $formatted;
    }

    /**
     * Get a single plan by key.
     */
    public function getPlan($planKey)
    {
        $key = strtolower(trim((string)$planKey));
        $keysToTry = [$key];
        if ($key === 'network') {
            $keysToTry[] = 'network_essential';
        } elseif ($key === 'network_essential') {
            $keysToTry[] = 'network';
        }

        foreach ($keysToTry as $k) {
            $this->db->query("SELECT * FROM subscription_plans WHERE plan_key = :key LIMIT 1");
            $this->db->bind(':key', $k);
            $plan = $this->db->single();
            if ($plan) {
                return $this->formatPlan($plan);
            }
        }

        $fallbacks = $this->getHardcodedFallbackPlans();
        foreach ($fallbacks as $fallback) {
            if (in_array($fallback['plan_key'], $keysToTry, true)) {
                return $fallback;
            }
        }
        return null;
    }

    /**
     * Calculate payable amount server-side with documented rounding rules.
     */
    public function calculatePayableAmount($planKey, $frequency = 'monthly')
    {
        $plan = $this->getPlan($planKey);
        if (!$plan || empty($plan['is_active']) || empty($plan['is_available_for_checkout'])) {
            throw new InvalidArgumentException("This subscription plan is unavailable for new checkout: {$planKey}");
        }

        $frequency = strtolower(trim((string)$frequency));
        if (!in_array($frequency, ['monthly', 'annual'], true)) {
            $frequency = 'monthly';
        }

        $monthlyPrice = (float)$plan['monthly_price'];
        $discountPercent = defined('ANNUAL_DISCOUNT_PERCENT') ? (float)ANNUAL_DISCOUNT_PERCENT : 12.0;

        if ($frequency === 'annual') {
            $grossAnnual = $monthlyPrice * 12;
            if (!empty($plan['annual_price']) && (float)$plan['annual_price'] > 0) {
                $payableAmount = (float)$plan['annual_price'];
            } else {
                // Authoritative annual discount formula: round(monthly_price * 12 * 0.88)
                $discountMultiplier = (100 - $discountPercent) / 100;
                $payableAmount = (float)round($grossAnnual * $discountMultiplier);
            }
            $savings = (float)($grossAnnual - $payableAmount);
            $monthlyEquivalent = (float)round($payableAmount / 12, 2);
        } else {
            $payableAmount = $monthlyPrice;
            $savings = 0.00;
            $monthlyEquivalent = $monthlyPrice;
        }

        return [
            'plan_key' => $plan['plan_key'],
            'plan_name' => $plan['name'],
            'frequency' => $frequency,
            'amount' => $payableAmount,
            'currency' => 'NGN',
            'monthly_equivalent' => $monthlyEquivalent,
            'annual_savings' => $savings,
            'discount_percentage' => $frequency === 'annual' ? $discountPercent : 0,
            'member_limit' => $plan['member_limit'],
            'branch_limit' => $plan['branch_limit']
        ];
    }

    /**
     * Initialize a single 30-day trial for an organization upon registration.
     * Guaranteed to be idempotent: if a subscription already exists for this tenant,
     * the existing record is returned without modifying any dates or resetting the trial.
     *
     * @param string $tenantId
     * @param string|null $startedAt Explicit registration timestamp
     * @return array The authoritative subscription record
     */
    public function initializeTenantTrial(string $tenantId, ?string $startedAt = null): array
    {
        $tenantId = trim($tenantId);
        if ($tenantId === '') {
            throw new InvalidArgumentException('Tenant ID is required to initialize trial');
        }

        // Check for existing subscription first
        $this->db->query("SELECT * FROM organization_subscriptions WHERE tenant_id = :tenant_id LIMIT 1");
        $this->db->bind(':tenant_id', $tenantId);
        $existing = $this->db->single();
        if ($existing) {
            return (array)$existing;
        }

        // Look up tenant registration timestamp if not explicitly supplied
        if (!$startedAt) {
            $this->db->query("SELECT created_at FROM tenants WHERE tenant_id = :tenant_id LIMIT 1");
            $this->db->bind(':tenant_id', $tenantId);
            $tenantRow = $this->db->single();
            if ($tenantRow && !empty($tenantRow->created_at)) {
                $startedAt = $tenantRow->created_at;
            }
        }

        $trialDays = defined('SUBSCRIPTION_TRIAL_DAYS') ? (int)SUBSCRIPTION_TRIAL_DAYS : 30;
        $subId = 'sub_' . bin2hex(random_bytes(12));
        $startStr = $startedAt ? date('Y-m-d H:i:s', strtotime($startedAt)) : date('Y-m-d H:i:s');
        $endStr = date('Y-m-d H:i:s', strtotime("+{$trialDays} days", strtotime($startStr)));
        $nowTs = time();
        $isPast = (strtotime($endStr) <= $nowTs);
        $initialStatus = $isPast ? 'expired' : 'trial';

        try {
            $this->db->beginTransaction();

            $this->db->query("
                INSERT INTO organization_subscriptions (
                    subscription_id, tenant_id, plan_key, status, billing_frequency, currency,
                    gateway, trial_granted, trial_started_at, trial_ends_at, current_period_starts_at, current_period_ends_at,
                    network_billing_mode, cancel_at_period_end, created_at, updated_at
                ) VALUES (
                    :sub_id, :tenant_id, 'starter', :status, 'monthly', 'NGN',
                    'bachs', 1, :trial_start, :trial_end, :period_start, :period_end,
                    'none', 0, :created_at, :updated_at
                )
                ON DUPLICATE KEY UPDATE id = id
            ");
            $this->db->bind(':status', $initialStatus);
            $this->db->bind(':sub_id', $subId);
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':trial_start', $startStr);
            $this->db->bind(':trial_end', $endStr);
            $this->db->bind(':period_start', $startStr);
            $this->db->bind(':period_end', $endStr);
            $this->db->bind(':created_at', $startStr);
            $this->db->bind(':updated_at', $startStr);
            $this->db->execute();

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log("Trial initialization notice for tenant {$tenantId}: " . $e->getMessage());
        }

        $this->db->query("SELECT * FROM organization_subscriptions WHERE tenant_id = :tenant_id LIMIT 1");
        $this->db->bind(':tenant_id', $tenantId);
        $saved = $this->db->single();
        $arr = (array)($saved ?: []);
        $arr['is_trial'] = ($arr['status'] ?? '') === 'trial';
        return $arr;
    }

    /**
     * Retrieve the organization's authoritative subscription, trial, and entitlement status.
     * Guarantees that a new organization receives exactly one 30-day trial without resetting.
     */
    public function getSubscriptionStatus($tenantId, bool $includeEntitlements = true)
    {
        $tenantId = trim((string)$tenantId);
        if ($tenantId === '') {
            throw new InvalidArgumentException('Tenant ID is required');
        }

        // Check if this tenant is a branch covered by a centralized network subscription
        $coverage = $this->getBranchCoverageStatus($tenantId);

        $this->db->query("SELECT * FROM organization_subscriptions WHERE tenant_id = :tenant_id LIMIT 1");
        $this->db->bind(':tenant_id', $tenantId);
        $subscription = $this->db->single();

        // If subscription record is missing, recover strictly using original tenant registration timestamp
        if (!$subscription) {
            $this->db->query("SELECT created_at FROM tenants WHERE tenant_id = :tenant_id LIMIT 1");
            $this->db->bind(':tenant_id', $tenantId);
            $tenantRow = $this->db->single();
            if ($tenantRow && !empty($tenantRow->created_at)) {
                $this->initializeTenantTrial($tenantId, $tenantRow->created_at);
                $this->db->query("SELECT * FROM organization_subscriptions WHERE tenant_id = :tenant_id LIMIT 1");
                $this->db->bind(':tenant_id', $tenantId);
                $subscription = $this->db->single();
            }
        }

        // Unrecoverable missing or corrupted subscription record defaults to safe restricted expired state
        if (!$subscription) {
            $defaultPlan = $this->getPlan('starter');
            return [
                'subscription_id' => '',
                'tenant_id' => $tenantId,
                'plan_id' => 'starter',
                'plan_key' => 'starter',
                'plan_name' => $defaultPlan['name'] ?? 'Starter',
                'status' => 'expired',
                'raw_status' => 'expired',
                'billing_frequency' => 'monthly',
                'currency' => 'NGN',
                'gateway' => 'bachs',
                'trial_ends_at' => null,
                'current_period_end' => null,
                'days_remaining' => 0,
                'hours_remaining' => 0,
                'is_trial' => false,
                'is_active' => false,
                'is_expired' => true,
                'is_final_warning' => false,
                'cancel_at_period_end' => false,
                'entitlements' => [
                    'tenant_id' => $tenantId,
                    'plan_key' => 'starter',
                    'plan_name' => $defaultPlan['name'] ?? 'Starter',
                    'category' => 'individual',
                    'subscription_status' => 'expired',
                    'is_covered_by_network' => false,
                    'is_network_parent' => false,
                    'is_custom_enterprise' => false,
                    'additional_branches' => ['current' => 0, 'limit' => 0, 'included_limit' => 0, 'custom_limit' => null, 'remaining' => 0, 'can_create' => false, 'is_over_limit' => false],
                    'members' => ['current' => 0, 'limit' => null, 'included_limit' => null, 'custom_limit' => null, 'remaining' => null, 'can_add' => false],
                    'email_automated_limit' => null,
                    'email_automated_current' => 0,
                    'bulk_email_enabled' => true
                ],
                'trial' => [
                    'granted' => false,
                    'is_active' => false,
                    'is_final_warning' => false,
                    'started_at' => null,
                    'ends_at' => null,
                    'days_remaining' => 0,
                    'hours_remaining' => 0
                ]
            ];
        }

        // Calculate trial and active status authoritatively
        $subStatus = $this->val($subscription, 'status', 'trial');
        $trialEndsAt = $this->val($subscription, 'trial_ends_at');
        $periodEndsAt = $this->val($subscription, 'current_period_ends_at');
        $nowTs = time();
        $trialEndTs = !empty($trialEndsAt) ? strtotime($trialEndsAt) : 0;
        $periodEndTs = !empty($periodEndsAt) ? strtotime($periodEndsAt) : 0;

        $isTrialActive = ($subStatus === 'trial' && $trialEndTs > $nowTs);
        $trialSecondsRemaining = $isTrialActive ? max(0, $trialEndTs - $nowTs) : 0;
        $remainingTrialDays = $isTrialActive ? (int)ceil($trialSecondsRemaining / 86400) : 0;
        $remainingTrialHours = $isTrialActive ? (int)ceil($trialSecondsRemaining / 3600) : 0;

        $isPeriodActive = ($subStatus === 'active' && $periodEndTs > $nowTs);
        $isCancelAtPeriodEnd = (bool)$this->val($subscription, 'cancel_at_period_end', 0);
        $isExpired = false;

        $effectiveStatus = $subStatus;
        if ($subStatus === 'trial' && $trialEndTs <= $nowTs) {
            $effectiveStatus = 'expired';
            $isExpired = true;
        } elseif ($subStatus === 'active' && $periodEndTs <= $nowTs) {
            $effectiveStatus = 'expired';
            $isExpired = true;
        }
        if (in_array(strtolower((string) $effectiveStatus), ['expired', 'past_due', 'unpaid', 'cancelled', 'canceled'], true)) {
            $isExpired = true;
        }

        // 3-days or fewer warning calculation
        $isFinalWarning = ($isTrialActive && $trialSecondsRemaining <= (3 * 86400) && $trialSecondsRemaining > 0);

        // Days remaining across both trial and paid periods
        $daysRemaining = 0;
        if ($isTrialActive) {
            $daysRemaining = $remainingTrialDays;
        } elseif ($isPeriodActive) {
            $daysRemaining = max(0, (int)ceil(($periodEndTs - $nowTs) / 86400));
        }

        // Parent-funded child organizations inherit access only while the parent subscription is active.
        // Independent children retain their own trial or paid subscription lifecycle.
        $isCoveredByNetwork = false;
        $parentSummary = null;
        if ($coverage && $coverage['billing_mode'] === 'centralized') {
            $parentSummary = $coverage['parent_summary'];
            if ($coverage['is_covered']) {
                $isCoveredByNetwork = true;
                if ($effectiveStatus === 'expired' || $effectiveStatus === 'trial') {
                    $effectiveStatus = 'active';
                    $isExpired = false;
                }
            } else {
                $effectiveStatus = 'expired';
                $isExpired = true;
                $isTrialActive = false;
                $isPeriodActive = false;
                $isFinalWarning = false;
                $daysRemaining = 0;
                $remainingTrialDays = 0;
                $remainingTrialHours = 0;
            }
        }

        $isTrial = (bool)$isTrialActive;
        $isActive = (bool)($isPeriodActive || $isCoveredByNetwork || $isTrialActive);

        $subPlanKey = $subscription ? $this->val($subscription, 'plan_key', 'starter') : 'starter';
        $plan = $this->getPlan($subPlanKey);

        // Entitlements
        $entitlements = null;
        if ($includeEntitlements) {
            try {
                require_once __DIR__ . '/EntitlementService.php';
                $entitlementService = new EntitlementService($this->db, $this);
                $partialStatus = [
                    'tenant_id' => $tenantId,
                    'status' => $effectiveStatus,
                    'is_trial' => $isTrial,
                    'is_active' => $isActive,
                    'is_expired' => $isExpired,
                    'is_final_warning' => $isFinalWarning,
                    'plan_id' => $subPlanKey,
                    'plan_key' => $subPlanKey,
                    'plan_name' => $plan['name'] ?? ucfirst($subPlanKey),
                    'is_covered_by_network' => !empty($coverage['is_covered']),
                ];
                $entitlements = $entitlementService->getEntitlements($tenantId, $partialStatus);
            } catch (Throwable $e) {
                // fallback if table uninitialized in scratch test
                $entitlements = [
                    'tenant_id' => $tenantId,
                    'plan_key' => $subPlanKey,
                    'subscription_status' => $effectiveStatus,
                    'members' => ['current' => 0, 'limit' => $plan['member_limit']],
                    'additional_branches' => ['current' => 0, 'limit' => $plan['additional_branch_limit'] ?? 0],
                    'email_automated_limit' => array_key_exists('email_automated_limit', $plan)
                        ? $plan['email_automated_limit']
                        : 200,
                    'bulk_email_enabled' => !empty($plan['bulk_email_enabled'])
                ];
            }
        }

        return [
            'subscription_id' => $this->val($subscription, 'subscription_id', ''),
            'tenant_id' => $this->val($subscription, 'tenant_id', $tenantId),
            'plan_id' => $subPlanKey,
            'plan_key' => $subPlanKey,
            'plan_name' => $plan ? $plan['name'] : ucfirst($subPlanKey),
            'status' => $effectiveStatus,
            'raw_status' => $subStatus,
            'billing_frequency' => $this->val($subscription, 'billing_frequency', 'monthly'),
            'currency' => $this->val($subscription, 'currency', 'NGN'),
            'gateway' => $this->val($subscription, 'gateway', 'unknown'),
            'trial_ends_at' => $trialEndsAt,
            'current_period_end' => $periodEndsAt,
            'days_remaining' => $daysRemaining,
            'hours_remaining' => $remainingTrialHours,
            'is_trial' => $isTrial,
            'is_active' => $isActive,
            'is_expired' => (bool)$isExpired,
            'is_final_warning' => (bool)$isFinalWarning,
            'cancel_at_period_end' => $isCancelAtPeriodEnd,
            'entitlements' => $entitlements,
            'trial' => [
                'granted' => (bool)$this->val($subscription, 'trial_granted', 1),
                'is_active' => $isTrialActive,
                'is_final_warning' => (bool)$isFinalWarning,
                'started_at' => $this->val($subscription, 'trial_started_at'),
                'ends_at' => $trialEndsAt,
                'days_remaining' => $remainingTrialDays,
                'hours_remaining' => $remainingTrialHours
            ],
            'current_period' => [
                'starts_at' => $this->val($subscription, 'current_period_starts_at'),
                'ends_at' => $periodEndsAt,
                'is_active' => $isPeriodActive
            ],
            'network_coverage' => [
                'is_covered_by_parent' => $isCoveredByNetwork,
                'billing_mode' => $coverage ? $coverage['billing_mode'] : 'none',
                'parent_tenant_id' => $coverage ? $coverage['parent_tenant_id'] : null,
                'parent_summary' => $parentSummary
            ],
            'plan_details' => $plan
        ];
    }

    /**
     * Initialize a checkout
     */
    public function initializeCheckout($tenantId, $userId, $payerEmail, $planKey, $frequency = 'monthly', $branchId = null, $gatewayType = null)
    {
        $tenantId = trim((string)$tenantId);
        $userId = trim((string)$userId);
        $payerEmail = Authorization::normalizeEmail($payerEmail);

        if ($tenantId === '' || $userId === '') {
            throw new InvalidArgumentException('Tenant ID and User ID are required');
        }

        // Reconcile old pending checkouts before allowing another subscription payment.
        // A still-open checkout is protected from duplicate payment for 30 minutes;
        // older abandoned/closed sessions are expired by getPaymentHistory().
        $this->getPaymentHistory($tenantId, 100);
        $this->db->query("SELECT payment_id FROM payment_transactions
                          WHERE tenant_id = :tenant_id AND status = 'pending'
                            AND created_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)
                          ORDER BY created_at DESC LIMIT 1");
        $this->db->bind(':tenant_id', $tenantId);
        if ($this->db->single()) {
            throw new RuntimeException('A subscription checkout is already pending. Verify or complete that payment before starting another checkout.');
        }

        // Resolve whether this tenant is a child branch before accepting a plan.
        $this->db->query("SELECT tenant_id, parent_tenant_id FROM tenants WHERE tenant_id = :tenant_id LIMIT 1");
        $this->db->bind(':tenant_id', $tenantId);
        $tenantRecord = $this->db->single();
        if (!$tenantRecord) {
            throw new RuntimeException('The organization could not be found for billing.');
        }
        $isChildBranch = !empty($this->val($tenantRecord, 'parent_tenant_id'));
        $requestedPlan = $this->getPlan($planKey);
        if (!$requestedPlan) {
            throw new InvalidArgumentException('The selected subscription plan does not exist.');
        }
        $planCategory = strtolower((string)($requestedPlan['category'] ?? 'individual'));
        if ($isChildBranch && $planCategory !== 'branch') {
            throw new InvalidArgumentException('A branch must choose one of the independent Branch Starter or Branch Growth subscriptions.');
        }
        if (!$isChildBranch && $planCategory === 'branch') {
            throw new InvalidArgumentException('Branch subscription plans can only be purchased by a child branch organization.');
        }
        if (!$isChildBranch && $planCategory !== 'network') {
            $this->db->query("SELECT COUNT(*) AS child_count FROM tenants WHERE parent_tenant_id = :parent_id");
            $this->db->bind(':parent_id', $tenantId);
            $children = $this->db->single();
            if ((int)$this->val($children, 'child_count', 0) > 0) {
                throw new RuntimeException('This organization has branches. Resolve or detach all branches before downgrading from Enterprise.');
            }
        }
        // Check if tenant is covered under centralized network billing
        $coverage = $this->getBranchCoverageStatus($tenantId);
        if ($coverage && $coverage['billing_mode'] === 'centralized') {
            throw new RuntimeException('This branch is already covered by a centralized network subscription. No independent payment is required.');
        }

        $calculation = $this->calculatePayableAmount($planKey, $frequency);
        $amount = (float)$calculation['amount'];

        // Enforce Bachs payment gateway exclusively
        $gateway = 'bachs';

        // Generate unique alphanumeric transaction reference (32 chars)
        $txRef = 'gath_' . bin2hex(random_bytes(10)) . time();
        $paymentId = 'pay_' . bin2hex(random_bytes(12));

        if ($gateway === 'bachs') {
            $frontendUrl = defined('FRONTEND_URL') && FRONTEND_URL ? rtrim(FRONTEND_URL, '/') : 'https://gatherly.com.ng';
            if (strpos($frontendUrl, 'localhost') !== false || strpos($frontendUrl, '127.0.0.1') !== false) {
                $frontendUrl = 'https://gatherly.com.ng';
            }
            $successUrl = $frontendUrl . '/dashboard/billing?status=success&session_id={CHECKOUT_SESSION_ID}&reference=' . $txRef;
            $cancelUrl = $frontendUrl . '/dashboard/billing?status=cancelled&reference=' . $txRef;

            $firstName = 'Church';
            $lastName = 'Administrator';
            if ($this->userModel && method_exists($this->userModel, 'getUserById')) {
                $u = $this->userModel->getUserById($userId);
                if ($u) {
                    $firstName = $u->first_name ?? $firstName;
                    $lastName = $u->last_name ?? $lastName;
                }
            }

            $session = $this->bachsGateway->createCheckoutSession([
                'amount' => $amount,
                'currency' => 'NGN',
                'reference' => $txRef,
                'customer' => [
                    'email' => $payerEmail,
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                ],
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'metadata' => [
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'plan_key' => $calculation['plan_key'],
                    'billing_frequency' => $calculation['frequency'],
                    'branch_id' => $branchId,
                ],
            ]);

            $this->db->query("
                INSERT INTO payment_transactions (
                    payment_id, transaction_ref, tenant_id, branch_id, user_id,
                    plan_key, billing_frequency, amount, currency, status,
                    gateway, gateway_session_id, gateway_reference, payer_email, created_at, updated_at
                ) VALUES (
                    :payment_id, :tx_ref, :tenant_id, :branch_id, :user_id,
                    :plan_key, :frequency, :amount, 'NGN', 'pending',
                    'bachs', :session_id, :gw_ref, :email, NOW(), NOW()
                )
            ");
            $this->db->bind(':payment_id', $paymentId);
            $this->db->bind(':tx_ref', $txRef);
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':branch_id', $branchId ?: null);
            $this->db->bind(':user_id', $userId);
            $this->db->bind(':plan_key', $calculation['plan_key']);
            $this->db->bind(':frequency', $calculation['frequency']);
            $this->db->bind(':amount', $amount);
            $this->db->bind(':session_id', $session['checkout_id']);
            $this->db->bind(':gw_ref', $session['reference'] ?? $txRef);
            $this->db->bind(':email', $payerEmail);
            $this->db->execute();

            return [
                'payment_id' => $paymentId,
                'transaction_ref' => $txRef,
                'checkout_id' => $session['checkout_id'],
                'checkout_url' => $session['checkout_url'],
                'amount' => $amount,
                'currency' => 'NGN',
                'plan_key' => $calculation['plan_key'],
                'plan_name' => $calculation['plan_name'],
                'billing_frequency' => $calculation['frequency'],
                'gateway' => 'bachs',
                'status' => 'pending',
            ];
        }


    }

        /**
     * Query authoritative payment transaction status.
     * Strictly tenant-isolated. Resolves by internal transaction reference or gateway session ID.
     * When pending on Bachs, executes real-time server-to-server verification for immediate fulfillment.
     */
    public function getPaymentStatus($transactionRef, $tenantId)
    {
        $ref = trim((string)$transactionRef);
        $tenantId = trim((string)$tenantId);

        $this->db->query("
            SELECT * FROM payment_transactions 
            WHERE (transaction_ref = :tx_ref OR gateway_session_id = :session_id) 
              AND tenant_id = :tenant_id 
            LIMIT 1
        ");
        $this->db->bind(':tx_ref', $ref);
        $this->db->bind(':session_id', $ref);
        $this->db->bind(':tenant_id', $tenantId);
        $tx = $this->db->single();

        if (!$tx) {
            return null;
        }

        // Authoritative Bachs server-to-server verification for pending checkouts
        if ($tx->status === 'pending' && $tx->gateway === 'bachs' && !empty($tx->gateway_session_id) && $this->bachsGateway->isConfigured()) {
            try {
                $session = $this->bachsGateway->getCheckoutSession($tx->gateway_session_id);
                $remoteStatus = strtolower(trim((string)($session['status'] ?? '')));
                if (in_array($remoteStatus, ['completed', 'succeeded', 'paid'], true)) {
                    $payloadHash = hash('sha256', json_encode($session));
                    $eventId = 'evt_poll_' . bin2hex(random_bytes(8));
                    $this->activateSubscriptionForTransaction($tx, $session, $eventId, 'bachs', $payloadHash);
                } elseif (in_array($remoteStatus, ['expired', 'cancelled', 'canceled', 'failed', 'declined'], true)) {
                    $this->db->query("UPDATE payment_transactions
                                      SET status = :status, updated_at = NOW()
                                      WHERE id = :id AND status = 'pending'");
                    $this->db->bind(':status', $remoteStatus === 'canceled' ? 'cancelled' : $remoteStatus);
                    $this->db->bind(':id', $tx->id);
                    $this->db->execute();
                }

                // Re-query updated record after a terminal or successful gateway result.
                $this->db->query("SELECT * FROM payment_transactions WHERE id = :id LIMIT 1");
                $this->db->bind(':id', $tx->id);
                $tx = $this->db->single();
            } catch (Throwable $e) {
                error_log("Bachs live status check notice: " . $e->getMessage());
            }
        }

        return [
            'payment_id' => $tx->payment_id,
            'transaction_ref' => $tx->transaction_ref,
            'checkout_id' => $tx->gateway_session_id,
            'plan_key' => $tx->plan_key,
            'plan_name' => ucfirst(str_replace('_', ' ', $tx->plan_key)),
            'billing_frequency' => $tx->billing_frequency,
            'amount' => (float)$tx->amount,
            'currency' => $tx->currency,
            'status' => $tx->status,
            'paid_at' => $tx->paid_at,
            'gateway' => $tx->gateway,
            'gateway_reference' => $tx->gateway_reference,
            'period_start' => $tx->period_start,
            'period_end' => $tx->period_end,
            'created_at' => $tx->created_at
        ];
    }

    /**
     * Retrieve payment history for a tenant.
     */
    public function getPaymentHistory($tenantId, $limit = 50)
    {
        $tenantId = trim((string) $tenantId);

        // Ask the gateway about pending transactions first. A successful payment
        // is activated before any stale-session cleanup is applied.
        $this->db->query("SELECT transaction_ref FROM payment_transactions
                          WHERE tenant_id = :tenant_id AND status = 'pending'
                          ORDER BY created_at DESC LIMIT 100");
        $this->db->bind(':tenant_id', $tenantId);
        $pendingTransactions = $this->db->resultSet();
        foreach ($pendingTransactions ?: [] as $pending) {
            if (!empty($pending->transaction_ref)) {
                $this->getPaymentStatus($pending->transaction_ref, $tenantId);
            }
        }

        // Abandoned checkout sessions must never permanently prevent renewal.
        // Sessions older than 30 minutes are no longer considered active checkout locks.
        $this->db->query("UPDATE payment_transactions
                          SET status = 'expired', updated_at = NOW()
                          WHERE tenant_id = :tenant_id
                            AND status = 'pending'
                            AND created_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->execute();

        $this->db->query("
            SELECT payment_id, transaction_ref, plan_key, billing_frequency, amount, currency, status, gateway, gateway_reference, paid_at, created_at
            FROM payment_transactions
            WHERE tenant_id = :tenant_id
            ORDER BY created_at DESC
            LIMIT :limit
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':limit', (int) $limit, PDO::PARAM_INT);
        $records = $this->db->resultSet();

        return array_map(function ($row) {
            return [
                'payment_id' => $row->payment_id,
                'transaction_ref' => $row->transaction_ref,
                'plan_key' => $row->plan_key,
                'plan_name' => ucfirst($row->plan_key),
                'billing_frequency' => $row->billing_frequency,
                'amount' => (float) $row->amount,
                'currency' => $row->currency,
                'status' => $row->status,
                'gateway' => $row->gateway,
                'gateway_reference' => $row->gateway_reference,
                'paid_at' => $row->paid_at,
                'created_at' => $row->created_at
            ];
        }, $records ?: []);
    }
    /**
     * Process official VPay Webhook payload.
     * Authenticates JWT header against configured secret key.
     * Ensures strict idempotency and atomic updates.
     */
    public function processVPayWebhook($headers, $rawBody)
    {
        // 1. Verify Authentication Header
        $authHeader = $this->findHeader($headers, 'x-payload-auth');
        if (empty($authHeader)) {
            return ['status_code' => 401, 'status' => false, 'message' => 'Missing x-payload-auth header'];
        }

        $secretVerified = $this->verifyVPayJwtSecret($authHeader);
        if (!$secretVerified) {
            return ['status_code' => 401, 'status' => false, 'message' => 'Invalid webhook authentication token'];
        }

        // 2. Parse payload
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return ['status_code' => 400, 'status' => false, 'message' => 'Invalid JSON payload'];
        }

        $txRef = trim((string)($payload['transactionref'] ?? $payload['transactionRef'] ?? ''));
        if ($txRef === '') {
            return ['status_code' => 400, 'status' => false, 'message' => 'Missing transaction reference in payload'];
        }

        $payloadHash = hash('sha256', $rawBody);
        $eventId = 'evt_' . bin2hex(random_bytes(10));

        // 3. Deduplication & Idempotency Check
        $this->db->query("
            SELECT * FROM webhook_events
            WHERE gateway = 'vpay' AND transaction_ref = :tx_ref AND payload_hash = :hash
            LIMIT 1
        ");
        $this->db->bind(':tx_ref', $txRef);
        $this->db->bind(':hash', $payloadHash);
        $existingEvent = $this->db->single();

        if ($existingEvent && $this->val($existingEvent, "processed")) {
            return [
                'status_code' => 200,
                'status' => true,
                'message' => 'Notification already processed successfully (idempotent duplicate)'
            ];
        }

        // 4. Lookup Pending Transaction
        $this->db->query("SELECT * FROM payment_transactions WHERE transaction_ref = :tx_ref LIMIT 1");
        $this->db->bind(':tx_ref', $txRef);
        $tx = $this->db->single();

        if (!$tx) {
            return ['status_code' => 404, 'status' => false, 'message' => 'Transaction reference not found'];
        }

        // 5. Check payment status in payload
        // Card payloads include transaction_status ('success' / 'failed')
        // EFT payloads have a reference and amount
        $cardStatus = strtolower(trim((string)($payload['transaction_status'] ?? '')));
        $isSuccess = ($cardStatus === 'success') || (!isset($payload['transaction_status']) && !empty($payload['reference']));

        if (!$isSuccess) {
            // Mark failed transaction
            $this->db->query("UPDATE payment_transactions SET status = 'failed', gateway_response = :resp, updated_at = NOW() WHERE id = :id");
            $this->db->bind(':resp', json_encode($this->sanitizePayloadForAudit($payload)));
            $this->db->bind(':id', $tx->id);
            $this->db->execute();

            $this->recordWebhookEvent($eventId, 'vpay', 'payment_failed', $txRef, $payloadHash, $payload, 1);
            return ['status_code' => 200, 'status' => true, 'message' => 'Payment failure recorded'];
        }

        // 6. Validate Amount and Currency
        $paidAmount = isset($payload['amount']) ? (float)$payload['amount'] : 0.0;
        $expectedAmount = (float)$tx->amount;

        // VPay amount in payload is in note denomination (not kobo)
        if (round($paidAmount) < round($expectedAmount)) {
            $this->recordWebhookEvent($eventId, 'vpay', 'amount_mismatch', $txRef, $payloadHash, $payload, 0, 'Amount paid was less than expected');
            return ['status_code' => 400, 'status' => false, 'message' => 'Paid amount does not match expected transaction amount'];
        }

        // If already successful, do not double-extend subscription
        if ($tx->status === 'successful') {
            $this->recordWebhookEvent($eventId, 'vpay', 'duplicate_payment_notification', $txRef, $payloadHash, $payload, 1);
            return [
                'status_code' => 200,
                'status' => true,
                'message' => 'Transaction was already confirmed previously'
            ];
        }

        // 7. Atomic Activation of Subscription
        try {
            $this->db->beginTransaction();

            // Calculate Period Start & End
            $this->db->query("SELECT * FROM organization_subscriptions WHERE tenant_id = :tenant_id LIMIT 1");
            $this->db->bind(':tenant_id', $tx->tenant_id);
            $sub = $this->db->single();

            $nowTs = time();
            $currentEndTs = ($sub && !empty($sub->current_period_ends_at)) ? strtotime($sub->current_period_ends_at) : 0;

            // If existing period hasn't ended yet, append to current end date (renewal)
            $periodStartTs = ($currentEndTs > $nowTs) ? $currentEndTs : $nowTs;

            if ($tx->billing_frequency === 'annual') {
                $periodEndTs = strtotime('+1 year', $periodStartTs);
            } else {
                $periodEndTs = strtotime('+30 days', $periodStartTs);
            }

            $periodStart = date('Y-m-d H:i:s', $periodStartTs);
            $periodEnd = date('Y-m-d H:i:s', $periodEndTs);
            $gatewayRef = $payload['reference'] ?? ($payload['session_id'] ?? null);
            $sessionId = $payload['session_id'] ?? null;

            // Update Transaction
            $this->db->query("
                UPDATE payment_transactions
                SET status = 'successful',
                    gateway_reference = :gw_ref,
                    gateway_session_id = :gw_session,
                    paid_at = NOW(),
                    period_start = :period_start,
                    period_end = :period_end,
                    gateway_response = :resp,
                    updated_at = NOW()
                WHERE id = :id
            ");
            $this->db->bind(':gw_ref', $gatewayRef);
            $this->db->bind(':gw_session', $sessionId);
            $this->db->bind(':period_start', $periodStart);
            $this->db->bind(':period_end', $periodEnd);
            $this->db->bind(':resp', json_encode($this->sanitizePayloadForAudit($payload)));
            $this->db->bind(':id', $tx->id);
            $this->db->execute();

            // Update or Insert Subscription
            if ($sub) {
                $this->db->query("
                    UPDATE organization_subscriptions
                    SET plan_key = :plan_key,
                        status = 'active',
                        billing_frequency = :frequency,
                        current_period_starts_at = :period_start,
                        current_period_ends_at = :period_end,
                        updated_at = NOW()
                    WHERE tenant_id = :tenant_id
                ");
                $this->db->bind(':plan_key', $tx->plan_key);
                $this->db->bind(':frequency', $tx->billing_frequency);
                $this->db->bind(':period_start', $periodStart);
                $this->db->bind(':period_end', $periodEnd);
                $this->db->bind(':tenant_id', $tx->tenant_id);
                $this->db->execute();
            } else {
                $subId = 'sub_' . bin2hex(random_bytes(12));
                $this->db->query("
                    INSERT INTO organization_subscriptions (
                        subscription_id, tenant_id, plan_key, status, billing_frequency, currency,
                        trial_granted, trial_started_at, trial_ends_at, current_period_starts_at, current_period_ends_at,
                        created_at, updated_at
                    ) VALUES (
                        :sub_id, :tenant_id, :plan_key, 'active', :frequency, 'NGN',
                        1, NOW(), NOW(), :period_start, :period_end,
                        NOW(), NOW()
                    )
                ");
                $this->db->bind(':sub_id', $subId);
                $this->db->bind(':tenant_id', $tx->tenant_id);
                $this->db->bind(':plan_key', $tx->plan_key);
                $this->db->bind(':frequency', $tx->billing_frequency);
                $this->db->bind(':period_start', $periodStart);
                $this->db->bind(':period_end', $periodEnd);
                $this->db->execute();
            }

            // Sync tenants table status and plan_id
            $this->db->query("UPDATE tenants SET status = 'active', plan_id = :plan_key, updated_at = NOW() WHERE tenant_id = :tenant_id");
            $this->db->bind(':plan_key', $tx->plan_key);
            $this->db->bind(':tenant_id', $tx->tenant_id);
            $this->db->execute();

            // Record Webhook Event
            $this->recordWebhookEvent($eventId, 'vpay', 'payment_successful', $txRef, $payloadHash, $payload, 1);

            $this->db->commit();

            return [
                'status_code' => 200,
                'status' => true,
                'message' => 'Payment verified and subscription activated successfully',
                'data' => [
                    'tenant_id' => $tx->tenant_id,
                    'plan_key' => $tx->plan_key,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd
                ]
            ];
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('BillingService webhook processing error: ' . $e->getMessage());
            return ['status_code' => 500, 'status' => false, 'message' => 'Transaction failed to process'];
        }
    }

    /**
     * Process official Bachs Webhook payload.
     * Verifies HMAC-SHA256 signature, validates timestamp tolerance,
     * ensures strict idempotency and atomic subscription extension.
     */
    public function processBachsWebhook(array $headers, string $rawBody): array
    {
        // 1. Verify Signature & Parse Event
        try {
            $event = $this->bachsGateway->verifyWebhookSignature($rawBody, $headers);
        } catch (UnexpectedValueException $e) {
            return [
                'status_code' => 401,
                'status' => false,
                'message' => $e->getMessage()
            ];
        } catch (Throwable $e) {
            return [
                'status_code' => 400,
                'status' => false,
                'message' => 'Malformed webhook: ' . $e->getMessage()
            ];
        }

        $eventId = $event['event_id'];
        $eventType = strtolower(trim((string)$event['event_type']));
        $data = $event['data'];
        $payloadHash = hash('sha256', $rawBody);

        // Extract reference & session ID
        $txRef = trim((string)(
            $data['reference'] ?? 
            ($data['metadata']['reference'] ?? 
            ($data['metadata']['transaction_ref'] ?? 
            ($data['order_id'] ?? '')))
        ));
        $sessionId = trim((string)($data['checkout_id'] ?? ($data['id'] ?? '')));

        // 2. Idempotency & Deduplication
        $this->db->query("
            SELECT * FROM webhook_events
            WHERE gateway = 'bachs' AND (event_id = :event_id OR (payload_hash = :hash AND transaction_ref = :tx_ref))
            LIMIT 1
        ");
        $this->db->bind(':event_id', $eventId);
        $this->db->bind(':hash', $payloadHash);
        $this->db->bind(':tx_ref', $txRef ?: $sessionId);
        $existingEvent = $this->db->single();

        if ($existingEvent && $this->val($existingEvent, 'processed')) {
            return [
                'status_code' => 200,
                'status' => true,
                'message' => 'Notification already processed successfully (idempotent duplicate)'
            ];
        }

        // 3. Find Transaction
        $tx = null;
        if ($txRef !== '') {
            $this->db->query("SELECT * FROM payment_transactions WHERE transaction_ref = :tx_ref LIMIT 1");
            $this->db->bind(':tx_ref', $txRef);
            $tx = $this->db->single();
        }
        if (!$tx && $sessionId !== '') {
            $this->db->query("SELECT * FROM payment_transactions WHERE gateway_session_id = :session_id LIMIT 1");
            $this->db->bind(':session_id', $sessionId);
            $tx = $this->db->single();
        }

        if (!$tx) {
            $this->recordWebhookEvent($eventId, 'bachs', $eventType, $txRef ?: $sessionId, $payloadHash, $data, 0, 'Transaction reference not found');
            return [
                'status_code' => 404,
                'status' => false,
                'message' => 'Payment transaction reference not found'
            ];
        }

        // If transaction already successful, avoid double-extension
        if ($tx->status === 'successful') {
            $this->recordWebhookEvent($eventId, 'bachs', 'duplicate_payment_notification', $tx->transaction_ref, $payloadHash, $data, 1);
            return [
                'status_code' => 200,
                'status' => true,
                'message' => 'Transaction was already confirmed previously'
            ];
        }

        // 4. Handle Failure Events
        $failureTypes = ['checkout.expired', 'collection.failed', 'invoice.payment_failed', 'payment.failed'];
        if (in_array($eventType, $failureTypes, true) || (isset($data['status']) && in_array(strtolower((string)$data['status']), ['failed', 'expired', 'cancelled'], true))) {
            $this->db->query("
                UPDATE payment_transactions 
                SET status = 'failed', gateway_response = :resp, updated_at = NOW() 
                WHERE id = :id
            ");
            $this->db->bind(':resp', json_encode($this->sanitizePayloadForAudit($data)));
            $this->db->bind(':id', $tx->id);
            $this->db->execute();

            $this->recordWebhookEvent($eventId, 'bachs', $eventType, $tx->transaction_ref, $payloadHash, $data, 1);
            return [
                'status_code' => 200,
                'status' => true,
                'message' => 'Payment failure recorded'
            ];
        }

        // 5. Handle Successful Payment Events
        $successTypes = ['checkout.completed', 'collection.succeeded', 'payment.successful', 'invoice.paid'];
        $isSuccessEvent = in_array($eventType, $successTypes, true) || 
                          (isset($data['status']) && in_array(strtolower((string)$data['status']), ['completed', 'succeeded', 'paid', 'successful'], true));

        if (!$isSuccessEvent) {
            // Unknown or non-terminal event recorded safely
            $this->recordWebhookEvent($eventId, 'bachs', $eventType, $tx->transaction_ref, $payloadHash, $data, 1);
            return [
                'status_code' => 200,
                'status' => true,
                'message' => "Event {$eventType} recorded"
            ];
        }

        // 6. Validate Amount and Currency
        $paidAmount = null;
        if (isset($data['amount'])) {
            $paidAmount = (float)$data['amount'];
        } elseif (isset($data['pricing']['amount'])) {
            $paidAmount = (float)$data['pricing']['amount'];
        }

        $currency = strtoupper(trim((string)($data['currency'] ?? ($data['pricing']['currency'] ?? 'NGN'))));
        $expectedAmount = (float)$tx->amount;

        if ($currency !== 'NGN') {
            $this->recordWebhookEvent($eventId, 'bachs', 'currency_mismatch', $tx->transaction_ref, $payloadHash, $data, 0, "Currency mismatch: expected NGN, got {$currency}");
            return [
                'status_code' => 400,
                'status' => false,
                'message' => 'Payment currency mismatch'
            ];
        }

        if ($paidAmount !== null && round($paidAmount, 2) < round($expectedAmount, 2)) {
            $this->recordWebhookEvent($eventId, 'bachs', 'amount_mismatch', $tx->transaction_ref, $payloadHash, $data, 0, "Amount paid ({$paidAmount}) less than expected ({$expectedAmount})");
            return [
                'status_code' => 400,
                'status' => false,
                'message' => 'Paid amount does not match expected transaction amount'
            ];
        }

        // 7. Atomic Activation of Subscription
        return $this->activateSubscriptionForTransaction($tx, $data, $eventId, 'bachs', $payloadHash);
    }

    /**
     * Atomically activate or extend an organization subscription upon authoritative confirmation.
     * Prevents race conditions and double extension.
     */
    public function activateSubscriptionForTransaction($tx, array $payload, ?string $eventId = null, string $gateway = 'bachs', string $payloadHash = ''): array
    {
        if (isset($tx->status) && in_array($tx->status, ['successful', 'completed'], true)) {
            return [
                'status_code' => 200,
                'status' => true,
                'idempotent' => true,
                'message' => 'Transaction was already confirmed previously (idempotent duplicate)',
                'data' => [
                    'tenant_id' => $tx->tenant_id,
                    'plan_key' => $tx->plan_key
                ]
            ];
        }

        try {
            $this->db->beginTransaction();

            // Calculate Period Start & End
            $this->db->query("SELECT * FROM organization_subscriptions WHERE tenant_id = :tenant_id LIMIT 1");
            $this->db->bind(':tenant_id', $tx->tenant_id);
            $sub = $this->db->single();

            $nowTs = time();
            $currentEndTs = ($sub && !empty($sub->current_period_ends_at)) ? strtotime($sub->current_period_ends_at) : 0;

            // If existing period hasn't ended yet, append to current end date (renewal)
            $periodStartTs = ($currentEndTs > $nowTs) ? $currentEndTs : $nowTs;

            if ($tx->billing_frequency === 'annual') {
                $periodEndTs = strtotime('+1 year', $periodStartTs);
            } else {
                $periodEndTs = strtotime('+30 days', $periodStartTs);
            }

            $periodStart = date('Y-m-d H:i:s', $periodStartTs);
            $periodEnd = date('Y-m-d H:i:s', $periodEndTs);
            $gatewayRef = $payload['reference'] ?? ($payload['session_id'] ?? ($payload['id'] ?? null));
            $sessionId = $payload['checkout_id'] ?? ($payload['session_id'] ?? ($tx->gateway_session_id ?? null));

            // Update Transaction
            $this->db->query("
                UPDATE payment_transactions
                SET status = 'successful',
                    gateway_reference = :gw_ref,
                    gateway_session_id = :gw_session,
                    paid_at = NOW(),
                    period_start = :period_start,
                    period_end = :period_end,
                    gateway_response = :resp,
                    updated_at = NOW()
                WHERE id = :id
            ");
            $this->db->bind(':gw_ref', $gatewayRef);
            $this->db->bind(':gw_session', $sessionId);
            $this->db->bind(':period_start', $periodStart);
            $this->db->bind(':period_end', $periodEnd);
            $this->db->bind(':resp', json_encode($this->sanitizePayloadForAudit($payload)));
            $this->db->bind(':id', $tx->id);
            $this->db->execute();

            // Update or Insert Subscription
            if ($sub) {
                $this->db->query("
                    UPDATE organization_subscriptions
                    SET plan_key = :plan_key,
                        status = 'active',
                        gateway = :gateway,
                        billing_frequency = :frequency,
                        current_period_starts_at = :period_start,
                        current_period_ends_at = :period_end,
                        cancel_at_period_end = 0,
                        cancellation_reason = NULL,
                        updated_at = NOW()
                    WHERE tenant_id = :tenant_id
                ");
                $this->db->bind(':plan_key', $tx->plan_key);
                $this->db->bind(':gateway', $gateway);
                $this->db->bind(':frequency', $tx->billing_frequency);
                $this->db->bind(':period_start', $periodStart);
                $this->db->bind(':period_end', $periodEnd);
                $this->db->bind(':tenant_id', $tx->tenant_id);
                $this->db->execute();
            } else {
                $subId = 'sub_' . bin2hex(random_bytes(12));
                $this->db->query("
                    INSERT INTO organization_subscriptions (
                        subscription_id, tenant_id, plan_key, status, billing_frequency, currency,
                        gateway, trial_granted, trial_started_at, trial_ends_at, current_period_starts_at, current_period_ends_at,
                        cancel_at_period_end, created_at, updated_at
                    ) VALUES (
                        :sub_id, :tenant_id, :plan_key, 'active', :frequency, 'NGN',
                        :gateway, 1, NOW(), NOW(), :period_start, :period_end,
                        0, NOW(), NOW()
                    )
                ");
                $this->db->bind(':sub_id', $subId);
                $this->db->bind(':tenant_id', $tx->tenant_id);
                $this->db->bind(':plan_key', $tx->plan_key);
                $this->db->bind(':frequency', $tx->billing_frequency);
                $this->db->bind(':gateway', $gateway);
                $this->db->bind(':period_start', $periodStart);
                $this->db->bind(':period_end', $periodEnd);
                $this->db->execute();
            }

            // Sync tenants table status and plan_id
            $this->db->query("UPDATE tenants SET status = 'active', plan_id = :plan_key, updated_at = NOW() WHERE tenant_id = :tenant_id");
            $this->db->bind(':plan_key', $tx->plan_key);
            $this->db->bind(':tenant_id', $tx->tenant_id);
            $this->db->execute();

            // Record Webhook Event
            if ($eventId) {
                $this->recordWebhookEvent($eventId, $gateway, 'payment_successful', $tx->transaction_ref, $payloadHash, $payload, 1);
            }

            $this->db->commit();

            return [
                'status_code' => 200,
                'status' => true,
                'message' => 'Payment verified and subscription activated successfully',
                'data' => [
                    'tenant_id' => $tx->tenant_id,
                    'plan_key' => $tx->plan_key,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd
                ]
            ];
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Subscription activation failed: ' . $e->getMessage());
            return [
                'status_code' => 500,
                'status' => false,
                'message' => 'Failed to activate subscription: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Request subscription cancellation at period end.
     * Preserves paid access until current period ends.
     */
    public function cancelSubscription(string $tenantId, ?string $reason = null): array
    {
        $tenantId = trim($tenantId);
        if ($tenantId === '') {
            throw new InvalidArgumentException('Tenant ID is required');
        }

        $this->db->query("SELECT * FROM organization_subscriptions WHERE tenant_id = :tenant_id LIMIT 1");
        $this->db->bind(':tenant_id', $tenantId);
        $sub = $this->db->single();

        if (!$sub) {
            throw new RuntimeException('No subscription found for this organization');
        }

        $this->db->query("
            UPDATE organization_subscriptions
            SET cancel_at_period_end = 1,
                cancelled_at = NOW(),
                cancellation_reason = :reason,
                updated_at = NOW()
            WHERE tenant_id = :tenant_id
        ");
        $this->db->bind(':reason', $reason ?: 'Administrator requested cancellation');
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->execute();

        return [
            'tenant_id' => $tenantId,
            'status' => $this->val($sub, 'status'),
            'cancel_at_period_end' => true,
            'access_until' => $this->val($sub, 'current_period_ends_at') ?: $this->val($sub, 'trial_ends_at'),
            'message' => 'Subscription will remain active until the end of the current billing cycle.'
        ];
    }

    /**
     * Check if a branch is covered under centralized network billing.
     */
    public function getBranchCoverageStatus($branchTenantId)
    {
        $this->db->query("
            SELECT
                   COALESCE(nbc.parent_tenant_id, t.parent_tenant_id) AS parent_tenant_id,
                   COALESCE(nbc.is_covered, 1) AS is_covered,
                   nbs.billing_mode, t.branch_billing_mode, t.billing_owner_tenant_id,
                   os.status AS parent_sub_status, os.plan_key AS parent_plan_key, os.current_period_ends_at
            FROM tenants t
            LEFT JOIN network_branch_coverage nbc
                ON nbc.branch_tenant_id = t.tenant_id AND nbc.parent_tenant_id = t.parent_tenant_id
            LEFT JOIN network_billing_settings nbs ON nbs.parent_tenant_id = t.parent_tenant_id
            LEFT JOIN organization_subscriptions os ON os.tenant_id = t.parent_tenant_id
            WHERE t.tenant_id = :branch_tenant_id AND t.parent_tenant_id IS NOT NULL
            LIMIT 1
        ");
        $this->db->bind(':branch_tenant_id', $branchTenantId);
        $row = $this->db->single();

        if (!$row) {
            return null;
        }

        $billingMode = $this->val($row, 'branch_billing_mode') ?: (($this->val($row, 'billing_mode', 'centralized') === 'independent') ? 'independent' : 'parent');
        $parentTenantId = $this->val($row, 'parent_tenant_id');
        $parentStatus = $this->getSubscriptionStatus($parentTenantId, false);
        $isCovered = (bool)$this->val($row, 'is_covered', 1);
        $isCentralized = ($billingMode === 'parent');
        $isParentActive = !empty($parentStatus['is_active']);

        return [
            'is_covered' => (bool)($isCovered && $isCentralized && $isParentActive),
            'parent_tenant_id' => $parentTenantId,
            'billing_mode' => $billingMode === 'parent' ? 'centralized' : 'independent',
            'parent_summary' => [
                'plan_key' => $parentStatus['plan_key'] ?? $this->val($row, 'parent_plan_key'),
                'status' => $parentStatus['status'] ?? $this->val($row, 'parent_sub_status'),
                'renewal_date' => $parentStatus['current_period_end'] ?? $this->val($row, 'current_period_ends_at')
            ]
        ];
    }

    /**
     * Set the billing payer for one child organization without changing other branches.
     */
    public function setBranchBillingMode(string $parentTenantId, string $branchTenantId, string $targetMode, string $userId): array
    {
        $targetMode = strtolower(trim($targetMode));
        if (!in_array($targetMode, ['parent', 'independent'], true)) {
            throw new InvalidArgumentException('Branch billing mode must be parent or independent.');
        }
        $this->db->query("SELECT tenant_id, parent_tenant_id, branch_billing_mode FROM tenants WHERE tenant_id = :branch_id LIMIT 1");
        $this->db->bind(':branch_id', $branchTenantId);
        $branch = $this->db->single();
        if (!$branch || $this->val($branch, 'parent_tenant_id') !== $parentTenantId) {
            throw new RuntimeException('The selected branch does not belong to this parent organization.');
        }
        if ($targetMode === 'parent') {
            $this->db->query("SELECT status, current_period_ends_at FROM organization_subscriptions WHERE tenant_id = :branch_id LIMIT 1");
            $this->db->bind(':branch_id', $branchTenantId);
            $branchSubscription = $this->db->single();
            $branchPaidUntil = $this->val($branchSubscription, 'current_period_ends_at');
            if (
                $branchSubscription &&
                $this->val($branchSubscription, 'status') === 'active' &&
                $branchPaidUntil &&
                strtotime($branchPaidUntil) > time()
            ) {
                throw new RuntimeException("This branch has an active paid period until {$branchPaidUntil}. Switch it to parent billing after that period ends to avoid double billing.");
            }

            $parentStatus = $this->getSubscriptionStatus($parentTenantId, false);
            if (empty($parentStatus['is_active'])) {
                throw new RuntimeException('The parent organization must have an active subscription or trial before it can pay for this branch.');
            }
            $plan = $this->getPlan($parentStatus['plan_key'] ?? 'starter');
            $allowance = $plan['additional_branch_limit'] ?? null;
            $this->db->query("SELECT COUNT(*) AS branch_count FROM tenants WHERE parent_tenant_id = :parent_id AND tenant_id <> :branch_id AND branch_billing_mode = 'parent'");
            $this->db->bind(':parent_id', $parentTenantId);
            $this->db->bind(':branch_id', $branchTenantId);
            $countRow = $this->db->single();
            $parentFundedCount = (int)$this->val($countRow, 'branch_count', 0);
            if ($allowance !== null && $parentFundedCount >= (int)$allowance) {
                throw new RuntimeException("The {$plan['name']} plan includes {$allowance} additional parent-funded branches. Upgrade or set this branch to independent billing.");
            }
        }
        try {
            $this->db->beginTransaction();
            $ownerTenantId = $targetMode === 'parent' ? $parentTenantId : $branchTenantId;
            $this->db->query("UPDATE tenants SET branch_billing_mode = :mode, billing_owner_tenant_id = :owner_id, updated_at = NOW() WHERE tenant_id = :branch_id AND parent_tenant_id = :parent_id");
            $this->db->bind(':mode', $targetMode);
            $this->db->bind(':owner_id', $ownerTenantId);
            $this->db->bind(':branch_id', $branchTenantId);
            $this->db->bind(':parent_id', $parentTenantId);
            $this->db->execute();

            $this->db->query("
                INSERT INTO network_branch_coverage
                    (parent_tenant_id, branch_tenant_id, is_covered, covered_since, created_at, updated_at)
                VALUES (:parent_id, :branch_id, :covered, NOW(), NOW(), NOW())
                ON DUPLICATE KEY UPDATE is_covered = VALUES(is_covered), updated_at = NOW()
            ");
            $this->db->bind(':parent_id', $parentTenantId);
            $this->db->bind(':branch_id', $branchTenantId);
            $this->db->bind(':covered', $targetMode === 'parent' ? 1 : 0);
            $this->db->execute();

            $this->db->query("
                INSERT INTO network_branch_billing_changes
                    (change_id, parent_tenant_id, branch_tenant_id, from_mode, to_mode, billing_owner_tenant_id, changed_by_user_id, created_at)
                VALUES (:change_id, :parent_id, :branch_id, :from_mode, :to_mode, :owner_id, :user_id, NOW())
            ");
            $this->db->bind(':change_id', 'bchg_' . bin2hex(random_bytes(10)));
            $this->db->bind(':parent_id', $parentTenantId);
            $this->db->bind(':branch_id', $branchTenantId);
            $this->db->bind(':from_mode', $this->val($branch, 'branch_billing_mode') ?: 'parent');
            $this->db->bind(':to_mode', $targetMode);
            $this->db->bind(':owner_id', $ownerTenantId);
            $this->db->bind(':user_id', $userId);
            $this->db->execute();
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw new RuntimeException('Could not update this branch billing arrangement: ' . $e->getMessage());
        }
        return [
            'branch_tenant_id' => $branchTenantId,
            'billing_mode' => $targetMode,
            'billing_owner_tenant_id' => $ownerTenantId,
            'responsible_payer' => $targetMode === 'parent' ? 'parent_network' : 'independent_branch',
            'message' => $targetMode === 'parent' ? 'The parent organization will pay for this branch.' : 'This branch will maintain and pay for its own subscription.'
        ];
    }
    /**
     * Convert one child branch tenant into an independent organization.
     *
     * Tenant-scoped records deliberately keep their original tenant_id. Only the
     * parent relationship and billing ownership change; no customer data is deleted.
     */
    public function detachBranchAsOrganization(
        string $parentTenantId,
        string $branchTenantId,
        string $userId,
        string $standalonePlanKey = 'starter',
        string $notes = ''
    ): array {
        $parentTenantId = trim($parentTenantId);
        $branchTenantId = trim($branchTenantId);
        $userId = trim($userId);
        $standalonePlanKey = strtolower(trim($standalonePlanKey));
        $notes = trim($notes);

        if (!in_array($standalonePlanKey, ['starter', 'growth'], true)) {
            throw new InvalidArgumentException('Choose either the standalone Starter or Growth plan.');
        }
        if ($parentTenantId === '' || $branchTenantId === '' || $userId === '') {
            throw new InvalidArgumentException('Parent, branch, and acting administrator IDs are required.');
        }
        if ($parentTenantId === $branchTenantId) {
            throw new InvalidArgumentException('An organization cannot be detached from itself.');
        }

        try {
            $this->db->beginTransaction();

            $this->db->query("SELECT tenant_id, parent_tenant_id, name, slug, branch_billing_mode, billing_owner_tenant_id
                              FROM tenants WHERE tenant_id = :parent_id LIMIT 1 FOR UPDATE");
            $this->db->bind(':parent_id', $parentTenantId);
            $parent = $this->db->single();
            if (!$parent || !empty($this->val($parent, 'parent_tenant_id'))) {
                throw new RuntimeException('Only a top-level Enterprise organization can detach a branch.');
            }

            $this->db->query("SELECT plan_key, status FROM organization_subscriptions WHERE tenant_id = :parent_id LIMIT 1 FOR UPDATE");
            $this->db->bind(':parent_id', $parentTenantId);
            $parentSubscription = $this->db->single();
            if (!$parentSubscription || $this->val($parentSubscription, 'plan_key') !== 'network') {
                throw new RuntimeException('Branch conversion is available only to an Enterprise parent organization.');
            }

            $this->db->query("SELECT tenant_id, parent_tenant_id, user_id, owner_user_id, name, slug, status, branch_billing_mode,
                                     billing_owner_tenant_id, location, contact_email, contact_phone, website,
                                     ministry_type, denomination, created_at
                              FROM tenants WHERE tenant_id = :branch_id LIMIT 1 FOR UPDATE");
            $this->db->bind(':branch_id', $branchTenantId);
            $branch = $this->db->single();
            if (!$branch || $this->val($branch, 'parent_tenant_id') !== $parentTenantId) {
                throw new RuntimeException('The selected organization is not an attached branch of this Enterprise parent.');
            }
            if (!in_array($this->val($branch, 'status'), ['active', 'trial'], true)) {
                throw new RuntimeException('Only an active branch organization can be converted.');
            }

            $this->db->query("SELECT COUNT(*) AS child_count FROM tenants WHERE parent_tenant_id = :branch_id");
            $this->db->bind(':branch_id', $branchTenantId);
            $nested = $this->db->single();
            if ((int)$this->val($nested, 'child_count', 0) > 0) {
                throw new RuntimeException('This branch has its own child organizations. Resolve those relationships before converting it.');
            }

            // A standalone organization must have an active administrator who belongs to
            // this tenant. A parent-network coordinator is not silently promoted or transferred.
            $this->db->query("SELECT user_id, name, email, role
                              FROM users
                              WHERE tenant_id = :branch_id AND status = 'active'
                                AND role IN ('super_admin', 'pastor', 'fellowship_admin', 'president')
                              ORDER BY
                                CASE WHEN user_id = :tenant_user_id THEN 0
                                     WHEN user_id = :owner_user_id THEN 1 ELSE 2 END,
                                CASE role WHEN 'super_admin' THEN 0 WHEN 'pastor' THEN 1
                                          WHEN 'fellowship_admin' THEN 2 ELSE 3 END,
                                id ASC
                              LIMIT 1");
            $this->db->bind(':branch_id', $branchTenantId);
            $this->db->bind(':tenant_user_id', $this->val($branch, 'user_id', ''));
            $this->db->bind(':owner_user_id', $this->val($branch, 'owner_user_id', ''));
            $standaloneAdmin = $this->db->single();
            if (!$standaloneAdmin || trim((string)$this->val($standaloneAdmin, 'user_id', '')) === '') {
                throw new RuntimeException('This branch has no active administrator in its own organization. Invite and activate a fellowship administrator before converting it.');
            }

            $this->db->query("SELECT * FROM organization_subscriptions WHERE tenant_id = :branch_id LIMIT 1 FOR UPDATE");
            $this->db->bind(':branch_id', $branchTenantId);
            $subscription = $this->db->single();

            $previousPlanKey = $subscription ? (string)$this->val($subscription, 'plan_key', '') : null;
            $previousStatus = $subscription ? (string)$this->val($subscription, 'status', '') : null;
            if ($subscription && !in_array($previousPlanKey, ['starter', 'growth', 'branch_starter', 'branch_growth'], true)) {
                throw new RuntimeException('The branch has an unsupported subscription plan. Resolve its plan catalogue entry before detaching it.');
            }
            $previousMode = $this->val($branch, 'branch_billing_mode') === 'independent'
                ? 'independent'
                : 'parent';
            $previousStandalonePlanKey = in_array($previousPlanKey, ['growth', 'branch_growth'], true)
                ? 'growth'
                : 'starter';

            $paidUntil = $subscription ? $this->val($subscription, 'current_period_ends_at') : null;
            $trialUntil = $subscription ? $this->val($subscription, 'trial_ends_at') : null;
            if ($previousStatus === 'active' && (!$paidUntil || strtotime($paidUntil) === false)) {
                throw new RuntimeException('The branch has an active subscription without a verifiable paid-through date. Resolve its billing state before detaching it.');
            }
            $hasActivePaidPeriod = $previousStatus === 'active' && $paidUntil && strtotime($paidUntil) > time();
            $hasActiveTrial = $previousStatus === 'trial' && $trialUntil && strtotime($trialUntil) > time();
            $hasUsableIndependentSubscription = $previousMode === 'independent' &&
                ($hasActivePaidPeriod || $hasActiveTrial);

            if ($previousMode === 'parent' && $hasActivePaidPeriod) {
                throw new RuntimeException('This branch still has an independently paid subscription period. Resolve its billing arrangement before detaching to prevent double billing or loss of paid access.');
            }
            if ($hasUsableIndependentSubscription && $previousStandalonePlanKey !== $standalonePlanKey) {
                throw new RuntimeException('This branch has an active independent subscription. Keep its current plan during conversion; you can change plans after its current paid or trial period ends.');
            }

            $preserveExistingSubscription = $hasUsableIndependentSubscription &&
                $previousStandalonePlanKey === $standalonePlanKey;

            if ($subscription) {
                // Preserve a valid independently paid/trial subscription only when
                // the selected standalone plan is the same. Parent-funded access ends
                // at detachment and requires a new checkout; payment history is untouched.
                $statusUpdate = $preserveExistingSubscription ? '' : ", status = 'expired'";
                $this->db->query("UPDATE organization_subscriptions
                                  SET plan_key = :plan_key,
                                      network_billing_mode = 'independent',
                                      covered_branches_count = 0" . $statusUpdate . ",
                                      updated_at = NOW()
                                  WHERE tenant_id = :branch_id");
                $this->db->bind(':plan_key', $standalonePlanKey);
                $this->db->bind(':branch_id', $branchTenantId);
                $this->db->execute();
            } else {
                // No independent subscription exists: create an expired standalone
                // subscription so the organization must complete its own checkout.
                $this->db->query("INSERT INTO organization_subscriptions
                    (subscription_id, tenant_id, plan_key, status, billing_frequency, currency, gateway,
                     trial_granted, network_billing_mode, covered_branches_count, cancel_at_period_end, created_at, updated_at)
                    VALUES (:subscription_id, :tenant_id, :plan_key, 'expired', 'monthly', 'NGN', 'bachs',
                            0, 'independent', 0, 0, NOW(), NOW())");
                $this->db->bind(':subscription_id', 'sub_' . bin2hex(random_bytes(12)));
                $this->db->bind(':tenant_id', $branchTenantId);
                $this->db->bind(':plan_key', $standalonePlanKey);
                $this->db->execute();
            }

            // Retain the old coverage row as history, but ensure it can no longer cover this tenant.
            $this->db->query("UPDATE network_branch_coverage
                              SET is_covered = 0, updated_at = NOW()
                              WHERE parent_tenant_id = :parent_id AND branch_tenant_id = :branch_id");
            $this->db->bind(':parent_id', $parentTenantId);
            $this->db->bind(':branch_id', $branchTenantId);
            $this->db->execute();

            // Detach the tenant itself. All users, members, events, finance, attendance,
            // invitations, files, and other tenant-scoped records retain the same tenant_id.
            // Promote the branch's own active administrator to organization owner.
            // The parent coordinator remains in the parent tenant and is not granted
            // implicit access to the newly independent organization.
            $standaloneAdminUserId = (string)$this->val($standaloneAdmin, 'user_id');
            $this->db->query("UPDATE tenants
                              SET parent_tenant_id = NULL,
                                  branch_billing_mode = 'independent',
                                  billing_owner_tenant_id = tenant_id,
                                  user_id = :admin_user_id,
                                  owner_user_id = :owner_user_id,
                                  updated_at = NOW()
                              WHERE tenant_id = :branch_id AND parent_tenant_id = :parent_id");
            $this->db->bind(':admin_user_id', $standaloneAdminUserId);
            $this->db->bind(':owner_user_id', $standaloneAdminUserId);
            $this->db->bind(':branch_id', $branchTenantId);
            $this->db->bind(':parent_id', $parentTenantId);
            $this->db->execute();
            if ($this->db->rowCount() !== 1) {
                throw new RuntimeException('The branch relationship changed during conversion. No changes were committed.');
            }

            $detachmentId = 'detach_' . bin2hex(random_bytes(10));
            $context = [
                'organization_name' => $this->val($branch, 'name'),
                'organization_slug' => $this->val($branch, 'slug'),
                'location' => $this->val($branch, 'location'),
                'contact_email' => $this->val($branch, 'contact_email'),
                'previous_parent_name' => $this->val($parent, 'name'),
                'previous_parent_slug' => $this->val($parent, 'slug'),
                'previous_billing_owner_tenant_id' => $this->val($branch, 'billing_owner_tenant_id'),
                'standalone_admin_user_id' => $standaloneAdminUserId,
                'subscription_was_present' => (bool)$subscription,
                'subscription_period_end' => $subscription ? $this->val($subscription, 'current_period_ends_at') : null,
                'tenant_data_moved' => false,
                'tenant_data_deleted' => false
            ];

            $this->db->query("INSERT INTO network_branch_detachments
                (detachment_id, parent_tenant_id, branch_tenant_id, previous_billing_mode,
                 standalone_plan_key, previous_plan_key, previous_subscription_status,
                 initiated_by_user_id, notes, preserved_context, detached_at)
                VALUES (:detachment_id, :parent_id, :branch_id, :previous_mode, :plan_key,
                        :previous_plan, :previous_status, :user_id, :notes, :context, NOW())");
            $this->db->bind(':detachment_id', $detachmentId);
            $this->db->bind(':parent_id', $parentTenantId);
            $this->db->bind(':branch_id', $branchTenantId);
            $this->db->bind(':previous_mode', $previousMode);
            $this->db->bind(':plan_key', $standalonePlanKey);
            $this->db->bind(':previous_plan', $previousPlanKey);
            $this->db->bind(':previous_status', $previousStatus);
            $this->db->bind(':user_id', $userId);
            $this->db->bind(':notes', $notes !== '' ? substr($notes, 0, 500) : null);
            $this->db->bind(':context', json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->db->execute();

            // Keep the billing-mode history consistent with the detachment event.
            $this->db->query("INSERT INTO network_branch_billing_changes
                (change_id, parent_tenant_id, branch_tenant_id, from_mode, to_mode,
                 billing_owner_tenant_id, changed_by_user_id, created_at)
                VALUES (:change_id, :parent_id, :branch_id, :from_mode, 'independent', :owner_id, :user_id, NOW())");
            $this->db->bind(':change_id', 'bchg_' . bin2hex(random_bytes(10)));
            $this->db->bind(':parent_id', $parentTenantId);
            $this->db->bind(':branch_id', $branchTenantId);
            $this->db->bind(':from_mode', $previousMode);
            $this->db->bind(':owner_id', $branchTenantId);
            $this->db->bind(':user_id', $userId);
            $this->db->execute();

            $this->db->commit();

            $standaloneStatus = $preserveExistingSubscription ? $previousStatus : 'expired';
            $hasActivePaidPeriod = $preserveExistingSubscription &&
                $standaloneStatus === 'active' && $paidUntil && strtotime($paidUntil) > time();
            $hasActiveTrial = $preserveExistingSubscription &&
                $standaloneStatus === 'trial' && $trialUntil && strtotime($trialUntil) > time();
            $requiresCheckout = !$hasActivePaidPeriod && !$hasActiveTrial;
            return [
                'detachment_id' => $detachmentId,
                'parent_tenant_id' => $parentTenantId,
                'tenant_id' => $branchTenantId,
                'organization_name' => $this->val($branch, 'name'),
                'organization_slug' => $this->val($branch, 'slug'),
                'administrator_user_id' => $standaloneAdminUserId,
                'administrator_name' => $this->val($standaloneAdmin, 'name'),
                'plan_key' => $standalonePlanKey,
                'monthly_price' => $standalonePlanKey === 'growth' ? 3000 : 1500,
                'subscription_status' => $standaloneStatus,
                'requires_checkout' => $requiresCheckout,
                'preserved' => [
                    'tenant_id_unchanged' => true,
                    'members_events_finance_attendance_and_other_tenant_records' => true,
                    'historical_parent_relationship' => true,
                    'payment_references_and_paid_through_dates' => (bool)$subscription
                ],
                'message' => $requiresCheckout
                    ? 'Branch converted into a standalone organization. Its existing data and history are preserved. Complete the standalone subscription checkout to restore paid access.'
                    : 'Branch converted into a standalone organization. Its data, existing subscription state, payment references, and paid-through dates are preserved.'
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Get network billing dashboard summary for parent network coordinator/administrator.
     */
    public function getNetworkBillingSummary($parentTenantId)
    {
        $parentTenantId = trim((string)$parentTenantId);

        // 1. Parent subscription
        $parentSub = $this->getSubscriptionStatus($parentTenantId);

        // 2. Billing mode setting
        $this->db->query("SELECT * FROM network_billing_settings WHERE parent_tenant_id = :parent_id LIMIT 1");
        $this->db->bind(':parent_id', $parentTenantId);
        $settings = $this->db->single();
        $billingMode = $settings ? $this->val($settings, 'billing_mode', 'centralized') : 'centralized';

        // 3. Child branches / fellowships under this network
        $this->db->query("
            SELECT t.tenant_id, t.name, t.slug, t.status AS tenant_status, t.location, t.contact_email, t.branch_billing_mode, t.billing_owner_tenant_id, nbc.is_covered, nbc.covered_since,
                   os.plan_key AS branch_plan_key, os.status AS branch_sub_status, os.current_period_ends_at AS branch_period_end
            FROM tenants t
            LEFT JOIN network_branch_coverage nbc
                ON nbc.parent_tenant_id = :parent_id_coverage AND nbc.branch_tenant_id = t.tenant_id
            LEFT JOIN organization_subscriptions os
                ON os.tenant_id = t.tenant_id
            WHERE t.parent_tenant_id = :parent_id_children
            ORDER BY t.name ASC
        ");
        $this->db->bind(':parent_id_coverage', $parentTenantId);
        $this->db->bind(':parent_id_children', $parentTenantId);
        $branches = $this->db->resultSet() ?: [];

        $branchList = [];
        $coveredCount = 0;
        foreach ($branches as $branch) {
            $branchMode = $this->val($branch, 'branch_billing_mode')
                ?: (($billingMode === 'independent') ? 'independent' : 'parent');
            $rawIsCovered = $this->val($branch, 'is_covered');
            $isCovered = $branchMode === 'parent' && ($rawIsCovered !== null ? (bool)$rawIsCovered : true);
            if ($isCovered) {
                $coveredCount++;
            }

            $branchPlanKey = $this->val($branch, 'branch_plan_key', 'starter');
            $branchSubStatus = $this->val($branch, 'branch_sub_status', 'trial');

            $branchList[] = [
                'tenant_id' => $this->val($branch, 'tenant_id'),
                'name' => $this->val($branch, 'name', 'Branch'),
                'slug' => $this->val($branch, 'slug', ''),
                'location' => $this->val($branch, 'location'),
                'contact_email' => $this->val($branch, 'contact_email'),
                'tenant_status' => $this->val($branch, 'tenant_status', 'active'),
                'is_covered' => $isCovered,
                'responsible_payer' => ($branchMode === 'parent') ? 'parent_network' : 'independent_branch',
                'billing_mode' => $branchMode,
                'branch_subscription' => [
                    'plan_key' => $branchPlanKey ?: 'starter',
                    'status' => ($branchMode === 'parent') ? (!empty($parentSub['is_active']) ? 'covered' : 'expired') : ($branchSubStatus ?: 'trial'),
                    'renewal_date' => $this->val($branch, 'branch_period_end')
                ]
            ];
        }

        // Network plan allowances
        $networkPlan = $this->getPlan($parentSub['plan_key'] ?? 'starter');
        $branchLimit = $networkPlan ? ($networkPlan['additional_branch_limit'] ?? null) : 3;
        $memberLimit = $networkPlan ? $networkPlan['member_limit'] : null;
        $remainingBranchAllowance = $branchLimit === null
            ? null
            : max(0, (int)$branchLimit - $coveredCount);

        return [
            'parent_tenant_id' => $parentTenantId,
            'billing_mode' => $billingMode,
            'parent_subscription' => $parentSub,
            'network_allowance' => [
                'branch_limit' => $branchLimit,
                'member_limit' => $memberLimit,
                'branches_covered' => $coveredCount,
                'total_network_branches' => count($branchList),
                'remaining_branch_allowance' => $remainingBranchAllowance
            ],
            'branches' => $branchList
        ];
    }

    /**
     * Preview consequences and calculations for switching billing modes.
     */
    public function previewModeTransition($parentTenantId, $targetMode)
    {
        $targetMode = strtolower(trim((string)$targetMode));
        if (!in_array($targetMode, ['centralized', 'independent'], true)) {
            throw new InvalidArgumentException("Invalid target billing mode: {$targetMode}");
        }

        $summary = $this->getNetworkBillingSummary($parentTenantId);
        $currentMode = $summary['billing_mode'];

        if ($targetMode === 'centralized') {
            $consequences = [
                'summary' => 'Centralized billing consolidates all covered branch billing under the parent network subscription.',
                'parent_responsibility' => 'The parent organization pays for the network plan covering all included branches.',
                'branch_responsibility' => 'Branch administrators will not be independently charged for covered branches.',
                'double_billing_protection' => 'Independent branch invoices are halted. Existing branch subscription and payment histories are completely preserved.',
                'effective_date' => 'Immediate upon confirmation.'
            ];
        } else {
            $consequences = [
                'summary' => 'Independent billing requires each branch to subscribe and pay for its own Gatherly plan.',
                'parent_responsibility' => 'Parent organization retains network coordination, analytics, and reporting features.',
                'branch_responsibility' => 'Each branch becomes responsible for its own subscription upon expiry of current period.',
                'double_billing_protection' => 'No instant cut-off. Branches retain current coverage until active billing period ends, then transition to self-pay.',
                'effective_date' => 'Immediate policy change; branch billing cycles begin at next renewal boundary.'
            ];
        }

        if ($currentMode === $targetMode) {
            return [
                'is_noop' => true,
                'current_mode' => $currentMode,
                'target_mode' => $targetMode,
                'consequences' => $consequences,
                'message' => "The network is already configured for {$targetMode} billing.",
                'affected_branches_count' => count($summary['branches']),
                'affected_branches' => $summary['branches'],
                'parent_plan' => $summary['parent_subscription']['plan_name'],
                'requires_confirmation' => false
            ];
        }

        $affectedBranches = $summary['branches'];
        $parentSub = $summary['parent_subscription'];

        if ($targetMode === 'centralized') {
            $consequences = [
                'summary' => 'Centralized billing will consolidate all covered branch billing under the parent network subscription.',
                'parent_responsibility' => 'The parent organization pays for the network plan covering all included branches.',
                'branch_responsibility' => 'Branch administrators will no longer be independently charged for branches covered by the centralized subscription.',
                'double_billing_protection' => 'Independent branch invoices are halted. Existing branch subscription and payment histories are completely preserved.',
                'effective_date' => 'Immediate upon confirmation.'
            ];
        } else {
            $consequences = [
                'summary' => 'Independent billing requires each branch to subscribe and pay for its own Gatherly plan.',
                'parent_responsibility' => 'Parent organization retains network coordination, analytics, and reporting features.',
                'branch_responsibility' => 'Each branch becomes responsible for its own subscription upon expiry of current period.',
                'double_billing_protection' => 'No instant cut-off. Branches retain current coverage until active billing period ends, then transition to self-pay.',
                'effective_date' => 'Immediate policy change; branch billing cycles begin at next renewal boundary.'
            ];
        }

        return [
            'is_noop' => false,
            'current_mode' => $currentMode,
            'target_mode' => $targetMode,
            'consequences' => $consequences,
            'affected_branches_count' => count($affectedBranches),
            'affected_branches' => $affectedBranches,
            'parent_plan' => $parentSub['plan_name'],
            'requires_confirmation' => true
        ];
    }

    /**
     * Commit confirmed billing mode transition.
     */
    public function confirmModeTransition($parentTenantId, $userId, $targetMode, $notes = '')
    {
        $targetMode = strtolower(trim((string)$targetMode));
        if (!in_array($targetMode, ['centralized', 'independent'], true)) {
            throw new InvalidArgumentException("Invalid target billing mode: {$targetMode}");
        }

        $summary = $this->getNetworkBillingSummary($parentTenantId);
        $currentMode = $summary['billing_mode'];

        if ($currentMode === $targetMode) {
            return ['status' => true, 'billing_mode' => $targetMode, 'message' => 'Mode already set'];
        }

        if ($targetMode === 'centralized') {
            foreach ($summary['branches'] as $branch) {
                $this->db->query("SELECT status, current_period_ends_at FROM organization_subscriptions WHERE tenant_id = :branch_id LIMIT 1");
                $this->db->bind(':branch_id', $branch['tenant_id']);
                $branchSubscription = $this->db->single();
                $paidUntil = $this->val($branchSubscription, 'current_period_ends_at');
                if (
                    $branchSubscription &&
                    $this->val($branchSubscription, 'status') === 'active' &&
                    $paidUntil &&
                    strtotime($paidUntil) > time()
                ) {
                    throw new RuntimeException("Cannot switch the entire network to parent billing while {$branch['name']} has an active paid period until {$paidUntil}. Change that branch individually after its paid period ends.");
                }
            }
        }

        $transitionId = 'trans_' . bin2hex(random_bytes(10));
        $effectiveDate = date('Y-m-d H:i:s');

        try {
            $this->db->beginTransaction();

            // 1. Update or Insert network_billing_settings
            $this->db->query("
                INSERT INTO network_billing_settings (parent_tenant_id, billing_mode, notes, updated_by_user_id, created_at, updated_at)
                VALUES (:parent_id, :mode, :notes, :user_id, NOW(), NOW())
                ON DUPLICATE KEY UPDATE
                    billing_mode = VALUES(billing_mode),
                    notes = VALUES(notes),
                    updated_by_user_id = VALUES(updated_by_user_id),
                    updated_at = NOW()
            ");
            $this->db->bind(':parent_id', $parentTenantId);
            $this->db->bind(':mode', $targetMode);
            $this->db->bind(':notes', trim((string)$notes));
            $this->db->bind(':user_id', $userId);
            $this->db->execute();

            // 2. Update network_branch_coverage for all child branches
            $isCoveredValue = ($targetMode === 'centralized') ? 1 : 0;
            foreach ($summary['branches'] as $b) {
                $this->db->query("
                    INSERT INTO network_branch_coverage (parent_tenant_id, branch_tenant_id, is_covered, covered_since, created_at, updated_at)
                    VALUES (:parent_id, :branch_id, :is_covered, NOW(), NOW(), NOW())
                    ON DUPLICATE KEY UPDATE
                        is_covered = VALUES(is_covered),
                        updated_at = NOW()
                ");
                $this->db->bind(':parent_id', $parentTenantId);
                $this->db->bind(':branch_id', $b['tenant_id']);
                $this->db->bind(':is_covered', $isCoveredValue);
                $this->db->execute();
            }

            $this->db->query("
                UPDATE tenants
                SET branch_billing_mode = :branch_mode,
                    billing_owner_tenant_id = CASE WHEN :owner_mode = 'parent' THEN :parent_id_owner ELSE tenant_id END
                WHERE parent_tenant_id = :parent_id_where
            ");
            $this->db->bind(':branch_mode', $targetMode === 'centralized' ? 'parent' : 'independent');
            $this->db->bind(':owner_mode', $targetMode === 'centralized' ? 'parent' : 'independent');
            $this->db->bind(':parent_id_owner', $parentTenantId);
            $this->db->bind(':parent_id_where', $parentTenantId);
            $this->db->execute();
            // 3. Record Audit Transition
            $this->db->query("
                INSERT INTO network_billing_transitions (
                    transition_id, parent_tenant_id, from_mode, to_mode, initiated_by_user_id,
                    effective_date, consequences_acknowledged, details, created_at
                ) VALUES (
                    :trans_id, :parent_id, :from_mode, :to_mode, :user_id,
                    :eff_date, 1, :details, NOW()
                )
            ");
            $this->db->bind(':trans_id', $transitionId);
            $this->db->bind(':parent_id', $parentTenantId);
            $this->db->bind(':from_mode', $currentMode);
            $this->db->bind(':to_mode', $targetMode);
            $this->db->bind(':user_id', $userId);
            $this->db->bind(':eff_date', $effectiveDate);
            $this->db->bind(':details', json_encode([
                'branches_affected' => count($summary['branches']),
                'notes' => $notes
            ]));
            $this->db->execute();

            $this->db->commit();

            return [
                'status' => true,
                'transition_id' => $transitionId,
                'billing_mode' => $targetMode,
                'effective_date' => $effectiveDate,
                'message' => "Successfully transitioned to {$targetMode} network billing."
            ];
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('BillingService transition error: ' . $e->getMessage());
            throw new RuntimeException('Failed to commit billing mode transition: ' . $e->getMessage());
        }
    }

    /**
     * Verify VPay webhook JWT token.
     * Decodes header token and verifies secret matches VPAY_SECRET_KEY.
     */
    public function verifyVPayJwtSecret($jwtToken)
    {
        $configuredSecret = defined('VPAY_SECRET_KEY') ? trim((string)VPAY_SECRET_KEY) : '';
        if ($configuredSecret === '') {
            error_log('VPAY_SECRET_KEY is not configured on the backend');
            return false;
        }

        $parts = explode('.', trim((string)$jwtToken));
        if (count($parts) !== 3) {
            return false;
        }

        $payloadB64 = $parts[1];
        // URL-safe base64 decode
        $remainder = strlen($payloadB64) % 4;
        if ($remainder) {
            $payloadB64 .= str_repeat('=', 4 - $remainder);
        }
        $payloadJson = base64_decode(strtr($payloadB64, '-_', '+/'));
        if ($payloadJson === false) {
            return false;
        }

        $payload = json_decode($payloadJson, true);
        if (!is_array($payload) || !isset($payload['secret'])) {
            return false;
        }

        // Strict time-constant string comparison
        return hash_equals($configuredSecret, (string)$payload['secret']);
    }

    private function findHeader($headers, $targetName)
    {
        $target = strtolower($targetName);
        foreach ($headers as $key => $value) {
            if (strtolower($key) === $target) {
                return is_array($value) ? $value[0] : $value;
            }
        }
        return null;
    }

    private function recordWebhookEvent($eventId, $gateway, $type, $txRef, $hash, $payload, $processed, $error = null)
    {
        try {
            $this->db->query("
                INSERT INTO webhook_events (
                    event_id, gateway, event_type, transaction_ref, payload_hash, payload,
                    processed, processed_at, error_message, created_at
                ) VALUES (
                    :event_id, :gateway, :event_type, :tx_ref, :hash, :payload,
                    :processed, NOW(), :error, NOW()
                )
                ON DUPLICATE KEY UPDATE
                    processed = VALUES(processed),
                    processed_at = NOW(),
                    error_message = VALUES(error_message)
            ");
            $this->db->bind(':event_id', $eventId);
            $this->db->bind(':gateway', $gateway);
            $this->db->bind(':event_type', $type);
            $this->db->bind(':tx_ref', $txRef);
            $this->db->bind(':hash', $hash);
            $this->db->bind(':payload', json_encode($this->sanitizePayloadForAudit($payload)));
            $this->db->bind(':processed', (int)$processed);
            $this->db->bind(':error', $error);
            $this->db->execute();
        } catch (Throwable $e) {
            error_log('Failed to record webhook event: ' . $e->getMessage());
        }
    }

    private function sanitizePayloadForAudit(array $payload)
    {
        $sensitiveKeys = ['secret', 'key', 'password', 'token', 'authorization', 'card_number', 'cvv'];
        $clean = [];
        foreach ($payload as $key => $val) {
            if (in_array(strtolower($key), $sensitiveKeys, true)) {
                $clean[$key] = '[REDACTED]';
            } else {
                $clean[$key] = $val;
            }
        }
        return $clean;
    }

    private function formatPlan($row)
    {
        $rawFeatures = $this->val($row, 'features');
        $features = is_string($rawFeatures) ? json_decode($rawFeatures, true) : ($rawFeatures ?: []);
        $monthlyPrice = (float)$this->val($row, 'monthly_price', 0.0);
        $discountPercent = (float)$this->val($row, 'annual_discount_percentage', 12.0);
        $annualPrice = (float)$this->val($row, 'annual_price', 0.0);

        if ($annualPrice <= 0.0) {
            $annualPrice = (float)round($monthlyPrice * 12 * (1 - ($discountPercent / 100)));
        }

        $planKey = $this->val($row, 'plan_key', 'starter');
        $rawBranchLimit = $this->val($row, 'branch_limit');
        $branchLimit = $rawBranchLimit === null ? null : (int)$rawBranchLimit;
        $rawAdditionalBranchLimit = $this->val($row, 'additional_branch_limit');
        $additionalBranchLimit = $rawAdditionalBranchLimit === null
            ? null
            : (int)$rawAdditionalBranchLimit;

        $category = $this->val($row, 'category');
        if (!$category) {
            $category = strpos($planKey, 'branch_') === 0
                ? 'branch'
                : ((strpos($planKey, 'network') !== false) ? 'network' : 'individual');
        }
        $memberLimit = 100;
        if (is_object($row) && property_exists($row, 'member_limit')) {
            $memberLimit = $row->member_limit;
        } elseif (is_array($row) && array_key_exists('member_limit', $row)) {
            $memberLimit = $row['member_limit'];
        }

        return [
            'plan_key' => $planKey,
            'name' => $this->val($row, 'name', 'Starter'),
            'category' => $category,
            'description' => $this->val($row, 'description', ''),
            'monthly_price' => $monthlyPrice,
            'annual_price' => $annualPrice,
            'annual_discount_percentage' => $discountPercent,
            'member_limit' => $memberLimit === null ? null : (int)$memberLimit,
            'additional_branch_limit' => $additionalBranchLimit,
            'branch_limit' => $branchLimit,
            'features' => $features,
            'email_automated_limit' => $this->val($row, 'email_automated_limit') !== null ? (int)$this->val($row, 'email_automated_limit') : ($planKey === 'starter' ? 200 : null),
            'bulk_email_enabled' => !empty($this->val($row, 'bulk_email_enabled')) || in_array($planKey, ['growth', 'advanced', 'network', 'network_essential', 'network_growth', 'network_enterprise'], true),
            'is_available_for_checkout' => (bool)$this->val($row, 'is_available_for_checkout', true),
            'is_active' => (bool)$this->val($row, 'is_active', true)
        ];
    }

        private function val($row, $key, $default = null)
    {
        if (is_object($row)) {
            return isset($row->{$key}) ? $row->{$key} : $default;
        }
        if (is_array($row)) {
            return isset($row[$key]) ? $row[$key] : $default;
        }
        return $default;
    }

private function getHardcodedFallbackPlans()
    {
        $features = [
            'All Gatherly features included',
            'Unlimited members',
            'Attendance, events and follow-up management',
            'Finance, reports and communications'
        ];

        return [
            [
                'plan_key' => 'starter',
                'name' => 'Starter',
                'category' => 'individual',
                'description' => 'For a single fellowship or church organization.',
                'monthly_price' => 1500.00,
                'annual_price' => 15840.00,
                'annual_discount_percentage' => 12.00,
                'member_limit' => null,
                'additional_branch_limit' => 0,
                'branch_limit' => 1,
                'email_automated_limit' => null,
                'bulk_email_enabled' => true,
                'is_available_for_checkout' => true,
                'features' => array_merge($features, ['Main organization workspace', 'No additional parent-funded branches included']),
                'is_active' => true
            ],
            [
                'plan_key' => 'growth',
                'name' => 'Growth',
                'category' => 'individual',
                'description' => 'For a single growing church or fellowship workspace with Unlimited members. Branch creation is not included.',
                'monthly_price' => 3000.00,
                'annual_price' => 31680.00,
                'annual_discount_percentage' => 12.00,
                'member_limit' => null,
                'additional_branch_limit' => 0,
                'branch_limit' => 1,
                'email_automated_limit' => null,
                'bulk_email_enabled' => true,
                'is_available_for_checkout' => true,
                'features' => array_merge($features, ['Main organization workspace', 'No branch creation on this plan']),
                'is_active' => true
            ],
            [
                'plan_key' => 'network',
                'name' => 'Enterprise',
                'category' => 'network',
                'description' => 'For churches and fellowships that need unlimited branches with parent-funded or independently billed arrangements.',
                'monthly_price' => 5000.00,
                'annual_price' => 52800.00,
                'annual_discount_percentage' => 12.00,
                'member_limit' => null,
                'additional_branch_limit' => null,
                'branch_limit' => null,
                'email_automated_limit' => null,
                'bulk_email_enabled' => true,
                'is_available_for_checkout' => true,
                'features' => array_merge($features, ['Main organization workspace', 'Unlimited branches', 'No additional per-branch fee charged to the parent', 'Each branch can be parent-funded or independently subscribed at NGN 1,500 or NGN 3,000', 'Network-wide coordination and reporting']),
                'is_active' => true
            ]
,
            [
                'plan_key' => 'branch_starter',
                'name' => 'Branch Starter',
                'category' => 'branch',
                'description' => 'Starter subscription for an independently billed branch.',
                'monthly_price' => 1500.00,
                'annual_price' => 15840.00,
                'annual_discount_percentage' => 12.00,
                'member_limit' => null,
                'additional_branch_limit' => 0,
                'branch_limit' => 1,
                'email_automated_limit' => null,
                'bulk_email_enabled' => true,
                'is_available_for_checkout' => true,
                'features' => array_merge($features, ['Independent branch workspace', 'No child branches']),
                'is_active' => true
            ],
            [
                'plan_key' => 'branch_growth',
                'name' => 'Branch Growth',
                'category' => 'branch',
                'description' => 'Growth subscription for an independently billed branch.',
                'monthly_price' => 3000.00,
                'annual_price' => 31680.00,
                'annual_discount_percentage' => 12.00,
                'member_limit' => null,
                'additional_branch_limit' => 0,
                'branch_limit' => 1,
                'email_automated_limit' => null,
                'bulk_email_enabled' => true,
                'is_available_for_checkout' => true,
                'features' => array_merge($features, ['Independent branch workspace', 'Expanded branch capabilities', 'No child branches']),
                'is_active' => true
            ]        ];
    }
}
