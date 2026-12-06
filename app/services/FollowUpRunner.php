<?php

class FollowUpRunner
{
    private $model;
    private $smsService;
    private $triggerService;
    private $emailService;

    public function __construct(
        User $model,
        ?SmsMessageService $smsService = null,
        ?FollowUpTriggerService $triggerService = null,
        $emailService = null
    ) {
        $this->model = $model;
        $this->smsService = $smsService;
        $this->triggerService = $triggerService ?: new FollowUpTriggerService($model);
        if ($emailService) {
            $this->emailService = $emailService;
        } elseif (class_exists('EmailService')) {
            $this->emailService = new EmailService($model->db ?? null);
        }
    }

    public static function isRetryableError(string $errorMessage): bool
    {
        $err = strtolower($errorMessage);
        $permanentIndicators = [
            'invalid phone',
            'invalid recipient',
            'gateway not configured',
            'gateway disabled',
            'unsupported provider',
            'invalid credentials',
            'unauthorized',
            'forbidden',
            'template error',
            'unsupported variable',
            'branch mismatch',
        ];

        foreach ($permanentIndicators as $indicator) {
            if (strpos($err, $indicator) !== false) {
                return false;
            }
        }

        return true;
    }

    public function run(?string $tenantId = null, int $limit = 50): array
    {
        // 0. Recover any stuck processing leases from previous unexpected worker exits
        $recoveredStuck = $this->model->recoverStuckFollowUpExecutions(900);

        // 1. Evaluate time-based triggers
        $scheduledCount = $this->triggerService->evaluateScheduledCampaigns($tenantId);
        $birthdayCount = $this->triggerService->evaluateBirthdayTriggers($tenantId);
        $monthlyCount = method_exists($this->triggerService, 'evaluateMonthlyTriggers') ? $this->triggerService->evaluateMonthlyTriggers($tenantId) : 0;
        $yearlyCount = method_exists($this->triggerService, 'evaluateYearlyTriggers') ? $this->triggerService->evaluateYearlyTriggers($tenantId) : 0;
        $inactiveCount = $this->triggerService->evaluateInactiveMemberTriggers($tenantId);

        // 2. Query due executions
        $dueBefore = date('Y-m-d H:i:s');
        $dueExecutions = $this->model->getDueFollowUpExecutions($tenantId, $limit, $dueBefore);

        $stats = [
            'recovered_stuck' => $recoveredStuck,
            'evaluated_scheduled' => $scheduledCount,
            'evaluated_birthdays' => $birthdayCount,
            'evaluated_monthly' => $monthlyCount,
            'evaluated_yearly' => $yearlyCount,
            'evaluated_inactive' => $inactiveCount,
            'total_due' => count($dueExecutions),
            'processed' => 0,
            'sent' => 0,
            'retried' => 0,
            'failed' => 0,
            'skipped' => 0,
            'cancelled' => 0,
            'results' => [],
        ];

        foreach ($dueExecutions as $execution) {
            $outcome = $this->processExecution($execution);
            $stats['processed']++;
            $stats[$outcome['status']] = ($stats[$outcome['status']] ?? 0) + 1;
            $stats['results'][] = $outcome;
        }

        return $stats;
    }

