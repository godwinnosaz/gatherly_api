<?php

class Members extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * GET /api/members/
     * List all members within the current organization.
     */
    public function index()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.view');
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : null;
        $limit = isset($_GET['limit']) ? min(250, max(1, (int)$_GET['limit'])) : null;
        $search = isset($_GET['search']) ? trim((string)$_GET['search']) : null;
        $status = isset($_GET['status']) ? trim((string)$_GET['status']) : null;

        $branch = $this->getEffectiveBranchContext(false);
        $branchId = $branch ? $branch->branch_id : null;

        if ($page !== null || $limit !== null || $search !== null || $status !== null || $branchId !== null) {
            $effectiveLimit = $limit ?: 50;
            $effectivePage = $page ?: 1;
            $offset = ($effectivePage - 1) * $effectiveLimit;

            $total = $this->userModel->getMemberCountFiltered($userData->tenant_id, $status, $search, $branchId);
            $members = $this->userModel->getMembersByTenantPaginated($userData->tenant_id, $effectiveLimit, $offset, $status, $search, $branchId);

            ResponseHelper::success('Members retrieved', $members, 200, [
                'pagination' => [
                    'total' => $total,
                    'page' => $effectivePage,
                    'limit' => $effectiveLimit,
                    'pages' => ceil($total / $effectiveLimit) ?: 1,
                ]
            ]);
        }

        $members = $this->userModel->getMembersByTenant($userData->tenant_id);
        ResponseHelper::success('Members retrieved', $members);
    }

    /**
     * POST /api/members/
     * Create a new member profile (Admins only).
     */
    public function create()
    {
        $userData = $this->RouteProtecion();
        
        $this->authorizeAction('members.create');

        // Centralized subscription & plan entitlement enforcement
        $this->requireActiveSubscription('members.create');

        $data = $this->getData();
        if (empty($data['email']) || empty($data['first_name'])) {
            ResponseHelper::error('Missing required fields', 400);
        }

        $data['email'] = strtolower(trim((string) $data['email']));
        $data['phone'] = isset($data['phone']) && trim((string) $data['phone']) !== ''
            ? trim((string) $data['phone'])
            : null;

        // Authentication identities are tenant-scoped. A matching account in
        // another tenant must not prevent an independent membership record.
        if ($this->userModel->findUserByEmail($data['email'], $userData->tenant_id)) {
            ResponseHelper::error('A user with this email already exists in this organization', 409);
        }

        if ($this->userModel->hasMemberContactConflict(
            (string) $userData->tenant_id,
            $data['email'] ?: null,
            $data['phone']
        )) {
            ResponseHelper::error('A member with this email address or phone number already exists in this organization', 409);
        }

        $crossTenantContactMatch = $this->userModel->hasMemberContactInOtherTenant(
            (string) $userData->tenant_id,
            $data['email'] ?: null,
            $data['phone']
        );

        $data['tenant_id'] = $userData->tenant_id;
        $data['member_id'] = $this->generateUniqueId();

        // If a role is specified, we generate an invitation workflow
        unset($data['user_id']);
        if (!empty($data['role'])) {
            $token = bin2hex(random_bytes(24));
            
            // Map the role to the database enum
            $roleMap = [
                'super_admin' => 'super_admin',
                'admin' => 'fellowship_admin',
                'fellowship_admin' => 'fellowship_admin',
                'pastor' => 'pastor',
                'president' => 'president',
                'secretary' => 'secretary',
                'finance_officer' => 'finance_officer',
                'unit_head' => 'unit_head',
                'department_leader' => 'department_leader',
                'member' => 'member'
            ];
            
            $assignedRole = trim($data['role']);
            $invitationRole = isset($roleMap[$assignedRole]) ? $roleMap[$assignedRole] : 'member';

            // 1. Create invitation record
            if (!$this->userModel->createInvitation($userData->tenant_id, $data['email'], $invitationRole, $token)) {
                ResponseHelper::error('Failed to create invitation', 500);
            }

            // 2. Fetch tenant organization name for the email
            $tenant = $this->userModel->getTenantById($userData->tenant_id);
            $orgName = $tenant ? $tenant->name : 'Gatherly';

            // 3. Build setup link
            $frontendUrl = getenv('FRONTEND_URL') ?: ($_ENV['FRONTEND_URL'] ?? (defined('FRONTEND_URL') ? FRONTEND_URL : null));
            if (!$frontendUrl) {
                $frontendUrl = $_SERVER['HTTP_ORIGIN'] ?? 'http://localhost:5173';
            }
            $inviteLink = rtrim($frontendUrl, '/') . '/accept-invitation?token=' . $token;

            // 4. Send email
            $emailSent = false;
            $template_file = APPROOT . '/controllers/emails/invite_email.php';
            if (file_exists($template_file)) {
                $message = file_get_contents($template_file);
                
                $swap_arr = [
                    "FIRST_NAME" => $data['first_name'],
                    "ORGANIZATION_NAME" => $orgName,
                    "ROLE_NAME" => ucwords(str_replace('_', ' ', $assignedRole)),
                    "INVITE_LINK" => $inviteLink,
                    "EMAIL" => $data['email']
                ];

                foreach ($swap_arr as $key => $value) {
                    $message = str_replace("{" . $key . "}", $value, $message);
                }

                $subject = "Invitation to join " . $orgName . " on Gatherly";
                $emailResult = $this->sendHtmlEmailWithAttachment($data['email'], $subject, $message);
                $emailSent = ($emailResult === true);
            }

            // 5. Ensure the member profile is saved with addMember($data)
            $data['status'] = 'pending';
            if (!$this->userModel->addMember($data)) {
                ResponseHelper::error('Failed to create member', 500);
            }

            if (!empty($data['department_id'])) {
                try {
                    $this->userModel->assignMemberToDepartment($data['member_id'], $userData->tenant_id, (string)$data['department_id']);
                } catch (Throwable $e) {
                    error_log('Department assignment error on invited member: ' . $e->getMessage());
                }
            }

            $savedMember = $this->userModel->getMemberById($data['member_id'], $userData->tenant_id);
            
            $responseData = [
                'member' => $savedMember,
                'user' => null,
                'role' => $invitationRole,
                'invite_created' => true,
                'email_sent' => $emailSent,
                'cross_tenant_contact_match' => $crossTenantContactMatch
            ];

            try {
                require_once APPROOT . '/services/FollowUpTriggerService.php';
                $triggerService = new FollowUpTriggerService($this->userModel);
                $triggerService->onNewMemberCreated($savedMember, $userData->tenant_id, $data['branch_id'] ?? $userData->branch_id ?? null);
            } catch (Throwable $e) {
                error_log('FollowUp trigger error on invited member: ' . $e->getMessage());
            }

            // Expose invite_link and invite_token conditionally in local/dev/staging/testing
            $isProduction = (isset($_SERVER['HTTP_HOST']) && strpos($_SERVER['HTTP_HOST'], 'gatherly.com.ng') !== false);
            $appEnv = getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? (defined('APP_ENV') ? APP_ENV : 'development'));
            
            if (!$isProduction || in_array(strtolower($appEnv), ['local', 'dev', 'staging', 'testing', 'development'])) {
                $responseData['invite_link'] = $inviteLink;
                $responseData['invite_token'] = $token;
            }

            ResponseHelper::success('Invitation sent successfully', $responseData);
        } else {
            // Default: just add member profile without login/user role invitation
            $data['status'] = 'active';
            if ($this->userModel->addMember($data)) {
                if (!empty($data['department_id'])) {
                    try {
                        $this->userModel->assignMemberToDepartment($data['member_id'], $userData->tenant_id, (string)$data['department_id']);
                    } catch (Throwable $e) {
                        error_log('Department assignment error on new member: ' . $e->getMessage());
                    }
                }
                $savedMember = $this->userModel->getMemberById($data['member_id'], $userData->tenant_id);
                try {
                    require_once APPROOT . '/services/FollowUpTriggerService.php';
                    $triggerService = new FollowUpTriggerService($this->userModel);
                    $triggerService->onNewMemberCreated($savedMember, $userData->tenant_id, $data['branch_id'] ?? $userData->branch_id ?? null);
                } catch (Throwable $e) {
                    error_log('FollowUp trigger error on new member: ' . $e->getMessage());
                }
                ResponseHelper::success('Member created', [
                    'member' => $savedMember,
                    'cross_tenant_contact_match' => $crossTenantContactMatch
                ]);
            } else {
                ResponseHelper::error('Failed to create member', 500);
            }
        }
    }

    /**
     * GET /api/members/:id
     */
    public function show($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.view');
        if (!$id) ResponseHelper::error('Member ID required', 400);

        $this->requireMemberBranchAccess($id, $userData);
        $member = $this->userModel->getMemberProfileDetails($id, $userData->tenant_id);
        if (!$member) {
            $member = $this->userModel->getMemberById($id, $userData->tenant_id);
        }
        if ($member) {
            ResponseHelper::success('Member details retrieved', $member);
        } else {
            ResponseHelper::error('Member not found', 404);
        }
    }

    private function requireMemberBranchAccess($memberId, $userData)
    {
        $selectedBranch = $this->getEffectiveBranchContext(false);
        $memberBranches = $this->userModel->getMemberBranches((string) $memberId, (string) $userData->tenant_id);
        $memberBranchIds = [];
        foreach ($memberBranches as $branch) {
            $memberBranchIds[] = is_object($branch)
                ? ($branch->branch_id ?? null)
                : (is_array($branch) ? ($branch['branch_id'] ?? null) : null);
        }

        $context = $this->getAuthenticatedContext();
        $isTenantWide = ($context['assignment']->scope_type ?? null) === 'tenant';
        $accessibleBranchIds = [];
        if (!$isTenantWide) {
            foreach ($this->getAccessibleBranches() as $branch) {
                $accessibleBranchIds[] = is_object($branch)
                    ? ($branch->branch_id ?? $branch->id ?? null)
                    : (is_array($branch) ? ($branch['branch_id'] ?? $branch['id'] ?? null) : null);
            }
        }

        $selectedBranchId = $selectedBranch ? (string) ($selectedBranch->branch_id ?? '') : null;
        $memberBranchIds = array_map('strval', array_filter($memberBranchIds));
        $accessibleBranchIds = array_map('strval', array_filter($accessibleBranchIds));
        $selectedBranchDenied = $selectedBranchId !== null
            && !in_array($selectedBranchId, $memberBranchIds, true);
        $scopeDenied = !$isTenantWide
            && !array_intersect($accessibleBranchIds, $memberBranchIds);
        if ($selectedBranchDenied || $scopeDenied) {
            ResponseHelper::error('Member not found or access denied', 404);
        }
    }

    
    /**
     * POST /api/members/sendEmail
     * Direct mail to one person or bulk mailing to multiple members.
     */
    public function sendEmail()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.email.send');
        $this->requireActiveSubscription('email.bulk');
        $tenant = $this->getAuthenticatedTenant();
        $branchId = $this->getEffectiveBranchContext(false);
        $data = $this->getData();

        $subject = trim((string)($data['subject'] ?? ''));
        $message = trim((string)($data['message'] ?? ''));
        
        $memberIds = $data['member_ids'] ?? null;
        if (empty($memberIds) && !empty($data['member_id'])) {
            $memberIds = [$data['member_id']];
        }

        if ($subject === '' || strlen($subject) > 255) {
            ResponseHelper::error('Please provide an email subject up to 255 characters.', 422);
        }

        if ($message === '' || strlen($message) > 50000) {
            ResponseHelper::error('Please provide an email message body up to 50,000 characters.', 422);
        }

        if (!is_array($memberIds) || empty($memberIds)) {
            if (!empty($data['all_members'])) {
                $recipients = $this->userModel->getMembersWithEmail($userData->tenant_id, $branchId, 500);
            } else {
                ResponseHelper::error('Please provide at least one recipient member ID.', 422);
            }
        } else {
            $sanitizedIds = array_values(array_unique(array_filter(array_map('strval', $memberIds))));
            $recipients = $this->userModel->getEmailRecipientsByIds($sanitizedIds, $userData->tenant_id, $branchId);
        }

        if (empty($recipients)) {
            ResponseHelper::error('No active members with email addresses found in this context.', 404);
        }

        require_once APPROOT . '/services/EmailService.php';
        $emailService = new EmailService($this->userModel->db ?? null);

        $orgName = $tenant->name ?? ($tenant->organization_name ?? 'Gatherly');

        $result = $emailService->sendCampaign(
            $recipients,
            $subject,
            $message,
            $orgName,
            $userData->tenant_id,
            $branchId,
            (string)($userData->user_id ?? $userData->id)
        );

        if (($result['sent'] ?? 0) === 0 && ($result['failed'] ?? 0) > 0) {
            $firstError = $result['results'][0]['error_message'] ?? 'Failed to deliver email to recipients';
            ResponseHelper::error("Email delivery failed: {$firstError}", 502, $result);
        }

        ResponseHelper::success('Email dispatched successfully', $result);
    }

    public function sendMail()
    {
        return $this->sendEmail();
    }

    public function sendSms()
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        $this->authorizeAction('members.sms.send');
        $tenant = $this->getAuthenticatedTenant();
        $branch = $this->getAuthenticatedBranch(false);
        $data = $this->getData();

        $message = trim((string) ($data['message'] ?? ''));
        $memberIds = $data['member_ids'] ?? null;
        if ($message === '' || strlen($message) > 1600 || !is_array($memberIds) || $memberIds === [] || count($memberIds) > 100) {
            ResponseHelper::error('Provide a message up to 1600 characters and between 1 and 100 member IDs', 422);
        }

        $memberIds = array_values(array_unique(array_filter(array_map(static function ($id) {
            return is_scalar($id) ? trim((string) $id) : '';
        }, $memberIds), static function ($id) {
            return $id !== '';
        })));
        if ($memberIds === []) {
            ResponseHelper::error('At least one valid public member ID is required', 422);
        }

        $unknownVariables = [];
        preg_match_all('/\{([a-z][a-z0-9_]*)\}/i', $message, $matches);
        foreach ($matches[1] as $variable) {
            if (!in_array(strtolower($variable), ['first_name', 'last_name', 'full_name', 'phone', 'church_name'], true)) {
                $unknownVariables[] = '{' . $variable . '}';
            }
        }
        if ($unknownVariables) {
            ResponseHelper::error('Unsupported message variables: ' . implode(', ', array_unique($unknownVariables)), 422);
        }

        $branchId = $branch ? (string) $branch->branch_id : null;

        $requestId = trim((string) ($data['request_id'] ?? ''));
        if ($requestId === '') {
            $requestId = bin2hex(random_bytes(24));
        }
        if (!preg_match('/^[a-zA-Z0-9_-]{16,64}$/', $requestId)) {
            ResponseHelper::error('request_id must be 16 to 64 letters, numbers, underscores, or hyphens', 422);
        }

        $existingBranchId = $this->userModel->getSmsCampaignBranchId($userData->tenant_id, $requestId);
        if ($existingBranchId !== null && $existingBranchId !== $branchId) {
            ResponseHelper::error('This SMS request ID is already used in a different branch context.', 409);
        }
        $existing = $this->userModel->getSmsCampaignMessages($userData->tenant_id, $requestId, $branchId);
        if ($existing) {
            ResponseHelper::success('Duplicate request; existing campaign returned', $this->smsCampaignResponse($requestId, $existing));
        }

        $recipients = $this->userModel->getSmsRecipientsByIds($memberIds, $userData->tenant_id, $branchId);
        if (count($recipients) !== count($memberIds)) {
            ResponseHelper::error('One or more members are unavailable in the authenticated tenant or active branch', 404);
        }

        $consentedRecipients = [];
        $skippedConsent = [];
        foreach ($recipients as $recipient) {
            $recipientId = (string) ($recipient->member_id ?? '');
            if ($recipientId !== '' && $this->userModel->hasMemberCommunicationConsent($recipientId, (string) $userData->tenant_id, 'sms')) {
                $consentedRecipients[] = $recipient;
            } else {
                $skippedConsent[] = [
                    'member_id' => $recipientId,
                    'status' => 'skipped',
                    'reason' => 'Member has not explicitly opted in to SMS.',
                ];
            }
        }
        if ($consentedRecipients === []) {
            ResponseHelper::success('No SMS was sent because none of the selected members has recorded SMS opt-in consent.', [
                'queued' => 0,
                'failed' => 0,
                'skipped_consent' => $skippedConsent,
                'results' => $skippedConsent,
            ]);
        }
        $recipients = $consentedRecipients;

        $gateway = $this->userModel->getTenantSmsGateway((string) $tenant->tenant_id);
        if (!$gateway || empty($gateway->enabled)) {
            ResponseHelper::error('Configure and enable an SMS gateway in Settings before sending messages.', 422);
        }

        require_once APPROOT . '/services/SmsProviderInterface.php';
        require_once APPROOT . '/services/SmsCredentialCipher.php';
        require_once APPROOT . '/services/HttpSmsProvider.php';
        require_once APPROOT . '/services/SmsProviderFactoryInterface.php';
        require_once APPROOT . '/services/SmsProviderFactory.php';
        require_once APPROOT . '/services/SmsMessageService.php';

        try {
            $service = new SmsMessageService($this->userModel, new SmsProviderFactory());
            $result = $service->send(
                $recipients,
                $message,
                (string) $tenant->tenant_id,
                (string) ($userData->user_id ?? $userData->id),
                $branchId,
                $requestId,
                (array) $gateway,
                (string) ($tenant->name ?? '')
            );
        } catch (Throwable $error) {
            error_log('Tenant SMS gateway failure: ' . $error->getMessage());
            ResponseHelper::error('The tenant SMS gateway is not ready. Check SMS encryption key and gateway settings.', 503);
        }
        if ($skippedConsent !== []) {
            $result['skipped_consent'] = $skippedConsent;
            $result['skipped_consent_count'] = count($skippedConsent);
        }
        // Record communication usage (Pay-as-you-go tracking, NO WALLET)
        try {
            require_once APPROOT . '/services/CommunicationUsageService.php';
            $commUsageService = new CommunicationUsageService($this->userModel->db ?? null);
            $commUsageService->recordUsage([
                'tenant_id' => (string) $tenant->tenant_id,
                'branch_id' => $branchId,
                'channel' => 'sms',
                'provider' => $gateway->provider ?? 'termii',
                'recipient_count' => count($recipients),
                'dispatch_status' => 'dispatched',
                'estimated_cost' => count($recipients) * CommunicationUsageService::RATE_SMS_PER_PAGE,
                'message_category' => 'broadcast_sms'
            ]);
        } catch (Throwable $e) {
            // Non-blocking usage logging
        }
        ResponseHelper::success('SMS campaign processed', $result);
    }

    public function smsGateway()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.sms.configure');
        $gateway = $this->userModel->getTenantSmsGateway((string) $userData->tenant_id);
        ResponseHelper::success('Tenant SMS gateway retrieved', $this->safeSmsGateway($gateway));
    }

    public function saveSmsGateway()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.sms.configure');
        $data = $this->getData();
        $existing = $this->userModel->getTenantSmsGateway((string) $userData->tenant_id);

        $provider = strtolower(trim((string) ($data['provider'] ?? $existing->provider ?? 'httpsms')));
        $sender = trim((string) ($data['sender_identity'] ?? $existing->sender_identity ?? ''));
        $apiUrl = trim((string) ($data['api_url'] ?? $existing->api_url ?? 'https://api.httpsms.com/v1/messages/send'));
        $apiKey = trim((string) ($data['api_key'] ?? ''));
        $enabled = !array_key_exists('enabled', $data) || filter_var($data['enabled'], FILTER_VALIDATE_BOOLEAN);

        if ($provider !== 'httpsms') {
            ResponseHelper::error('Only the httpSMS provider is currently supported.', 422);
        }
        if (!preg_match('/^\+[1-9][0-9]{7,14}$/', $sender)) {
            ResponseHelper::error('SMS sender phone must use E.164 format.', 422);
        }
        if (strtolower((string) parse_url($apiUrl, PHP_URL_SCHEME)) !== 'https' || strtolower((string) parse_url($apiUrl, PHP_URL_HOST)) !== 'api.httpsms.com') {
            ResponseHelper::error('httpSMS URL must use https://api.httpsms.com.', 422);
        }

        $credential = [
            'credential_ciphertext' => $existing->credential_ciphertext ?? '',
            'credential_iv' => $existing->credential_iv ?? '',
            'credential_tag' => $existing->credential_tag ?? '',
        ];
        if ($apiKey !== '') {
            require_once APPROOT . '/services/SmsCredentialCipher.php';
            try {
                $encryptedCredential = (new SmsCredentialCipher())->encrypt($apiKey, (string) $userData->tenant_id);
                $credential = [
                    'credential_ciphertext' => $encryptedCredential['ciphertext'],
                    'credential_iv' => $encryptedCredential['iv'],
                    'credential_tag' => $encryptedCredential['tag'],
                ];
            } catch (Throwable $error) {
                ResponseHelper::error('SMS credential encryption is not configured. Set SMS_CREDENTIAL_ENCRYPTION_KEY on the server.', 503);
            }
        } elseif (empty($existing->credential_ciphertext)) {
            ResponseHelper::error('httpSMS API key is required when configuring a gateway.', 422);
        }

        $gatewayId = $existing->sms_gateway_id ?? $this->generateUniqueId();
        $saved = $this->userModel->saveTenantSmsGateway([
            'sms_gateway_id' => $gatewayId,
            'tenant_id' => (string) $userData->tenant_id,
            'provider' => $provider,
            'credential_ciphertext' => $credential['credential_ciphertext'],
            'credential_iv' => $credential['credential_iv'],
            'credential_tag' => $credential['credential_tag'],
            'sender_identity' => $sender,
            'api_url' => $apiUrl,
            'enabled' => $enabled,
        ]);
        if (!$saved) {
            ResponseHelper::error('Could not save the tenant SMS gateway.', 500);
        }

        ResponseHelper::success('Tenant SMS gateway saved', $this->safeSmsGateway((object) [
            'sms_gateway_id' => $gatewayId,
            'provider' => $provider,
            'sender_identity' => $sender,
            'api_url' => $apiUrl,
            'enabled' => $enabled,
            'credential_ciphertext' => 'configured',
        ]));
    }

    private function safeSmsGateway($gateway): array
    {
        return [
            'sms_gateway_id' => $gateway->sms_gateway_id ?? null,
            'provider' => $gateway->provider ?? null,
            'sender_identity' => $gateway->sender_identity ?? null,
            'api_url' => $gateway->api_url ?? null,
            'enabled' => (bool) ($gateway->enabled ?? false),
            'configured' => !empty($gateway->credential_ciphertext),
        ];
    }

    public function smsHistory()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.sms.send');
        $branch = $this->getAuthenticatedBranch(false);
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 50;
        $history = $this->userModel->getSmsHistory($userData->tenant_id, $branch ? (string) $branch->branch_id : null, $limit);
        ResponseHelper::success('SMS history retrieved', ['messages' => $history]);
    }

    private function smsCampaignResponse(string $requestId, array $messages): array
    {
        $results = array_map(static function ($message) {
            $message = (array) $message;
            return [
                'sms_message_id' => $message['sms_message_id'] ?? null,
                'member_id' => $message['member_id'] ?? null,
                'member_name' => trim((string) ($message['first_name'] ?? '') . ' ' . (string) ($message['last_name'] ?? '')),
                'status' => $message['status'] ?? 'failed',
                'provider_message_id' => $message['provider_message_id'] ?? null,
                'error_code' => $message['error_code'] ?? null,
                'error_message' => $message['error_message'] ?? null,
            ];
        }, $messages);
        $queued = count(array_filter($results, static function ($result) {
            return $result['status'] === 'queued';
        }));
        return [
            'request_id' => $requestId,
            'queued' => $queued,
            'failed' => count($results) - $queued,
            'results' => $results,
        ];
    }

    /**
     * PUT /api/members/:id
     */
    public function update($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        if (!$id) ResponseHelper::error('Member ID required', 400);

        $this->authorizeAction('members.update');
        if (!$this->userModel->getMemberById($id, $userData->tenant_id)) {
            ResponseHelper::error('Member not found', 404);
        }
        $this->requireMemberBranchAccess($id, $userData);

        $data = $this->getData();
        $email = array_key_exists('email', $data)
            ? (is_string($data['email']) && trim($data['email']) !== '' ? strtolower(trim($data['email'])) : null)
            : null;
        $phone = array_key_exists('phone', $data)
            ? (is_string($data['phone']) && trim($data['phone']) !== '' ? trim($data['phone']) : null)
            : null;
        if (($email !== null || array_key_exists('email', $data) || $phone !== null || array_key_exists('phone', $data))
            && $this->userModel->hasMemberContactConflict(
                (string) $userData->tenant_id,
                $email,
                $phone,
                (string) $id
            )) {
            ResponseHelper::error('A member with this email address or phone number already exists in this organization', 409);
        }
        if ($this->userModel->updateMember($id, $userData->tenant_id, $data)) {
            ResponseHelper::success('Member updated');
        } else {
            ResponseHelper::error('Failed to update member', 500);
        }
    }

    /**
     * DELETE /api/members/:id
     */
    public function delete($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        if (!$id) ResponseHelper::error('Member ID required', 400);

        if (!$this->userModel->getMemberById($id, $userData->tenant_id)) {
            ResponseHelper::error('Member not found', 404);
        }

        $this->authorizeAction('members.delete');

        if ($this->userModel->removeMember($id, $userData->tenant_id)) {
            ResponseHelper::success('Member removed');
        } else {
            ResponseHelper::error('Failed to remove member', 500);
        }
    }

    /**
     * GET /api/members/departments
     */
    public function departments()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('departments.view');
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Department listings require an organization-wide role assignment', 403);
        }
        $departments = $this->userModel->getDepartmentsByTenant($userData->tenant_id);
        ResponseHelper::success('Departments retrieved', $departments);
    }

    /**
     * POST /api/members/departments
     */
    public function createDepartment()
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        $this->authorizeAction('departments.manage');
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Department management requires an organization-wide role assignment', 403);
        }
        $data = $this->getData();
        
        if (empty($data['name'])) ResponseHelper::error('Department name required', 400);

        if (!empty($data['leader_id']) && !$this->userModel->getMemberById($data['leader_id'], $userData->tenant_id)) {
            ResponseHelper::error('Department leader not found', 404);
        }

        if ($this->userModel->addDepartment($userData->tenant_id, $data['name'], $userData->user_id ?? $userData->id, $data['leader_id'] ?? null)) {
            ResponseHelper::success('Department created');
        } else {
            ResponseHelper::error('Failed to create department', 500);
        }
    }

    /**
     * DELETE /api/members/departments/:id
     */
    public function deleteDepartment($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        $this->authorizeAction('departments.manage');
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Department management requires an organization-wide role assignment', 403);
        }
        if (!$id) ResponseHelper::error('Department ID required', 400);

        if ($this->userModel->removeDepartment($id, $userData->tenant_id)) {
            ResponseHelper::success('Department removed');
        } else {
            ResponseHelper::error('Failed to remove department', 500);
        }
    }

    /**
     * GET /api/members/public-profile/:id
     * Unauthenticated public member profile details.
     */
    public function publicProfile($id = null)
    {
        if (!$id) {
            ResponseHelper::error('Member ID required', 400);
        }

        $profile = $this->userModel->getMemberPublicById($id);
        if ($profile) {
            ResponseHelper::success('Public member profile retrieved', $profile);
        } else {
            ResponseHelper::error('Member not found', 404);
        }
    }

    /**
     * GET /api/members/followUps
     */
    public function followUps()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.followups.view');

        $branchId = $this->getRequestedBranchId();
        if ($branchId !== null) {
            $this->requireBranchAccess($branchId);
        }

        $status = !empty($_GET['status']) ? trim((string) $_GET['status']) : null;
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = min(100, max(1, (int) ($_GET['limit'] ?? 50)));
        $offset = ($page - 1) * $limit;

        $campaigns = $this->userModel->getFollowUpCampaigns($userData->tenant_id, $branchId, $status, $limit, $offset);
        $total = $this->userModel->countFollowUpCampaigns($userData->tenant_id, $branchId, $status);

        ResponseHelper::success('Follow-up campaigns retrieved', [
            'campaigns' => $campaigns,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'pages' => ceil($total / $limit) ?: 1,
            ],
        ]);
    }

    /**
     * GET /api/members/followUp/:id or POST /api/members/followUp
     */
    public function followUp($id = null)
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method === 'POST') {
            if ($id !== null && $id !== '') {
                return $this->updateFollowUp($id);
            }
            return $this->createFollowUp();
        }
        return $this->getFollowUp($id);
    }

    public function getFollowUp($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.followups.view');

        if (!$id) {
            ResponseHelper::error('Campaign ID is required', 400);
        }

        $campaign = $this->userModel->getFollowUpCampaignById($id, $userData->tenant_id);
        if (!$campaign) {
            ResponseHelper::error('Campaign not found', 404);
        }

        if (!empty($campaign->branch_id)) {
            $this->requireBranchAccess($campaign->branch_id);
        }

        $steps = $this->userModel->getFollowUpSteps($id, $userData->tenant_id);
        $audience = $this->userModel->getFollowUpAudience($id, $userData->tenant_id);
        $executions = $this->userModel->getFollowUpExecutions($id, $userData->tenant_id, 20);
        $analytics = $this->userModel->getFollowUpCampaignAnalytics($id, $userData->tenant_id);

        ResponseHelper::success('Campaign retrieved', [
            'campaign' => $campaign,
            'audience' => $audience,
            'steps' => $steps,
            'executions' => $executions,
            'analytics' => $analytics,
        ]);
    }

    public function createFollowUp()
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription('email.automated');
        $this->authorizeAction('members.followups.create');

        $branchId = $this->getRequestedBranchId();
        if ($branchId !== null) {
            $this->requireBranchAccess($branchId);
        }

        $data = $this->getData();

        require_once APPROOT . '/services/SmsMessageService.php';
        require_once APPROOT . '/services/FollowUpService.php';

        try {
            $campaignData = FollowUpService::validateCampaignData($data);
            $campaignData['tenant_id'] = $userData->tenant_id;
            $campaignData['branch_id'] = $branchId;
            $campaignData['created_by'] = (string) ($userData->user_id ?? $userData->id);
            $campaignData['campaign_id'] = $this->generateUniqueId();

            $followUpService = new FollowUpService($this->userModel);
            $audienceData = $followUpService->validateAudience(
                $campaignData['audience_type'],
                $data['audience'] ?? $data,
                $userData->tenant_id,
                $branchId,
                $campaignData['channel']
            );

            $stepsData = FollowUpService::validateSteps($data['steps'] ?? []);

            $campaignId = $this->userModel->createFollowUpCampaign($campaignData, $stepsData, $audienceData);
            if (!$campaignId) {
                ResponseHelper::error('Could not create follow-up campaign.', 500);
            }

            ResponseHelper::success('Follow-up campaign created', [
                'campaign_id' => $campaignId,
                'status' => $campaignData['status'],
                'channel' => $campaignData['channel'],
            ], 201);
        } catch (InvalidArgumentException $e) {
            ResponseHelper::error($e->getMessage(), 422);
        } catch (Throwable $e) {
            error_log('Follow-up campaign creation failed: ' . $e->getMessage());
            ResponseHelper::error('Failed to create campaign.', 500);
        }
    }

    public function updateFollowUp($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.followups.update');

        if (!$id) {
            ResponseHelper::error('Campaign ID is required', 400);
        }

        $campaign = $this->userModel->getFollowUpCampaignById($id, $userData->tenant_id);
        if (!$campaign) {
            ResponseHelper::error('Campaign not found', 404);
        }

        if (!empty($campaign->branch_id)) {
            $this->requireBranchAccess($campaign->branch_id);
        }

        $data = $this->getData();
        $updates = [];
        if (!empty($data['name'])) {
            $updates['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('channel', $data)) {
            require_once APPROOT . '/services/FollowUpService.php';
            $nextChannel = strtolower(trim((string) $data['channel']));
            if (!in_array($nextChannel, ['email', 'sms'], true)) {
                ResponseHelper::error('Campaign channel must be email or sms.', 422);
            }
            if ($nextChannel !== strtolower((string) ($campaign->channel ?? 'email'))) {
                if ($campaign->status === 'active') {
                    ResponseHelper::error('Pause the campaign before changing its delivery channel.', 409);
                }
                if ($this->userModel->hasFollowUpExecutions($id, (string) $userData->tenant_id)) {
                    ResponseHelper::error('A campaign with execution history cannot change channels. Create a new campaign to prevent queued messages from switching channels.', 409);
                }
            }
            $updates['channel'] = $nextChannel;
        }
        if (array_key_exists('description', $data)) {
            $updates['description'] = trim((string) $data['description']);
        }
        if (!empty($data['status'])) {
            require_once APPROOT . '/services/FollowUpService.php';
            FollowUpService::validateStatusTransition($campaign->status, $data['status']);
            $updates['status'] = $data['status'];
        }
        if (!empty($data['trigger_type'])) {
            require_once APPROOT . '/services/FollowUpService.php';
            $validTriggers = ['manual', 'scheduled', 'new_member', 'inactive_member', 'birthday', 'event_attended'];
            if (!in_array($data['trigger_type'], $validTriggers, true)) {
                ResponseHelper::error('Invalid trigger type', 422);
            }
            $updates['trigger_type'] = $data['trigger_type'];
        }
        if (array_key_exists('trigger_config', $data)) {
            require_once APPROOT . '/services/FollowUpService.php';
            $triggerType = $data['trigger_type'] ?? $campaign->trigger_type;
            $updates['trigger_config'] = FollowUpService::validateTriggerConfig($triggerType, $data['trigger_config'] ?? []);
        }
        if (array_key_exists('schedule_type', $data)) {
            $updates['schedule_type'] = $data['schedule_type'];
        }
        if (array_key_exists('scheduled_at', $data)) {
            $updates['scheduled_at'] = $data['scheduled_at'];
        }
        if (array_key_exists('timezone', $data)) {
            $updates['timezone'] = $data['timezone'];
        }

        $this->userModel->updateFollowUpCampaign($id, $userData->tenant_id, $updates);

        // Update steps if provided
        if (!empty($data['steps']) && is_array($data['steps'])) {
            require_once APPROOT . '/services/FollowUpService.php';
            try {
                $validatedSteps = FollowUpService::validateSteps($data['steps']);
                $this->userModel->syncFollowUpSteps($id, $userData->tenant_id, $validatedSteps);
            } catch (Throwable $e) {
                ResponseHelper::error($e->getMessage(), 422);
            }
        }

        ResponseHelper::success('Follow-up campaign updated', ['campaign_id' => $id]);
    }

    public function activateFollowUp($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.followups.update');

        if (!$id) {
            ResponseHelper::error('Campaign ID is required', 400);
        }

        $campaign = $this->userModel->getFollowUpCampaignById($id, $userData->tenant_id);
        if (!$campaign) {
            ResponseHelper::error('Campaign not found', 404);
        }

        if (!empty($campaign->branch_id)) {
            $this->requireBranchAccess($campaign->branch_id);
        }

        require_once APPROOT . '/services/FollowUpService.php';
        FollowUpService::validateStatusTransition($campaign->status, 'active');
        if (strtolower((string) ($campaign->channel ?? 'email')) === 'sms') {
            $gateway = $this->userModel->getTenantSmsGateway((string) $userData->tenant_id);
            if (!$gateway || empty($gateway->enabled)) {
                ResponseHelper::error('Configure and enable an SMS gateway before activating this SMS campaign.', 422);
            }
        }

        $this->userModel->updateFollowUpCampaignStatus($id, $userData->tenant_id, 'active');
        ResponseHelper::success('Campaign activated', ['campaign_id' => $id, 'status' => 'active']);
    }

    public function pauseFollowUp($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.followups.update');

        if (!$id) {
            ResponseHelper::error('Campaign ID is required', 400);
        }

        $campaign = $this->userModel->getFollowUpCampaignById($id, $userData->tenant_id);
        if (!$campaign) {
            ResponseHelper::error('Campaign not found', 404);
        }

        if (!empty($campaign->branch_id)) {
            $this->requireBranchAccess($campaign->branch_id);
        }

        require_once APPROOT . '/services/FollowUpService.php';
        FollowUpService::validateStatusTransition($campaign->status, 'paused');

        $this->userModel->updateFollowUpCampaignStatus($id, $userData->tenant_id, 'paused');
        ResponseHelper::success('Campaign paused', ['campaign_id' => $id, 'status' => 'paused']);
    }

    public function resumeFollowUp($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.followups.update');

        if (!$id) {
            ResponseHelper::error('Campaign ID is required', 400);
        }

        $campaign = $this->userModel->getFollowUpCampaignById($id, $userData->tenant_id);
        if (!$campaign) {
            ResponseHelper::error('Campaign not found', 404);
        }

        if (!empty($campaign->branch_id)) {
            $this->requireBranchAccess($campaign->branch_id);
        }

        require_once APPROOT . '/services/FollowUpService.php';
        FollowUpService::validateStatusTransition($campaign->status, 'active');
        if (strtolower((string) ($campaign->channel ?? 'email')) === 'sms') {
            $gateway = $this->userModel->getTenantSmsGateway((string) $userData->tenant_id);
            if (!$gateway || empty($gateway->enabled)) {
                ResponseHelper::error('Configure and enable an SMS gateway before resuming this SMS campaign.', 422);
            }
        }

        $this->userModel->updateFollowUpCampaignStatus($id, $userData->tenant_id, 'active');
        ResponseHelper::success('Campaign resumed', ['campaign_id' => $id, 'status' => 'active']);
    }

    public function archiveFollowUp($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.followups.delete');

        if (!$id) {
            ResponseHelper::error('Campaign ID is required', 400);
        }

        $campaign = $this->userModel->getFollowUpCampaignById($id, $userData->tenant_id);
        if (!$campaign) {
            ResponseHelper::error('Campaign not found', 404);
        }

        if (!empty($campaign->branch_id)) {
            $this->requireBranchAccess($campaign->branch_id);
        }

        require_once APPROOT . '/services/FollowUpService.php';
        FollowUpService::validateStatusTransition($campaign->status, 'archived');

        $this->userModel->updateFollowUpCampaignStatus($id, $userData->tenant_id, 'archived');
        ResponseHelper::success('Campaign archived', ['campaign_id' => $id, 'status' => 'archived']);
    }

    public function deleteFollowUp($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.followups.delete');

        if (!$id) {
            ResponseHelper::error('Campaign ID is required', 400);
        }

        $campaign = $this->userModel->getFollowUpCampaignById($id, $userData->tenant_id);
        if (!$campaign) {
            ResponseHelper::error('Campaign not found', 404);
        }

        if (!empty($campaign->branch_id)) {
            $this->requireBranchAccess($campaign->branch_id);
        }

        $deleted = $this->userModel->deleteFollowUpCampaign($id, $userData->tenant_id);
        if (!$deleted) {
            ResponseHelper::error('Campaign has historical executions and cannot be deleted. Archive the campaign to preserve audit logs.', 400);
        }

        ResponseHelper::success('Campaign deleted successfully', ['campaign_id' => $id]);
    }

    public function executeFollowUp($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription('email.automated');
        $this->authorizeAction('members.followups.execute');

        if (!$id) {
            ResponseHelper::error('Campaign ID is required', 400);
        }

        $tenant = $this->getAuthenticatedTenant();
        $branchId = $this->getEffectiveBranchContext(false);

        $campaign = $this->userModel->getFollowUpCampaignById($id, $userData->tenant_id);
        if (!$campaign) {
            ResponseHelper::error('Campaign not found', 404);
        }

        $data = $this->getData();
        $runToken = !empty($data['run_token']) ? trim((string) $data['run_token']) : null;
        $channel = strtolower(trim((string) ($campaign->channel ?? 'email')));
        if (!in_array($channel, ['email', 'sms'], true)) {
            ResponseHelper::error('Campaign has an unsupported delivery channel. Edit and save the campaign before execution.', 409);
        }
        if (!empty($data['channel']) && strtolower(trim((string) $data['channel'])) !== $channel) {
            ResponseHelper::error('The delivery channel is fixed by the saved campaign. Update the campaign while paused to change it.', 409);
        }

        require_once APPROOT . '/services/EmailService.php';
        require_once APPROOT . '/services/FollowUpService.php';

        try {
            if ($channel === 'sms') {
                $gateway = $this->userModel->getTenantSmsGateway((string) $tenant->tenant_id);
                if (!$gateway || empty($gateway->enabled)) {
                    ResponseHelper::error('Configure and enable an SMS gateway in Settings before sending SMS messages.', 422);
                }
                require_once APPROOT . '/services/SmsProviderInterface.php';
                require_once APPROOT . '/services/SmsCredentialCipher.php';
                require_once APPROOT . '/services/HttpSmsProvider.php';
                require_once APPROOT . '/services/SmsProviderFactoryInterface.php';
                require_once APPROOT . '/services/SmsProviderFactory.php';
                require_once APPROOT . '/services/SmsMessageService.php';

                $smsService = new SmsMessageService($this->userModel, new SmsProviderFactory());
                $followUpService = new FollowUpService($this->userModel, $smsService);
                $result = $followUpService->executeImmediate(
                    $id,
                    (string) $tenant->tenant_id,
                    (string) ($userData->user_id ?? $userData->id),
                    $branchId,
                    (array) $gateway,
                    (string) ($tenant->name ?? 'Gatherly'),
                    $runToken,
                    'sms'
                );
            } else {
                $emailService = new EmailService($this->userModel->db ?? null);
                $followUpService = new FollowUpService($this->userModel, null, $emailService);
                $result = $followUpService->executeImmediate(
                    $id,
                    (string) $tenant->tenant_id,
                    (string) ($userData->user_id ?? $userData->id),
                    $branchId,
                    null,
                    (string) ($tenant->name ?? 'Gatherly'),
                    $runToken,
                    'email'
                );
            }
            ResponseHelper::success('Follow-up campaign executed', $result);
        } catch (Throwable $e) {
            error_log('Follow-up execution error: ' . $e->getMessage());
            ResponseHelper::error($e->getMessage(), 500);
        }
    }

    public function followUpExecutions($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.followups.view');

        if (!$id) {
            ResponseHelper::error('Campaign ID is required', 400);
        }

        $campaign = $this->userModel->getFollowUpCampaignById($id, $userData->tenant_id);
        if (!$campaign) {
            ResponseHelper::error('Campaign not found', 404);
        }

        $executions = $this->userModel->getFollowUpExecutions($id, $userData->tenant_id, 100);
        ResponseHelper::success('Follow-up executions retrieved', $executions);
    }

    public function followUpAnalytics($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.followups.view');

        if (!$id) {
            ResponseHelper::error('Campaign ID is required', 400);
        }

        $campaign = $this->userModel->getFollowUpCampaignById($id, $userData->tenant_id);
        if (!$campaign) {
            ResponseHelper::error('Campaign not found', 404);
        }

        if (!empty($campaign->branch_id)) {
            $this->requireBranchAccess($campaign->branch_id);
        }

        $analytics = $this->userModel->getFollowUpCampaignAnalytics($id, $userData->tenant_id);
        ResponseHelper::success('Follow-up campaign analytics retrieved', $analytics);
    }

    public function memberFollowUpHistory($memberId = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('members.followups.view');

        if (!$memberId) {
            ResponseHelper::error('Member ID is required', 400);
        }

        $branchId = $this->getRequestedBranchId();
        if ($branchId !== null) {
            $this->requireBranchAccess($branchId);
        }

        // Verify member belongs to tenant and branch
        $member = $this->userModel->getMemberById($memberId, $userData->tenant_id);
        if (!$member) {
            ResponseHelper::error('Member not found', 404);
        }

        if ($branchId !== null && !empty($member->branch_id) && (string) $member->branch_id !== (string) $branchId) {
            ResponseHelper::error('Member not accessible in active branch', 403);
        }

        $history = $this->userModel->getMemberFollowUpHistory($memberId, $userData->tenant_id, $branchId, 50);
        ResponseHelper::success('Member follow-up history retrieved', $history);
    }

}
