<?php

class FollowUpService
{
    private $model;
    private $smsService;
    private $emailService;

    public function __construct(User $model, ?SmsMessageService $smsService = null, $emailService = null)
    {
        $this->model = $model;
        $this->smsService = $smsService;
        if ($emailService) {
            $this->emailService = $emailService;
        } else {
            if (!class_exists('EmailService')) {
                require_once (defined('APPROOT') ? APPROOT . '/services/EmailService.php' : __DIR__ . '/EmailService.php');
            }
            $this->emailService = new EmailService($this->model->db ?? null);
        }
    }

    public static function validateCampaignData(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || strlen($name) > 255) {
            throw new InvalidArgumentException('Campaign name is required and must be between 1 and 255 characters.');
        }

        $description = isset($data['description']) ? trim((string) $data['description']) : null;
        $channel = strtolower(trim((string) ($data['channel'] ?? 'email')));
        if (!in_array($channel, ['email', 'sms'], true)) {
            throw new InvalidArgumentException('Campaign channel must be email or sms.');
        }
        $audienceType = strtolower(trim((string) ($data['audience_type'] ?? 'selected')));
        if (!in_array($audienceType, ['single', 'selected', 'filter'], true)) {
            throw new InvalidArgumentException('Audience type must be single, selected, or filter.');
        }

        $scheduleType = strtolower(trim((string) ($data['schedule_type'] ?? 'immediate')));
        if (!in_array($scheduleType, ['immediate', 'scheduled'], true)) {
            throw new InvalidArgumentException('Schedule type must be immediate or scheduled.');
        }

        $scheduledAt = null;
        if ($scheduleType === 'scheduled') {
            $rawSchedule = trim((string) ($data['scheduled_at'] ?? ''));
            if ($rawSchedule === '' || strtotime($rawSchedule) === false) {
                throw new InvalidArgumentException('Scheduled time must be a valid date and time string.');
            }
            $scheduledAt = date('Y-m-d H:i:s', strtotime($rawSchedule));
        }

        $timezone = trim((string) ($data['timezone'] ?? 'UTC'));
        if ($timezone === '' || strlen($timezone) > 64) {
            $timezone = 'UTC';
        }

        $status = strtolower(trim((string) ($data['status'] ?? 'draft')));
        if (!in_array($status, ['draft', 'active', 'paused'], true)) {
            $status = 'draft';
        }

        // Validate trigger_type
        $triggerType = strtolower(trim((string) ($data['trigger_type'] ?? 'manual')));
        $allowedTriggers = ['manual', 'scheduled', 'new_member', 'inactive_member', 'birthday', 'event_attended', 'new_month', 'new_year'];
        if (!in_array($triggerType, $allowedTriggers, true)) {
            throw new InvalidArgumentException("Unsupported trigger type: '{$triggerType}'. Allowed: " . implode(', ', $allowedTriggers));
        }

        // Validate trigger_config
        $rawConfig = $data['trigger_config'] ?? [];
        if (is_string($rawConfig)) {
            $decoded = json_decode($rawConfig, true);
            $rawConfig = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($rawConfig)) {
            $rawConfig = [];
        }

        $triggerConfig = [];
        if ($triggerType === 'inactive_member') {
            $days = isset($rawConfig['days_inactive']) ? (int) $rawConfig['days_inactive'] : (isset($data['days_inactive']) ? (int) $data['days_inactive'] : 14);
            if ($days < 1 || $days > 365) {
                throw new InvalidArgumentException('Inactivity period must be between 1 and 365 days.');
            }
            $triggerConfig = ['days_inactive' => $days];
        } elseif ($triggerType === 'birthday') {
            $daysBefore = isset($rawConfig['days_before']) ? (int) $rawConfig['days_before'] : (isset($data['days_before']) ? (int) $data['days_before'] : 0);
            if ($daysBefore < 0 || $daysBefore > 30) {
                throw new InvalidArgumentException('Birthday days_before must be between 0 and 30 days.');
            }
            $triggerConfig = ['days_before' => $daysBefore];
        } elseif ($triggerType === 'new_month') {
            $dayTarget = strtolower(trim((string) ($rawConfig['day_target'] ?? $data['day_target'] ?? 'first_day')));
            if (!in_array($dayTarget, ['first_day', 'last_day'], true)) {
                $dayTarget = 'first_day';
            }
            $triggerConfig = ['day_target' => $dayTarget];
        } elseif ($triggerType === 'new_year') {
            $dayTarget = strtolower(trim((string) ($rawConfig['day_target'] ?? $data['day_target'] ?? 'jan_1')));
            if (!in_array($dayTarget, ['jan_1', 'dec_31'], true)) {
                $dayTarget = 'jan_1';
            }
            $triggerConfig = ['day_target' => $dayTarget];
        } elseif ($triggerType === 'event_attended') {
            $eventId = trim((string) ($rawConfig['event_id'] ?? $data['event_id'] ?? ''));
            if ($eventId === '') {
                throw new InvalidArgumentException('An event_id is required for event_attended trigger.');
            }
            $triggerConfig = ['event_id' => $eventId];
        } elseif ($triggerType === 'scheduled') {
            $runAt = trim((string) ($rawConfig['run_at'] ?? $data['run_at'] ?? $scheduledAt ?? ''));
            if ($runAt === '' || strtotime($runAt) === false) {
                throw new InvalidArgumentException('A valid run_at date and time is required for scheduled trigger.');
            }
            $scheduledAt = date('Y-m-d H:i:s', strtotime($runAt));
            $scheduleType = 'scheduled';
            $triggerConfig = [
                'run_at' => $scheduledAt,
                'timezone' => $timezone,
            ];
        }