    public function processExecution(object $execution): array
    {
        $execId = (string) $execution->execution_id;
        $tenantId = (string) $execution->tenant_id;

        // Concurrency lease: atomically claim execution
        $claimed = $this->model->claimFollowUpExecution($execId, $tenantId);
        if (!$claimed) {
            return [
                'execution_id' => $execId,
                'status' => 'skipped',
                'reason' => 'Already claimed or no longer scheduled',
            ];
        }

        // Verify campaign
        $campaign = $this->model->getFollowUpCampaignById($execution->campaign_id, $tenantId);
        if (!$campaign) {
            $this->model->updateFollowUpExecution($execId, $tenantId, 'failed', null, 'Campaign not found');
            return ['execution_id' => $execId, 'status' => 'failed', 'reason' => 'Campaign not found'];
        }

        // Check campaign status
        if ($campaign->status === 'paused') {
            // Revert status to scheduled so it does not send while paused
            $this->model->updateFollowUpExecution($execId, $tenantId, 'scheduled', null, 'Execution deferred while campaign is paused');
            return ['execution_id' => $execId, 'status' => 'skipped', 'reason' => 'Campaign is paused'];
        }

        if (in_array($campaign->status, ['archived', 'completed'], true)) {
            $this->model->updateFollowUpExecution($execId, $tenantId, 'cancelled', null, "Campaign is {$campaign->status}");
            return ['execution_id' => $execId, 'status' => 'cancelled', 'reason' => "Campaign is {$campaign->status}"];
        }

        if ($campaign->status !== 'active') {
            $this->model->updateFollowUpExecution($execId, $tenantId, 'scheduled', null, "Campaign in {$campaign->status} state");
            return ['execution_id' => $execId, 'status' => 'skipped', 'reason' => "Campaign in {$campaign->status} state"];
        }

        // Verify step
        $step = $this->model->getFollowUpStepById($execution->step_id, $tenantId);
        if (!$step || empty($step->is_active)) {
            $this->model->updateFollowUpExecution($execId, $tenantId, 'cancelled', null, 'Step not found or deactivated');
            return ['execution_id' => $execId, 'status' => 'cancelled', 'reason' => 'Step not found or deactivated'];
        }

        $channel = strtolower(trim((string) ($campaign->channel ?? 'email')));
        if (!in_array($channel, ['email', 'sms'], true)) {
            $this->model->updateFollowUpExecution($execId, $tenantId, 'cancelled', null, 'Unsupported saved campaign channel');
            return ['execution_id' => $execId, 'status' => 'cancelled', 'reason' => 'Unsupported saved campaign channel'];
        }
        $tenant = $this->model->getTenantById($tenantId);
        $churchName = $tenant ? $tenant->name : 'Gatherly Church';

        if ($channel === 'email') {
            $recipients = method_exists($this->model, 'getEmailRecipientsByIds')
                ? $this->model->getEmailRecipientsByIds([$execution->member_id], $tenantId, $campaign->branch_id)
                : $this->model->getSmsRecipientsByIds([$execution->member_id], $tenantId, $campaign->branch_id);

            if (empty($recipients)) {
                $this->model->updateFollowUpExecution($execId, $tenantId, 'failed', null, 'Member not eligible, inactive, or branch mismatch');
                return ['execution_id' => $execId, 'status' => 'failed', 'reason' => 'Member not eligible or branch mismatch'];
            }
            $recipient = $recipients[0];

            if (empty($recipient->email) || strpos($recipient->email, '@') === false) {
                $this->model->updateFollowUpExecution($execId, $tenantId, 'failed', null, 'Member has no valid email address on file');
                return ['execution_id' => $execId, 'status' => 'failed', 'reason' => 'No valid email address'];
            }

            if (!$this->emailService) {
                if (!class_exists('EmailService')) {
                    require_once (defined('APPROOT') ? APPROOT . '/services/EmailService.php' : dirname(__DIR__) . '/services/EmailService.php');
                }
                $this->emailService = new EmailService($this->model->db ?? null);
            }

            $stepSubject = !empty($step->subject)
                ? $step->subject
                : ($campaign->name ?: "Message from {$churchName}");

            try {
                $sendResult = $this->emailService->sendCampaign(
                    [$recipient],
                    $stepSubject,
                    $step->message_template,
                    $churchName,
                    $tenantId,
                    $campaign->branch_id,
                    (string) ($campaign->created_by ?? 'system_runner')
                );

                $resultItem = $sendResult['results'][0] ?? null;
                $isSent = ($resultItem && $resultItem['status'] === 'sent');

                if ($isSent) {
                    $this->model->updateFollowUpExecution($execId, $tenantId, 'sent', null, null);
                    $this->scheduleNextStep($execution, $campaign, (int) $step->step_order);
                    return [
                        'execution_id' => $execId,
                        'status' => 'sent',
                        'email' => $recipient->email,
                    ];
                }

                $errMsg = $resultItem['error_message'] ?? 'Email delivery rejected';
                return $this->handleFailure($execution, $errMsg);
            } catch (Throwable $e) {
                return $this->handleFailure($execution, $e->getMessage());
            }
        }

        // SMS Dispatch
        $recipients = $this->model->getSmsRecipientsByIds([$execution->member_id], $tenantId, $campaign->branch_id);
        if (empty($recipients)) {
            $this->model->updateFollowUpExecution($execId, $tenantId, 'failed', null, 'Member not eligible, inactive, or branch mismatch');
            return ['execution_id' => $execId, 'status' => 'failed', 'reason' => 'Member not eligible or branch mismatch'];
        }
        $recipient = $recipients[0];

        // Fail closed: SMS follow-ups require explicit opt-in for this tenant/member.
        if (!method_exists($this->model, 'hasMemberCommunicationConsent') ||
            !$this->model->hasMemberCommunicationConsent((string) $execution->member_id, $tenantId, 'sms')) {
            $reason = 'Member has not explicitly opted in to SMS.';
            $this->model->updateFollowUpExecution($execId, $tenantId, 'cancelled', null, $reason);
            return ['execution_id' => $execId, 'status' => 'skipped', 'reason' => $reason];
        }

        // Resolve SMS gateway
        $gatewayRow = $this->model->getTenantSmsGateway($tenantId);
        if (!$gatewayRow || empty($gatewayRow->enabled)) {
            $this->model->updateFollowUpExecution($execId, $tenantId, 'failed', null, 'Tenant SMS gateway not configured or disabled');
            return ['execution_id' => $execId, 'status' => 'failed', 'reason' => 'Tenant SMS gateway not configured or disabled'];
        }

        if ($this->smsService === null) {
            $this->model->updateFollowUpExecution($execId, $tenantId, 'failed', null, 'SMS service not initialized');
            return ['execution_id' => $execId, 'status' => 'failed', 'reason' => 'SMS service not initialized'];
        }

        // Send SMS
        $requestId = substr(hash('sha256', "runner:{$execId}:" . ($execution->retry_count ?? 0)), 0, 32);

        try {
            $sendResult = $this->smsService->send(
                [$recipient],
                $step->message_template,
                $tenantId,
                'system_runner',
                $campaign->branch_id,
                $requestId,
                (array) $gatewayRow,
                $churchName
            );

            $resultItem = $sendResult['results'][0] ?? null;
            $isSent = $resultItem && in_array($resultItem['status'], ['queued', 'sent'], true);

            if ($isSent) {
                $smsMessageId = $resultItem['sms_message_id'] ?? null;
                $this->model->updateFollowUpExecution($execId, $tenantId, 'sent', $smsMessageId, null);

                // Record communication usage (Pay-as-you-go tracking, NO WALLET)
                try {
                    require_once APPROOT . '/services/CommunicationUsageService.php';
                    $commUsageService = new CommunicationUsageService($this->model->db ?? null);
                    $commUsageService->recordUsage([
                        'tenant_id' => $tenantId,
                        'branch_id' => $campaign->branch_id,
                        'campaign_id' => $campaign->campaign_id,
                        'message_id' => $smsMessageId,
                        'channel' => 'sms',
                        'provider' => $gatewayRow->provider ?? 'termii',
                        'provider_message_id' => $resultItem['provider_message_id'] ?? null,
                        'message_category' => 'follow_up',
                        'recipient_phone' => $recipient->phone ?? null,
                        'recipient_count' => 1,
                        'dispatch_status' => 'dispatched',
                        'delivery_status' => 'sent',
                        'estimated_cost' => CommunicationUsageService::RATE_SMS_PER_PAGE
                    ]);
                } catch (Throwable $e) {
                    // Do not block dispatch outcome if tracking logger encounters an issue
                }

                // Schedule next step if available
                $this->scheduleNextStep($execution, $campaign, (int) $step->step_order);

                return [
                    'execution_id' => $execId,
                    'status' => 'sent',
                    'sms_message_id' => $smsMessageId,
                ];
            }

            // SMS dispatch failed
            $errMsg = $resultItem['error_message'] ?? 'SMS dispatch rejected';
            return $this->handleFailure($execution, $errMsg);

        } catch (Throwable $e) {
            return $this->handleFailure($execution, $e->getMessage());
        }
    }

