<?php

class CommunicationUsageService
{
    private $db;

    // Rates in NGN (Nigerian Naira)
    // Reflects Meta Cloud API rates + partner/infrastructure handling margins
    const RATE_WHATSAPP_UTILITY = 12.00;    // Meta ~$0.0067 USD (₦10.72) + infrastructure
    const RATE_WHATSAPP_MARKETING = 85.00;  // Meta ~$0.0516 USD (₦82.56) + infrastructure
    const RATE_WHATSAPP_SERVICE = 15.00;    // Free 1,000 service convos, then pass-through
    const RATE_SMS_PER_PAGE = 4.00;         // Nigerian DND/direct route standard SMS

    public function __construct($db = null)
    {
        $this->db = $db ?: new Database();
    }

    /**
     * Calculate transparent estimated campaign cost prior to confirmation.
     *
     * @param string $channel 'whatsapp' or 'sms'
     * @param int $recipientCount
     * @param string $category 'utility' or 'marketing'
     * @return array
     */
    public function estimateCampaignCost(string $channel, int $recipientCount, string $category = 'utility'): array
    {
        $channel = strtolower(trim($channel));
        $category = strtolower(trim($category));
        $recipientCount = max(0, $recipientCount);

        if ($channel === 'whatsapp') {
            $unitRate = ($category === 'marketing') 
                ? self::RATE_WHATSAPP_MARKETING 
                : self::RATE_WHATSAPP_UTILITY;
        } elseif ($channel === 'sms') {
            $unitRate = self::RATE_SMS_PER_PAGE;
            $category = 'sms';
        } else {
            $unitRate = self::RATE_WHATSAPP_UTILITY;
            $channel = 'whatsapp';
        }

        $estimatedTotal = round($recipientCount * $unitRate, 2);

        return [
            'channel' => $channel,
            'category' => $category,
            'recipient_count' => $recipientCount,
            'estimated_unit_rate_ngn' => $unitRate,
            'estimated_total_cost_ngn' => $estimatedTotal,
            'currency' => 'NGN',
            'billing_model' => 'pay_as_you_go_invoicing',
            'notice' => 'Usage billing is tracked separately from subscription. Charges are billed via post-paid invoice upon commercial approval. No wallet top-ups or prepaid credits required.'
        ];
    }

    /**
     * Record a communication usage entry (pay-as-you-go tracking, NO WALLET).
     *
     * @param array $data
     * @return string usage_id
     */
    public function recordUsage(array $data): string
    {
        $usageId = 'comm_use_' . bin2hex(random_bytes(12));
        $tenantId = trim((string)($data['tenant_id'] ?? ''));
        $branchId = !empty($data['branch_id']) ? trim((string)$data['branch_id']) : null;
        $campaignId = !empty($data['campaign_id']) ? trim((string)$data['campaign_id']) : null;
        $messageId = !empty($data['message_id']) ? trim((string)$data['message_id']) : null;
        $channel = strtolower(trim((string)($data['channel'] ?? 'whatsapp')));
        $provider = trim((string)($data['provider'] ?? 'meta_cloud'));
        $providerMessageId = !empty($data['provider_message_id']) ? trim((string)$data['provider_message_id']) : null;
        $category = strtolower(trim((string)($data['message_category'] ?? 'utility')));
        $templateName = !empty($data['template_name']) ? trim((string)$data['template_name']) : null;
        $recipientPhone = !empty($data['recipient_phone']) ? trim((string)$data['recipient_phone']) : null;
        $recipientCount = max(1, (int)($data['recipient_count'] ?? 1));
        $dispatchStatus = in_array($data['dispatch_status'] ?? '', ['pending', 'dispatched', 'failed'], true) 
            ? $data['dispatch_status'] 
            : 'dispatched';
        $deliveryStatus = in_array($data['delivery_status'] ?? '', ['unknown', 'sent', 'delivered', 'read', 'failed'], true) 
            ? $data['delivery_status'] 
            : 'unknown';
        
        $estimatedCost = isset($data['estimated_cost']) 
            ? (float)$data['estimated_cost'] 
            : ($channel === 'sms' ? $recipientCount * self::RATE_SMS_PER_PAGE : $recipientCount * self::RATE_WHATSAPP_UTILITY);
        $actualCost = isset($data['actual_cost']) ? (float)$data['actual_cost'] : null;
        $period = date('Y-m');

        $this->db->query("
            INSERT INTO communication_usage_records (
                usage_id, tenant_id, branch_id, campaign_id, message_id,
                channel, provider, provider_message_id, message_category, template_name,
                recipient_phone, recipient_count, dispatch_status, delivery_status,
                estimated_cost, actual_cost, currency, usage_period, reconciliation_status,
                created_at, updated_at
            ) VALUES (
                :usage_id, :tenant_id, :branch_id, :campaign_id, :message_id,
                :channel, :provider, :provider_message_id, :category, :template_name,
                :recipient_phone, :recipient_count, :dispatch_status, :delivery_status,
                :estimated_cost, :actual_cost, 'NGN', :usage_period, 'unreconciled',
                NOW(), NOW()
            )
        ");

        $this->db->bind(':usage_id', $usageId);
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':branch_id', $branchId);
        $this->db->bind(':campaign_id', $campaignId);
        $this->db->bind(':message_id', $messageId);
        $this->db->bind(':channel', $channel);
        $this->db->bind(':provider', $provider);
        $this->db->bind(':provider_message_id', $providerMessageId);
        $this->db->bind(':category', $category);
        $this->db->bind(':template_name', $templateName);
        $this->db->bind(':recipient_phone', $recipientPhone);
        $this->db->bind(':recipient_count', $recipientCount);
        $this->db->bind(':dispatch_status', $dispatchStatus);
        $this->db->bind(':delivery_status', $deliveryStatus);
        $this->db->bind(':estimated_cost', $estimatedCost);
        $this->db->bind(':actual_cost', $actualCost);
        $this->db->bind(':usage_period', $period);
        $this->db->execute();

        return $usageId;
    }

