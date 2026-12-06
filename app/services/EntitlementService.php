<?php

require_once __DIR__ . '/BillingService.php';

class EntitlementService
{
    private $db;
    private $billingService;

    public function __construct($db = null, $billingService = null)
    {
        $this->db = $db ?: new Database();
        $this->billingService = $billingService ?: new BillingService($this->db);
    }

    /**
     * Get authoritative plan entitlements and current usage for a tenant.
     * Sourced from subscription plan and any approved custom enterprise entitlement.
     *
     * @param string $tenantId
     * @return array
     */
    public function getEntitlements($tenantId, ?array $knownSubscriptionStatus = null)
    {
        $tenantId = trim((string)$tenantId);
        if ($tenantId === '') {
            throw new InvalidArgumentException('Tenant ID is required');
        }

        $subscriptionStatus = $knownSubscriptionStatus ?: $this->billingService->getSubscriptionStatus($tenantId, false);
        $planKey = $subscriptionStatus['plan_key'] ?? 'starter';
        $plan = $this->billingService->getPlan($planKey) ?: $this->billingService->getPlan('starter');

        $isNetworkCovered = $subscriptionStatus['is_covered_by_network'] ?? false;
        $isNetworkParent = in_array($plan['category'] ?? 'individual', ['network'], true) || 
                           strpos($plan['plan_key'], 'network') !== false;

        // Count current additional branches for this tenant
        $currentBranches = $this->countAdditionalBranches($tenantId, $isNetworkParent);

        // Count current members for this tenant
        $currentMembers = $this->countMembers($tenantId, $isNetworkParent);

        // Check for active custom enterprise entitlement
        $customEntitlement = $this->getCustomEnterpriseEntitlement($tenantId);
        $includedBranches = array_key_exists('additional_branch_limit', $plan) && $plan['additional_branch_limit'] !== null ? (int)$plan['additional_branch_limit'] : null;
        $customBranches = ($customEntitlement && isset($customEntitlement['custom_additional_branch_limit'])) ? (int)$customEntitlement['custom_additional_branch_limit'] : null;

        // Effective additional branch allowance: custom enterprise entitlement overrides plan limit
        $effectiveBranches = $customBranches !== null ? ($includedBranches === null ? $customBranches : max($includedBranches, $customBranches)) : $includedBranches;

        $includedMembers = array_key_exists('member_limit', $plan)
            ? ($plan['member_limit'] === null ? null : (int)$plan['member_limit'])
            : 100;
        $customMembers = ($customEntitlement && !empty($customEntitlement['custom_member_limit'])) 
            ? (int)$customEntitlement['custom_member_limit'] 
            : null;
        $effectiveMembers = $this->resolveMemberLimit($includedMembers, $customMembers);

        $isExpired = ($subscriptionStatus['status'] ?? '') === 'expired' || !empty($subscriptionStatus['is_expired']);
        $canCreateBranch = !$isExpired && ($effectiveBranches === null || $currentBranches < $effectiveBranches);
        $canAddMember = !$isExpired && ($effectiveMembers === null || $currentMembers < $effectiveMembers);
        $isOverLimit = $effectiveBranches !== null && ($currentBranches > $effectiveBranches);

        $upgradeRecommendation = null;
        $requiresEnterpriseContact = false;
        $emailAutomatedLimit = array_key_exists('email_automated_limit', $plan)
            ? ($plan['email_automated_limit'] === null ? null : (int) $plan['email_automated_limit'])
            : null;

        if (in_array($plan['plan_key'], ['starter', 'growth'], true)) {
            $upgradeRecommendation = [
                'target_plans' => ['network'],
                'message' => 'Branch creation is available only on the ₦5,000 Enterprise parent plan. Upgrade to Enterprise to create branches; each branch subscribes separately.'
            ];
        } elseif ($effectiveBranches !== null && $currentBranches >= $effectiveBranches) {
            if ($plan['plan_key'] === 'network' && $effectiveBranches >= 3) {
                $requiresEnterpriseContact = true;
                $upgradeRecommendation = [
                    'target_plans' => ['enterprise_custom'],
                    'message' => "You have reached your allowance of {$effectiveBranches} additional branches on the {$plan['name']} plan. Contact enterprise support to expand your branch allowance beyond 20 branches."
                ];
            } else {
                $upgradeRecommendation = [
                    'target_plans' => $isNetworkParent ? ['network'] : ['network'],
                    'message' => "You have reached your limit of {$effectiveBranches} additional branches on the {$plan['name']} plan. Upgrade to add more branches."
                ];
            }
        }

        return [
            'tenant_id' => $tenantId,
            'plan_key' => $plan['plan_key'],
            'plan_name' => $plan['name'],
            'category' => $plan['category'] ?? 'individual',
            'subscription_status' => $subscriptionStatus['status'] ?? 'trial',
            'is_covered_by_network' => $isNetworkCovered,
            'is_network_parent' => $isNetworkParent,
            'is_custom_enterprise' => ($customBranches !== null),
            'included_additional_branches' => $includedBranches,
            'custom_additional_branches' => $customBranches,
            'effective_additional_branches' => $effectiveBranches,
            'additional_branches' => [
                'current' => $currentBranches,
                'limit' => $effectiveBranches,
                'included_limit' => $includedBranches,
                'custom_limit' => $customBranches,
                'remaining' => $effectiveBranches === null ? null : max(0, $effectiveBranches - $currentBranches),
                'can_create' => $canCreateBranch,
                'is_over_limit' => $isOverLimit
            ],
            'members' => [
                'current' => $currentMembers,
                'limit' => $effectiveMembers,
                'included_limit' => $includedMembers,
                'custom_limit' => $customMembers,
                'remaining' => $effectiveMembers === null ? null : max(0, $effectiveMembers - $currentMembers),
                'can_add' => $canAddMember
            ],
            'email_automated_limit' => $emailAutomatedLimit,
            'email_automated_current' => $this->countMonthlyAutomatedEmails($tenantId),
            'bulk_email_enabled' => !empty($plan['bulk_email_enabled']),
            'features' => $plan['features'] ?? [],
            'upgrade_recommendation' => $upgradeRecommendation,
            'requires_enterprise_contact' => $requiresEnterpriseContact
        ];
    }