    private function handleFailure(object $execution, string $errorMessage): array
    {
        $execId = (string) $execution->execution_id;
        $tenantId = (string) $execution->tenant_id;
        $retryCount = (int) ($execution->retry_count ?? 0);

        $isRetryable = self::isRetryableError($errorMessage);

        if ($isRetryable && $retryCount < 3) {
            $nextAttempt = $retryCount + 1;
            // Exponential backoff: 300s (5min), 900s (15min), 2700s (45min)
            $delay = 300 * (3 ** ($retryCount));
            $this->model->recordFollowUpExecutionRetry($execId, $tenantId, $nextAttempt, $errorMessage, $delay);
            return [
                'execution_id' => $execId,
                'status' => 'retried',
                'retry_count' => $nextAttempt,
                'reason' => $errorMessage,
            ];
        }

        $this->model->updateFollowUpExecution($execId, $tenantId, 'failed', null, $errorMessage);
        return [
            'execution_id' => $execId,
            'status' => 'failed',
            'reason' => $errorMessage,
        ];
    }

    private function scheduleNextStep(object $currentExecution, object $campaign, int $currentStepOrder): ?string
    {
        $nextStep = $this->model->getNextFollowUpStep($campaign->campaign_id, $campaign->tenant_id, $currentStepOrder);
        if (!$nextStep) {
            return null;
        }

        $delaySeconds = FollowUpTriggerService::calculateDelaySeconds(
            (int) ($nextStep->delay_amount ?? 0),
            (string) ($nextStep->delay_unit ?? 'minutes')
        );
        $scheduledAt = date('Y-m-d H:i:s', time() + $delaySeconds);

        $nextIdempotencyKey = hash('sha256', "{$campaign->campaign_id}:{$nextStep->step_id}:{$currentExecution->member_id}:step_{$nextStep->step_order}");

        $existing = $this->model->getExecutionByIdempotencyKey($nextIdempotencyKey, $campaign->tenant_id);
        if ($existing) {
            return null;
        }

        return $this->model->createFollowUpExecution([
            'idempotency_key' => $nextIdempotencyKey,
            'campaign_id' => $campaign->campaign_id,
            'step_id' => $nextStep->step_id,
            'tenant_id' => $campaign->tenant_id,
            'branch_id' => $campaign->branch_id,
            'member_id' => $currentExecution->member_id,
            'status' => 'scheduled',
            'scheduled_at' => $scheduledAt,
        ]);
    }
}