    /**
     * Reconcile delivery status and actual billing from provider webhook.
     *
     * @param string $tenantId
     * @param string $providerMessageId
     * @param string $normalizedStatus
     * @param float|null $actualCost
     * @return bool
     */
    public function reconcileDelivery(string $tenantId, string $providerMessageId, string $normalizedStatus, ?float $actualCost = null): bool
    {
        $status = 'unknown';
        if (in_array($normalizedStatus, ['sent', 'delivered', 'read', 'failed'], true)) {
            $status = $normalizedStatus;
        }

        $sql = "UPDATE communication_usage_records 
                SET delivery_status = :status, 
                    reconciliation_status = 'reconciled',
                    updated_at = NOW()";

        if ($actualCost !== null) {
            $sql .= ", actual_cost = :actual_cost";
        }
        $sql .= " WHERE tenant_id = :tenant_id AND provider_message_id = :provider_msg_id";

        $this->db->query($sql);
        $this->db->bind(':status', $status);
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':provider_msg_id', $providerMessageId);
        if ($actualCost !== null) {
            $this->db->bind(':actual_cost', $actualCost);
        }

        return $this->db->execute();
    }

    /**
     * Get usage summary and statement for a tenant.
     *
     * @param string $tenantId
     * @param string|null $period e.g. '2026-10'
     * @return array
     */
    public function getUsageSummary(string $tenantId, ?string $period = null): array
    {
        $period = $period ?: date('Y-m');

        $this->db->query("
            SELECT 
                channel,
                COUNT(*) as total_dispatches,
                SUM(recipient_count) as total_recipients,
                SUM(estimated_cost) as total_estimated_cost,
                SUM(COALESCE(actual_cost, estimated_cost)) as total_actual_cost,
                SUM(CASE WHEN dispatch_status = 'failed' THEN 1 ELSE 0 END) as failed_dispatches
            FROM communication_usage_records
            WHERE tenant_id = :tenant_id AND usage_period = :period
            GROUP BY channel
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':period', $period);
        $channelRows = $this->db->resultSet() ?: [];

        // Recent usage list
        $this->db->query("
            SELECT usage_id, channel, message_category, template_name, recipient_count, 
                   dispatch_status, delivery_status, estimated_cost, actual_cost, created_at
            FROM communication_usage_records
            WHERE tenant_id = :tenant_id AND usage_period = :period
            ORDER BY created_at DESC
            LIMIT 50
        ");
        $this->db->bind(':tenant_id', $tenantId);
        $this->db->bind(':period', $period);
        $recentRecords = $this->db->resultSet() ?: [];

        $totalEstimated = 0.0;
        $totalActual = 0.0;
        $totalRecipients = 0;

        foreach ($channelRows as $row) {
            $est = (float)($row->total_estimated_cost ?? $row['total_estimated_cost'] ?? 0);
            $act = (float)($row->total_actual_cost ?? $row['total_actual_cost'] ?? 0);
            $rec = (int)($row->total_recipients ?? $row['total_recipients'] ?? 0);
            $totalEstimated += $est;
            $totalActual += $act;
            $totalRecipients += $rec;
        }

        return [
            'tenant_id' => $tenantId,
            'period' => $period,
            'billing_policy' => [
                'model' => 'pay_as_you_go_invoicing',
                'wallet_enabled' => false,
                'prepaid_credits' => false,
                'automatic_charges_authorized' => false,
                'statement_status' => 'accrued_unbilled'
            ],
            'summary' => [
                'total_recipients' => $totalRecipients,
                'total_estimated_cost_ngn' => round($totalEstimated, 2),
                'total_actual_cost_ngn' => round($totalActual, 2),
                'currency' => 'NGN'
            ],
            'channels' => $channelRows,
            'recent_records' => $recentRecords
        ];
    }
}