    private function resolveMemberLimit(?int $includedLimit, ?int $customLimit): ?int
    {
        if ($includedLimit === null) {
            return null;
        }

        return $customLimit === null ? $includedLimit : max($includedLimit, $customLimit);
    }

    /**
     * Assert that tenant is entitled to create an additional branch.
     * Throws an exception or returns false if unauthorized.
     *
     * @param string $tenantId
     * @throws Exception
     */
    public function assertCanCreateBranch($tenantId)
    {
        $entitlements = $this->getEntitlements($tenantId);

        if (($entitlements['subscription_status'] ?? 'trial') === 'expired') {
            throw new Exception(
                'Your Gatherly subscription has expired. Please renew your subscription to manage branches.',
                402
            );
        }

        if (in_array($entitlements['plan_key'], ['starter', 'growth'], true)) {
            throw new Exception(
                'Only the ₦5,000 Enterprise parent-church plan can create branches. Each branch must maintain its own separate subscription.',
                403
            );
        }

        $current = $entitlements['additional_branches']['current'];
        $limit = $entitlements['additional_branches']['limit'];

        if ($limit !== null && $current >= $limit) {
            if ($entitlements['plan_key'] === 'network' && empty($entitlements['custom_additional_branches'])) {
                throw new Exception(
                    "Your Network plan includes {$limit} additional parent-funded branches. Set another branch to independent billing or contact Gatherly to discuss additional branch capacity.",
                    403
                );
            }

            throw new Exception(
                "Your {$entitlements['plan_name']} plan has reached its limit of {$limit} additional branches ({$current}/{$limit} used). Please upgrade your subscription or request a custom enterprise branch allowance to create more branches.",
                403
            );
        }

        return true;
    }

    /**
     * Assert that tenant is entitled to add another member.
     * Throws an exception or returns false if unauthorized.
     *
     * @param string $tenantId
     * @throws Exception
     */
    public function assertCanAddMember($tenantId)
    {
        $entitlements = $this->getEntitlements($tenantId);

        if (($entitlements['subscription_status'] ?? 'trial') === 'expired') {
            throw new Exception(
                'Your Gatherly subscription has expired. Please renew your subscription to add new members.',
                402
            );
        }

        $current = $entitlements['members']['current'];
        $limit = $entitlements['members']['limit'];

        if ($limit !== null && $current >= $limit) {
            throw new Exception(
                "Your {$entitlements['plan_name']} plan has reached its limit of {$limit} members ({$current}/{$limit} members enrolled). Please upgrade your subscription to add more members.",
                403
            );
        }

        return true;
    }

    /**
     * Retrieve approved custom enterprise entitlement record if exists.
     *
     * @param string $tenantId
     * @return array|null
     */
    public function getCustomEnterpriseEntitlement($tenantId)
    {
        try {
            $this->db->query("SELECT * FROM custom_enterprise_entitlements WHERE tenant_id = :tenant_id AND is_active = 1 LIMIT 1");
            $this->db->bind(':tenant_id', $tenantId);
            $row = $this->db->single();
            if ($row) {
                return (array)$row;
            }
        } catch (Throwable $e) {
            // Table may not yet exist in unmigrated environment
        }
        return null;
    }