        return [
            'name' => $name,
            'description' => $description,
            'channel' => $channel,
            'audience_type' => $audienceType,
            'schedule_type' => $scheduleType,
            'scheduled_at' => $scheduledAt,
            'timezone' => $timezone,
            'status' => $status,
            'trigger_type' => $triggerType,
            'trigger_config' => $triggerConfig,
        ];
    }

    public static function validateStatusTransition(string $currentStatus, string $newStatus): void
    {
        $current = strtolower(trim($currentStatus));
        $new = strtolower(trim($newStatus));
        if ($current === $new) {
            return;
        }

        $allowed = [
            'draft' => ['active', 'archived'],
            'active' => ['paused', 'completed', 'archived'],
            'paused' => ['active', 'archived'],
            'completed' => ['archived'],
            'archived' => [],
        ];

        if (!isset($allowed[$current]) || !in_array($new, $allowed[$current], true)) {
            throw new InvalidArgumentException("Cannot transition campaign status from '{$current}' to '{$new}'.");
        }
    }

    public static function validateSteps(array $steps): array
    {
        if (empty($steps)) {
            throw new InvalidArgumentException('At least one follow-up step is required.');
        }

        $validated = [];
        $order = 1;

        foreach ($steps as $step) {
            if (!is_array($step)) {
                throw new InvalidArgumentException('Invalid step definition format.');
            }

            $delayAmount = max(0, (int) ($step['delay_amount'] ?? 0));
            $delayUnit = strtolower(trim((string) ($step['delay_unit'] ?? 'minutes')));
            if (!in_array($delayUnit, ['minutes', 'hours', 'days', 'weeks'], true)) {
                $delayUnit = 'minutes';
            }

            $template = trim((string) ($step['message_template'] ?? ''));
            if ($template === '' || strlen($template) > 1600) {
                throw new InvalidArgumentException('Step message template must be between 1 and 1600 characters.');
            }

            // Validate personalization variables
            SmsMessageService::personalize($template, [
                'first_name' => 'Validation',
                'last_name' => 'Test',
                'phone' => '+15551234567',
            ], 'Validation Church');

            $validated[] = [
                'step_order' => $order++,
                'delay_amount' => $delayAmount,
                'delay_unit' => $delayUnit,
                'message_template' => $template,
                'is_active' => !array_key_exists('is_active', $step) || filter_var($step['is_active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            ];
        }

        return $validated;
    }

    public function validateAudience(
        string $audienceType,
        array $audienceData,
        string $tenantId,
        ?string $branchId,
        string $channel = 'email'
    ): array {
        $channel = strtolower(trim($channel));
        if (!in_array($channel, ['email', 'sms'], true)) {
            throw new InvalidArgumentException('Campaign channel must be email or sms.');
        }
        if ($audienceType === 'single') {
            $memberId = trim((string) ($audienceData['member_id'] ?? ''));
            if ($memberId === '') {
                throw new InvalidArgumentException('A single member ID is required for single audience type.');
            }
            if (preg_match('/^\+?[0-9]{7,15}$/', $memberId)) {
                throw new InvalidArgumentException('Arbitrary phone numbers are not allowed as member audience identifiers.');
            }

            $recipients = $channel === 'email' && method_exists($this->model, 'getEmailRecipientsByIds')
                ? $this->model->getEmailRecipientsByIds([$memberId], $tenantId, $branchId)
                : $this->model->getSmsRecipientsByIds([$memberId], $tenantId, $branchId);
            if (count($recipients) !== 1) {
                throw new InvalidArgumentException('Audience member is unavailable in the authenticated tenant or active branch.');
            }

            return [
                'audience_type' => 'single',
                'member_id' => $memberId,
                'selected_member_ids' => null,
                'filter_definition' => null,
            ];
        }

        if ($audienceType === 'selected') {
            $memberIds = $audienceData['selected_member_ids'] ?? $audienceData['member_ids'] ?? [];
            if (!is_array($memberIds) || empty($memberIds)) {
                throw new InvalidArgumentException('At least one member ID must be selected.');
            }

            $sanitizedIds = [];
            foreach ($memberIds as $mid) {
                $trimmed = trim((string) $mid);
                if ($trimmed === '') {
                    continue;
                }
                if (preg_match('/^\+?[0-9]{7,15}$/', $trimmed)) {
                    throw new InvalidArgumentException('Arbitrary phone numbers are not allowed as member audience identifiers.');
                }
                $sanitizedIds[] = $trimmed;
            }
            $sanitizedIds = array_values(array_unique($sanitizedIds));
            if (empty($sanitizedIds)) {
                throw new InvalidArgumentException('No valid member IDs provided for audience.');
            }

            $recipients = $channel === 'email' && method_exists($this->model, 'getEmailRecipientsByIds')
                ? $this->model->getEmailRecipientsByIds($sanitizedIds, $tenantId, $branchId)
                : $this->model->getSmsRecipientsByIds($sanitizedIds, $tenantId, $branchId);
            if (count($recipients) !== count($sanitizedIds)) {
                throw new InvalidArgumentException('One or more selected audience members are unavailable in the authenticated tenant or active branch.');
            }

            return [
                'audience_type' => 'selected',
                'member_id' => null,
                'selected_member_ids' => json_encode($sanitizedIds),
                'filter_definition' => null,
            ];
        }

        if ($audienceType === 'filter') {
            $rawFilter = $audienceData['filter_definition'] ?? $audienceData['filters'] ?? [];
            if (is_string($rawFilter)) {
                $decoded = json_decode($rawFilter, true);
                if (!is_array($decoded)) {
                    throw new InvalidArgumentException('Filter definition must be a valid JSON object.');
                }
                $rawFilter = $decoded;
            }
            if (!is_array($rawFilter)) {
                throw new InvalidArgumentException('Filter definition must be an object.');
            }

            // Only allow safe known keys
            $allowedKeys = ['status', 'gender', 'marital_status', 'department_id', 'branch_id'];
            $sanitizedFilter = [];
            foreach ($rawFilter as $k => $v) {
                if (in_array(strtolower($k), $allowedKeys, true) && is_scalar($v)) {
                    $sanitizedFilter[strtolower($k)] = trim((string) $v);
                }
            }

            return [
                'audience_type' => 'filter',
                'member_id' => null,
                'selected_member_ids' => null,
                'filter_definition' => json_encode($sanitizedFilter),
            ];
        }

        throw new InvalidArgumentException('Unsupported audience type.');
    }

    public function resolveAudienceMemberIds(object $audience, string $tenantId, ?string $branchId): array
    {
        $type = $audience->audience_type ?? 'selected';
        if ($type === 'single') {
            return !empty($audience->member_id) ? [$audience->member_id] : [];
        }

        if ($type === 'selected') {
            if (empty($audience->selected_member_ids)) {
                return [];
            }
            $ids = is_string($audience->selected_member_ids) ? json_decode($audience->selected_member_ids, true) : (array) $audience->selected_member_ids;
            return is_array($ids) ? $ids : [];
        }

        if ($type === 'filter') {
            // For Phase 2A filter resolution
            $filterDef = is_string($audience->filter_definition) ? json_decode($audience->filter_definition, true) : (array) $audience->filter_definition;
            if (!is_array($filterDef)) {
                return [];
            }
            return $this->model->getFilteredMemberIds($tenantId, $branchId, $filterDef);
        }

        return [];
    }

    public function executeImmediate(
        string $campaignId,
        string $tenantId,
        string $userId,
        ?string $branchId,
        $gateway = null,
        string $churchName = 'Gatherly',
        ?string $runToken = null,
        ?string $channel = null
    ): array {
        $campaign = $this->model->getFollowUpCampaignById($campaignId, $tenantId);
        if (!$campaign) {
            throw new RuntimeException('Campaign not found or access denied.');
        }

        $persistedChannel = strtolower(trim((string) ($campaign->channel ?? 'email')));
        if (!in_array($persistedChannel, ['email', 'sms'], true)) {
            throw new RuntimeException('Campaign has an unsupported saved delivery channel.');
        }
        if ($channel !== null && strtolower(trim($channel)) !== $persistedChannel) {
            throw new RuntimeException('Execution channel must match the saved campaign channel.');
        }
        $channel = $persistedChannel;
        $branchId = !empty($campaign->branch_id) ? (string) $campaign->branch_id : null;

        if ($channel === 'email') {
            return $this->executeEmailImmediate($campaignId, $tenantId, $userId, $branchId, $churchName, $runToken);
        }
        if ($this->smsService === null) {
            throw new RuntimeException('SMS service is not initialized.');
        }

        $steps = $this->model->getFollowUpSteps($campaignId, $tenantId);
        if (empty($steps)) {
            throw new RuntimeException('Campaign has no steps configured.');
        }

        $step = $steps[0]; // Immediate execution executes the initial step
        $occurrence = trim((string) ($runToken ?: 'run_1'));

        if (in_array($campaign->status, ['paused', 'archived'], true)) {
            throw new RuntimeException("Cannot execute campaign in '{$campaign->status}' status.");
        }

        if ($campaign->status === 'completed') {
            $audience = $this->model->getFollowUpAudience($campaignId, $tenantId);
            $memberIds = $audience ? $this->resolveAudienceMemberIds($audience, $tenantId, $branchId) : [];
            $skippedResults = [];
            foreach ($memberIds as $mid) {
                $idempotencyKey = hash('sha256', "{$campaignId}:{$step->step_id}:{$mid}:{$occurrence}");
                $existingExec = $this->model->getExecutionByIdempotencyKey($idempotencyKey, $tenantId);
                if ($existingExec) {
                    $skippedResults[] = [
                        'member_id' => $mid,
                        'status' => $existingExec->status,
                        'sms_message_id' => $existingExec->sms_message_id,
                        'duplicate' => true,
                    ];
                }
            }
            if (!empty($skippedResults)) {
                return [
                    'campaign_id' => $campaignId,
                    'step_id' => $step->step_id,
                    'execution_occurrence' => $occurrence,
                    'total_recipients' => count($memberIds),
                    'queued' => 0,
                    'failed' => 0,
                    'skipped_duplicates' => count($skippedResults),
                    'results' => $skippedResults,
                    'message' => 'Duplicate request; campaign was already completed for this occurrence.',
                ];
            }
            throw new RuntimeException("Cannot execute campaign in 'completed' status.");
        }
        $audience = $this->model->getFollowUpAudience($campaignId, $tenantId);
        if (!$audience) {
            throw new RuntimeException('Campaign has no audience configured.');
        }

        $memberIds = $this->resolveAudienceMemberIds($audience, $tenantId, $branchId);
        if (empty($memberIds)) {
            throw new RuntimeException('No recipients resolved for this campaign audience.');
        }

        $recipients = $this->model->getSmsRecipientsByIds($memberIds, $tenantId, $branchId);
        if (empty($recipients)) {
            throw new RuntimeException('No active recipients available in the authenticated context.');
        }

        $occurrence = trim((string) ($runToken ?: 'run_1'));
        $recipientsToSend = [];
        $skippedResults = [];
        $skippedConsentResults = [];

        foreach ($recipients as $recipient) {
            $recipientArray = (array) $recipient;
            $mid = (string) ($recipientArray['member_id'] ?? '');
            if (!method_exists($this->model, 'hasMemberCommunicationConsent') ||
                !$this->model->hasMemberCommunicationConsent($mid, $tenantId, 'sms')) {
                $skippedConsentResults[] = [
                    'member_id' => $mid,
                    'member_name' => trim(($recipientArray['first_name'] ?? '') . ' ' . ($recipientArray['last_name'] ?? '')),
                    'status' => 'skipped',
                    'reason' => 'Member has not explicitly opted in to SMS.',
                ];
                continue;
            }
            $idempotencyKey = hash('sha256', "{$campaignId}:{$step->step_id}:{$mid}:{$occurrence}");

            $existingExec = $this->model->getExecutionByIdempotencyKey($idempotencyKey, $tenantId);
            if ($existingExec && in_array($existingExec->status, ['sent', 'processing'], true)) {
                $skippedResults[] = [
                    'member_id' => $mid,
                    'member_name' => trim(($recipientArray['first_name'] ?? '') . ' ' . ($recipientArray['last_name'] ?? '')),
                    'status' => $existingExec->status,
                    'sms_message_id' => $existingExec->sms_message_id,
                    'duplicate' => true,
                ];
                continue;
            }

            $recipientsToSend[] = $recipient;
        }

        if (empty($recipientsToSend)) {
            return [
                'campaign_id' => $campaignId,
                'step_id' => $step->step_id,
                'execution_occurrence' => $occurrence,
                'total_recipients' => count($recipients),
                'queued' => 0,
                'failed' => 0,
                'skipped_duplicates' => count($skippedResults),
                'skipped_consent' => count($skippedConsentResults),
                'results' => array_merge($skippedResults, $skippedConsentResults),
                'message' => !empty($skippedConsentResults)
                    ? 'No additional SMS was sent to members without recorded opt-in consent.'
                    : 'All recipients were previously dispatched for this occurrence.',
            ];
        }

        // Create execution rows in scheduled/processing state
        $executionMap = [];
        foreach ($recipientsToSend as $recipient) {
            $mid = (string) ($recipient->member_id ?? $recipient['member_id']);
            $idempotencyKey = hash('sha256', "{$campaignId}:{$step->step_id}:{$mid}:{$occurrence}");
            $executionId = $this->model->createFollowUpExecution([
                'idempotency_key' => $idempotencyKey,
                'campaign_id' => $campaignId,
                'step_id' => $step->step_id,
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'member_id' => $mid,
                'status' => 'processing',
                'started_at' => date('Y-m-d H:i:s'),
            ]);
            $executionMap[$mid] = $executionId;
        }

        $smsRequestId = substr(hash('sha256', "followup:{$campaignId}:{$step->step_id}:{$occurrence}"), 0, 32);

        $sendResult = $this->smsService->send(
            $recipientsToSend,
            $step->message_template,
            $tenantId,
            $userId,
            $branchId,
            $smsRequestId,
            $gateway,
            $churchName
        );

        // Update each execution record
        foreach ($sendResult['results'] as $res) {
            $mid = (string) ($res['member_id'] ?? '');
            $execId = $executionMap[$mid] ?? null;
            if ($execId) {
                $status = ($res['status'] === 'queued') ? 'sent' : 'failed';
                $this->model->updateFollowUpExecution(
                    $execId,
                    $tenantId,
                    $status,
                    $res['sms_message_id'] ?? null,
                    $res['error_message'] ?? null
                );
            }
        }

        // If only 1 step in sequence, complete the campaign
        if (count($steps) === 1) {
            $this->model->updateFollowUpCampaignStatus($campaignId, $tenantId, 'completed');
        } elseif ($campaign->status === 'draft') {
            $this->model->updateFollowUpCampaignStatus($campaignId, $tenantId, 'active');
        }

        return [
            'campaign_id' => $campaignId,
            'step_id' => $step->step_id,
            'execution_occurrence' => $occurrence,
            'total_recipients' => count($recipients),
            'queued' => $sendResult['queued'] ?? 0,
            'failed' => $sendResult['failed'] ?? 0,
            'skipped_duplicates' => count($skippedResults),
            'skipped_consent' => count($skippedConsentResults),
            'results' => array_merge($skippedResults, $skippedConsentResults, $sendResult['results'] ?? []),
        ];
    }

    public function executeEmailImmediate(
        string $campaignId,
        string $tenantId,
        string $userId,
        ?string $branchId,
        string $churchName,
        ?string $runToken = null
    ): array {
        $campaign = $this->model->getFollowUpCampaignById($campaignId, $tenantId);
        if (!$campaign) {
            throw new RuntimeException('Campaign not found or access denied.');
        }

        $steps = $this->model->getFollowUpSteps($campaignId, $tenantId);
        if (empty($steps)) {
            throw new RuntimeException('Campaign has no steps configured.');
        }

        $step = $steps[0];
        $occurrence = trim((string) ($runToken ?: 'run_1'));

        if (in_array($campaign->status, ['paused', 'archived'], true)) {
            throw new RuntimeException("Cannot execute campaign in '{$campaign->status}' status.");
        }

        $audience = $this->model->getFollowUpAudience($campaignId, $tenantId);
        if (!$audience) {
            throw new RuntimeException('Campaign has no audience configured.');
        }

        $memberIds = $this->resolveAudienceMemberIds($audience, $tenantId, $branchId);
        if (empty($memberIds)) {
            throw new RuntimeException('No recipients resolved for this campaign audience.');
        }

        $recipients = method_exists($this->model, 'getEmailRecipientsByIds')
            ? $this->model->getEmailRecipientsByIds($memberIds, $tenantId, $branchId)
            : $this->model->getSmsRecipientsByIds($memberIds, $tenantId, $branchId);

        if (empty($recipients)) {
            throw new RuntimeException('No active recipients available in the authenticated context.');
        }

        $recipientsToSend = [];
        $skippedResults = [];

        foreach ($recipients as $recipient) {
            $recipientArray = (array) $recipient;
            $mid = (string) ($recipientArray['member_id'] ?? '');
            $idempotencyKey = hash('sha256', "email:{$campaignId}:{$step->step_id}:{$mid}:{$occurrence}");

            $existingExec = $this->model->getExecutionByIdempotencyKey($idempotencyKey, $tenantId);
            if ($existingExec && in_array($existingExec->status, ['sent', 'processing'], true)) {
                $skippedResults[] = [
                    'member_id' => $mid,
                    'member_name' => trim(($recipientArray['first_name'] ?? '') . ' ' . ($recipientArray['last_name'] ?? '')),
                    'email' => $recipientArray['email'] ?? '',
                    'status' => $existingExec->status,
                    'duplicate' => true,
                ];
                continue;
            }

            $recipientsToSend[] = $recipient;
        }

        if (empty($recipientsToSend)) {
            return [
                'campaign_id' => $campaignId,
                'step_id' => $step->step_id,
                'execution_occurrence' => $occurrence,
                'total_recipients' => count($recipients),
                'queued' => 0,
                'failed' => 0,
                'skipped_duplicates' => count($skippedResults),
                'results' => $skippedResults,
                'message' => 'All recipients were previously dispatched for this occurrence.',
            ];
        }

        $executionMap = [];
        foreach ($recipientsToSend as $recipient) {
            $mid = (string) ($recipient->member_id ?? $recipient['member_id']);
            $idempotencyKey = hash('sha256', "email:{$campaignId}:{$step->step_id}:{$mid}:{$occurrence}");
            $executionId = $this->model->createFollowUpExecution([
                'idempotency_key' => $idempotencyKey,
                'campaign_id' => $campaignId,
                'step_id' => $step->step_id,
                'tenant_id' => $tenantId,
                'branch_id' => $branchId,
                'member_id' => $mid,
                'status' => 'processing',
                'started_at' => date('Y-m-d H:i:s'),
            ]);
            $executionMap[$mid] = $executionId;
        }

        if (!$this->emailService) {
            if (!class_exists('EmailService')) {
                require_once (defined('APPROOT') ? APPROOT . '/services/EmailService.php' : __DIR__ . '/EmailService.php');
            }
            $this->emailService = new EmailService($this->model->db ?? null);
        }

        $stepSubject = !empty($step->subject)
            ? $step->subject
            : ($campaign->name ? $campaign->name : "Message from {$churchName}");

        $sendResult = $this->emailService->sendCampaign(
            $recipientsToSend,
            $stepSubject,
            $step->message_template,
            $churchName,
            $tenantId,
            $branchId,
            $userId
        );

        foreach ($sendResult['results'] as $res) {
            $mid = (string) ($res['member_id'] ?? '');
            $execId = $executionMap[$mid] ?? null;
            if ($execId) {
                $status = ($res['status'] === 'sent') ? 'sent' : 'failed';
                $this->model->updateFollowUpExecution(
                    $execId,
                    $tenantId,
                    $status,
                    null,
                    $res['error_message'] ?? null
                );
            }
        }

        if (count($steps) === 1) {
            $this->model->updateFollowUpCampaignStatus($campaignId, $tenantId, 'completed');
        }

        return [
            'campaign_id' => $campaignId,
            'step_id' => $step->step_id,
            'execution_occurrence' => $occurrence,
            'total_recipients' => count($recipients),
            'queued' => $sendResult['sent'],
            'failed' => $sendResult['failed'],
            'skipped_duplicates' => count($skippedResults),
            'results' => $sendResult['results'],
            'channel' => 'email'
        ];
    }
}
