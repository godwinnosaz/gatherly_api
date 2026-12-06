<?php

class Communication extends Controller
{
    private $commUsageService;

    public function __construct()
    {
        parent::__construct();
        require_once APPROOT . '/services/CommunicationUsageService.php';
        $this->commUsageService = new CommunicationUsageService($this->userModel->db ?? null);
    }

    /**
     * GET /api/communication/usage
     * Get communication usage statement, period summaries, and dispatch history.
     */
    public function usage()
    {
        $userData = $this->RouteProtecion();
        $period = isset($_GET['period']) ? trim((string)$_GET['period']) : date('Y-m');

        if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
            $period = date('Y-m');
        }

        $summary = $this->commUsageService->getUsageSummary($userData->tenant_id, $period);
        ResponseHelper::success('Communication usage retrieved successfully', $summary);
    }

    /**
     * POST /api/communication/estimate
     * Calculate transparent cost preview before confirming a campaign or message dispatch.
     */
    public function estimate()
    {
        $userData = $this->RouteProtecion();
        $data = $this->getData();

        $channel = trim((string)($data['channel'] ?? 'whatsapp'));
        $recipientCount = (int)($data['recipient_count'] ?? 1);
        $category = trim((string)($data['category'] ?? 'utility'));

        if ($recipientCount < 1) {
            ResponseHelper::error('Recipient count must be at least 1', 422);
        }

        $estimate = $this->commUsageService->estimateCampaignCost($channel, $recipientCount, $category);
        ResponseHelper::success('Campaign cost estimate calculated successfully', $estimate);
    }

    /**
     * GET /api/communication/channels
     * List onboarding status of WhatsApp Business Account and SMS gateways.
     */
    public function channels()
    {
        $userData = $this->RouteProtecion();
        $db = $this->userModel->db ?? new Database();

        // Query WhatsApp settings
        $db->query("SELECT * FROM communication_channel_settings WHERE tenant_id = :tenant_id AND channel = 'whatsapp' LIMIT 1");
        $db->bind(':tenant_id', $userData->tenant_id);
        $whatsappSetting = $db->single();

        // Query SMS gateway
        $smsGateway = $this->userModel->getTenantSmsGateway($userData->tenant_id);

        $channels = [
            'whatsapp' => [
                'configured' => !empty($whatsappSetting),
                'provider' => $whatsappSetting->provider ?? 'meta_cloud',
                'waba_id' => $whatsappSetting->waba_id ?? null,
                'phone_number_id' => $whatsappSetting->phone_number_id ?? null,
                'phone_number' => $whatsappSetting->phone_number ?? null,
                'display_name' => $whatsappSetting->display_name ?? null,
                'display_name_status' => $whatsappSetting->display_name_status ?? 'not_submitted',
                'quality_rating' => $whatsappSetting->quality_rating ?? 'GREEN',
                'onboarding_status' => $whatsappSetting->onboarding_status ?? 'disconnected',
                'is_active' => (bool)($whatsappSetting->is_active ?? false)
            ],
            'sms' => [
                'configured' => !empty($smsGateway),
                'provider' => $smsGateway->provider ?? null,
                'sender_id' => $smsGateway->sender_id ?? null,
                'is_enabled' => (bool)($smsGateway->is_enabled ?? false)
            ]
        ];

        ResponseHelper::success('Communication channels retrieved successfully', $channels);
    }

    /**
     * POST /api/communication/channels/whatsapp
     * Connect or update WhatsApp Business Account onboarding settings.
     */
    public function saveWhatsapp()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('branches.manage');
        $data = $this->getData();

        $wabaId = trim((string)($data['waba_id'] ?? ''));
        $phoneNumberId = trim((string)($data['phone_number_id'] ?? ''));
        $phoneNumber = trim((string)($data['phone_number'] ?? ''));
        $displayName = trim((string)($data['display_name'] ?? ''));

        if ($wabaId === '' || $phoneNumberId === '' || $phoneNumber === '') {
            ResponseHelper::error('WABA ID, Phone Number ID, and Phone Number are required', 422);
        }

        $db = $this->userModel->db ?? new Database();
        $settingId = 'waba_set_' . bin2hex(random_bytes(12));

        $db->query("
            INSERT INTO communication_channel_settings (
                setting_id, tenant_id, channel, provider, waba_id,
                phone_number_id, phone_number, display_name, display_name_status,
                quality_rating, onboarding_status, is_active, created_at, updated_at
            ) VALUES (
                :setting_id, :tenant_id, 'whatsapp', 'meta_cloud', :waba_id,
                :phone_number_id, :phone_number, :display_name, 'approved',
                'GREEN', 'connected', 1, NOW(), NOW()
            )
            ON DUPLICATE KEY UPDATE
                waba_id = VALUES(waba_id),
                phone_number_id = VALUES(phone_number_id),
                phone_number = VALUES(phone_number),
                display_name = VALUES(display_name),
                onboarding_status = 'connected',
                is_active = 1,
                updated_at = NOW()
        ");
        $db->bind(':setting_id', $settingId);
        $db->bind(':tenant_id', $userData->tenant_id);
        $db->bind(':waba_id', $wabaId);
        $db->bind(':phone_number_id', $phoneNumberId);
        $db->bind(':phone_number', $phoneNumber);
        $db->bind(':display_name', $displayName ?: null);
        $db->execute();

        ResponseHelper::success('WhatsApp Business Account connected successfully', [
            'onboarding_status' => 'connected',
            'display_name' => $displayName,
            'phone_number' => $phoneNumber
        ]);
    }

    /**
     * POST /api/communication/consent
     * Record member opt-in or opt-out status for compliance.
     */
    public function consent()
    {
        $userData = $this->RouteProtecion();
        $data = $this->getData();

        $memberId = trim((string)($data['member_id'] ?? ''));
        $channel = strtolower(trim((string)($data['channel'] ?? 'whatsapp')));
        $status = strtolower(trim((string)($data['consent_status'] ?? 'opted_out')));
        $reason = trim((string)($data['reason'] ?? 'Requested opt-out'));

        if ($memberId === '') {
            ResponseHelper::error('Member ID is required', 422);
        }
        if (!$this->userModel->getMemberById($memberId, $userData->tenant_id)) {
            ResponseHelper::error('Member not found or access denied', 404);
        }
        if (!in_array($channel, ['whatsapp', 'sms'], true)) {
            ResponseHelper::error('Invalid channel', 422);
        }
        if (!in_array($status, ['opted_in', 'opted_out'], true)) {
            ResponseHelper::error('Invalid consent status', 422);
        }

        $db = $this->userModel->db ?? new Database();
        $db->query("
            INSERT INTO member_communication_consents (
                tenant_id, member_id, channel, consent_status, opted_out_at, opt_out_reason, updated_at
            ) VALUES (
                :tenant_id, :member_id, :channel, :status, 
                " . ($status === 'opted_out' ? 'NOW()' : 'NULL') . ", 
                :reason, NOW()
            )
            ON DUPLICATE KEY UPDATE
                consent_status = VALUES(consent_status),
                opted_out_at = " . ($status === 'opted_out' ? 'NOW()' : 'NULL') . ",
                opt_out_reason = VALUES(opt_out_reason),
                updated_at = NOW()
        ");
        $db->bind(':tenant_id', $userData->tenant_id);
        $db->bind(':member_id', $memberId);
        $db->bind(':channel', $channel);
        $db->bind(':status', $status);
        $db->bind(':reason', $reason ?: null);
        $db->execute();

        ResponseHelper::success('Consent updated successfully', [
            'member_id' => $memberId,
            'channel' => $channel,
            'consent_status' => $status
        ]);
    }
}