    /**
     * Grant or update custom enterprise branch entitlement (Auditable Platform Admin Action).
     *
     * @param string $tenantId
     * @param int $customAdditionalBranches
     * @param string $approvedByUserId
     * @param string|null $notes
     * @param int|null $customMemberLimit
     * @return bool
     */
    public function setCustomEnterpriseEntitlement($tenantId, $customAdditionalBranches, $approvedByUserId, $notes = null, $memberLimit = null)
    {
        $tenantId = trim((string)$tenantId);
        $customAdditionalBranches = (int)$customAdditionalBranches;
        $approvedByUserId = trim((string)$approvedByUserId);

        if ($tenantId === '') {
            throw new InvalidArgumentException('Tenant ID is required');
        }
        if ($customAdditionalBranches < 1) {
            throw new InvalidArgumentException('Custom additional branch allowance must be at least 1');
        }
        if ($approvedByUserId === '') {
            throw new InvalidArgumentException('Approving user ID is required');
        }

        $entId = 'ent_cust_' . bin2hex(random_bytes(12));

        $this->db->query("
            INSERT INTO custom_enterprise_entitlements (
                entitlement_id, tenant_id, custom_additional_branch_limit,
                custom_member_limit, approved_by_user_id, notes, is_active,
                created_at, updated_at
            ) VALUES (
                :ent_id, :tenant_id, :branches,
                :members, :approver, :notes, 1,
                NOW(), NOW()
            )
            ON DUPLICATE KEY UPDATE
                custom_additional_branch_limit = VALUES(custom_additional_branch_limit),
                custom_member_limit = VALUES(custom_member_limit),
                approved_by_user_id = VALUES(approved_by_user_id),
                notes = VALUES(notes),
                is_active = 1,
                updated_at = NOW()
        ");

        $this->db->bind(':ent_id', $entId);
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':branches', $customAdditionalBranches);
        $this->db->bind(':members', $memberLimit ? (int)$memberLimit : null);
        $this->db->bind(':approver', $approvedByUserId);
        $this->db->bind(':notes', $notes ?: 'Approved custom enterprise entitlement');

        return $this->db->execute();
    }

    /**
     * Count active additional branches.
     */
    public function assertCanSendAutomatedEmail($tenantId, $count = 1)
    {
        $entitlements = $this->getEntitlements($tenantId);

        if (($entitlements['subscription_status'] ?? 'trial') === 'expired') {
            throw new Exception(
                'Your Gatherly subscription has expired. Please renew your subscription to send automated emails.',
                402
            );
        }

        $limit = $entitlements['email_automated_limit'] ?? null;
        if ($limit === null) {
            return true; // Unlimited automated emails under fair use
        }

        $used = $this->countMonthlyAutomatedEmails($tenantId);
        if (($used + $count) > $limit) {
            throw new Exception(
                "Your {$entitlements['plan_name']} plan includes {$limit} automated emails per month ({$used}/{$limit} used this month). Please upgrade to Growth for unlimited automated emails.",
                403
            );
        }

        return true;
    }

    public function assertCanSendBulkEmail($tenantId)
    {
        $entitlements = $this->getEntitlements($tenantId);

        if (($entitlements['subscription_status'] ?? 'trial') === 'expired') {
            throw new Exception(
                'Your Gatherly subscription has expired. Please renew your subscription to send bulk email campaigns.',
                402
            );
        }

        if (empty($entitlements['bulk_email_enabled'])) {
            throw new Exception(
                "Your {$entitlements['plan_name']} plan does not support bulk email campaigns. All Gatherly plans include bulk email; contact support if this feature is unavailable.",
                403
            );
        }

        return true;
    }

    public function countMonthlyAutomatedEmails($tenantId, ?string $period = null): int
    {
        $period = $period ?: date('Y-m');
        try {
            $this->db->query("
                SELECT SUM(recipient_count) as total
                FROM communication_usage_records
                WHERE tenant_id = :tenant_id 
                  AND usage_period = :period 
                  AND channel = 'email'
                  AND dispatch_status = 'dispatched'
            ");
            $this->db->bind(':tenant_id', $tenantId);
            $this->db->bind(':period', $period);
            $row = $this->db->single();
            if (is_object($row)) return (int)($row->total ?? 0);
            if (is_array($row)) return (int)($row['total'] ?? 0);
            return 0;
        } catch (Throwable $e) {
            return 0;
        }
    }

    private function countAdditionalBranches($tenantId, $isNetworkParent = false)
    {
        $this->db->query("SELECT COUNT(*) as cnt FROM branches WHERE tenant_id = :tenant_id AND status = 'active'");
        $this->db->bind(':tenant_id', $tenantId);
        $row = $this->db->single();
        if (is_object($row)) return (int)($row->cnt ?? 0);
        if (is_array($row)) return (int)($row['cnt'] ?? 0);
        return 0;
    }

    /**
     * Count active members.
     */
    private function countMembers($tenantId, $isNetworkParent = false)
    {
        $this->db->query("SELECT COUNT(*) as cnt FROM members WHERE tenant_id = :tenant_id AND status != 'deleted'");
        $this->db->bind(':tenant_id', $tenantId);
        $row = $this->db->single();
        if (is_object($row)) return (int)($row->cnt ?? 0);
        if (is_array($row)) return (int)($row['cnt'] ?? 0);
        return 0;
    }
}
