<?php

class FollowUpTriggerService
{
    private $model;
    private $followUpService;

    public function __construct(User $model, ?FollowUpService $followUpService = null)
    {
        $this->model = $model;
        $this->followUpService = $followUpService;
    }

    public static function calculateDelaySeconds(int $amount, string $unit): int
    {
        if ($amount <= 0) {
            return 0;
        }

        switch (strtolower(trim($unit))) {
            case 'weeks':
                return $amount * 7 * 86400;
            case 'days':
                return $amount * 86400;
            case 'hours':
                return $amount * 3600;
            case 'minutes':
            default:
                return $amount * 60;
        }
    }

    public function onNewMemberCreated($member, string $tenantId, ?string $branchId = null): array
    {
        $memberArray = (array) $member;
        $memberId = (string) ($memberArray['member_id'] ?? '');
        if ($memberId === '') {
            return [];
        }

        $campaigns = $this->model->getFollowUpCampaignsByTrigger($tenantId, 'new_member', $branchId);
        $enqueued = [];

        foreach ($campaigns as $campaign) {
            if ($campaign->status !== 'active') {
                continue;
            }

            // Branch isolation: branch-specific campaign only matches members of that branch
            if (!empty($campaign->branch_id) && $branchId !== null && $campaign->branch_id !== $branchId) {
                continue;
            }

            $steps = $this->model->getFollowUpSteps($campaign->campaign_id, $tenantId);
            if (empty($steps)) {
                continue;
            }

            $step1 = $steps[0];
            $occurrence = 'new_member';
            $idempotencyKey = hash('sha256', "{$campaign->campaign_id}:{$step1->step_id}:{$memberId}:{$occurrence}");

            $existing = $this->model->getExecutionByIdempotencyKey($idempotencyKey, $tenantId);
            if ($existing) {
                continue;
            }

            $delaySeconds = self::calculateDelaySeconds((int) ($step1->delay_amount ?? 0), (string) ($step1->delay_unit ?? 'minutes'));
            $scheduledAt = date('Y-m-d H:i:s', time() + $delaySeconds);

            $executionId = $this->model->createFollowUpExecution([
                'idempotency_key' => $idempotencyKey,
                'campaign_id' => $campaign->campaign_id,
                'step_id' => $step1->step_id,
                'tenant_id' => $tenantId,
                'branch_id' => $campaign->branch_id ?: $branchId,
                'member_id' => $memberId,
                'status' => 'scheduled',
                'scheduled_at' => $scheduledAt,
            ]);

            if ($executionId) {
                $enqueued[] = $executionId;
            }
        }

        return $enqueued;
    }

    public function onEventAttended(string $memberId, string $eventId, string $tenantId, ?string $branchId = null): array
    {
        $campaigns = $this->model->getFollowUpCampaignsByTrigger($tenantId, 'event_attended', $branchId);
        $enqueued = [];

        foreach ($campaigns as $campaign) {
            if ($campaign->status !== 'active') {
                continue;
            }

            if (!empty($campaign->branch_id) && $branchId !== null && $campaign->branch_id !== $branchId) {
                continue;
            }

            $config = $this->parseTriggerConfig($campaign);
            $targetEventId = (string) ($config['event_id'] ?? '');
            if ($targetEventId === '' || $targetEventId !== $eventId) {
                continue;
            }

            $steps = $this->model->getFollowUpSteps($campaign->campaign_id, $tenantId);
            if (empty($steps)) {
                continue;
            }

            $step1 = $steps[0];
            $occurrence = "event_{$eventId}";
            $idempotencyKey = hash('sha256', "{$campaign->campaign_id}:{$step1->step_id}:{$memberId}:{$occurrence}");

            $existing = $this->model->getExecutionByIdempotencyKey($idempotencyKey, $tenantId);
            if ($existing) {
                continue;
            }

            $delaySeconds = self::calculateDelaySeconds((int) ($step1->delay_amount ?? 0), (string) ($step1->delay_unit ?? 'minutes'));
            $scheduledAt = date('Y-m-d H:i:s', time() + $delaySeconds);

            $executionId = $this->model->createFollowUpExecution([
                'idempotency_key' => $idempotencyKey,
                'campaign_id' => $campaign->campaign_id,
                'step_id' => $step1->step_id,
                'tenant_id' => $tenantId,
                'branch_id' => $campaign->branch_id ?: $branchId,
                'member_id' => $memberId,
                'status' => 'scheduled',
                'scheduled_at' => $scheduledAt,
            ]);

            if ($executionId) {
                $enqueued[] = $executionId;
            }
        }

        return $enqueued;
    }

    public function evaluateBirthdayTriggers(?string $tenantId = null): int
    {
        $campaigns = $this->model->getFollowUpCampaignsByTrigger($tenantId, 'birthday');
        $enqueuedCount = 0;

        foreach ($campaigns as $campaign) {
            if ($campaign->status !== 'active') {
                continue;
            }

            $config = $this->parseTriggerConfig($campaign);
            $daysBefore = max(0, (int) ($config['days_before'] ?? 0));

            $tzName = $campaign->timezone ?: 'Africa/Lagos';
            try {
                $tz = new DateTimeZone($tzName);
            } catch (Throwable $e) {
                $tz = new DateTimeZone('Africa/Lagos');
            }

            $nowLocal = new DateTime('now', $tz);
            $targetDate = (clone $nowLocal)->modify("+{$daysBefore} days");
            $targetMonthDay = $targetDate->format('m-d');
            $occurrenceYear = $nowLocal->format('Y');

            $steps = $this->model->getFollowUpSteps($campaign->campaign_id, $campaign->tenant_id);
            if (empty($steps)) {
                continue;
            }
            $step1 = $steps[0];

            $members = $this->model->getMembersWithBirthday($campaign->tenant_id, $targetMonthDay, $campaign->branch_id);

            foreach ($members as $member) {
                $mid = (string) ($member->member_id ?? $member['member_id']);
                $occurrence = "birthday_{$occurrenceYear}";
                $idempotencyKey = hash('sha256', "{$campaign->campaign_id}:{$step1->step_id}:{$mid}:{$occurrence}");

                $existing = $this->model->getExecutionByIdempotencyKey($idempotencyKey, $campaign->tenant_id);
                if ($existing) {
                    continue;
                }

                $delaySeconds = self::calculateDelaySeconds((int) ($step1->delay_amount ?? 0), (string) ($step1->delay_unit ?? 'minutes'));
                $scheduledAt = date('Y-m-d H:i:s', time() + $delaySeconds);

                $executionId = $this->model->createFollowUpExecution([
                    'idempotency_key' => $idempotencyKey,
                    'campaign_id' => $campaign->campaign_id,
                    'step_id' => $step1->step_id,
                    'tenant_id' => $campaign->tenant_id,
                    'branch_id' => $campaign->branch_id,
                    'member_id' => $mid,
                    'status' => 'scheduled',
                    'scheduled_at' => $scheduledAt,
                ]);

                if ($executionId) {
                    $enqueuedCount++;
                }
            }
        }

        return $enqueuedCount;
    }

    public function evaluateInactiveMemberTriggers(?string $tenantId = null): int
    {
        $campaigns = $this->model->getFollowUpCampaignsByTrigger($tenantId, 'inactive_member');
        $enqueuedCount = 0;

        foreach ($campaigns as $campaign) {
            if ($campaign->status !== 'active') {
                continue;
            }

            $config = $this->parseTriggerConfig($campaign);
            $daysInactive = max(1, (int) ($config['days_inactive'] ?? 14));

            $tzName = $campaign->timezone ?: 'Africa/Lagos';
            try {
                $tz = new DateTimeZone($tzName);
            } catch (Throwable $e) {
                $tz = new DateTimeZone('Africa/Lagos');
            }

            $nowLocal = new DateTime('now', $tz);
            $refDate = $nowLocal->format('Y-m-d');

            $steps = $this->model->getFollowUpSteps($campaign->campaign_id, $campaign->tenant_id);
            if (empty($steps)) {
                continue;
            }
            $step1 = $steps[0];

            $members = $this->model->getMembersWithInactivity($campaign->tenant_id, $daysInactive, $campaign->branch_id, $refDate);

            foreach ($members as $member) {
                $mArr = (array) $member;
                $mid = (string) ($mArr['member_id'] ?? '');
                $lastActivity = (string) ($mArr['last_activity_date'] ?? '1970-01-01');

                $occurrence = "inactive_{$lastActivity}_{$daysInactive}";
                $idempotencyKey = hash('sha256', "{$campaign->campaign_id}:{$step1->step_id}:{$mid}:{$occurrence}");

                $existing = $this->model->getExecutionByIdempotencyKey($idempotencyKey, $campaign->tenant_id);
                if ($existing) {
                    continue;
                }

                $delaySeconds = self::calculateDelaySeconds((int) ($step1->delay_amount ?? 0), (string) ($step1->delay_unit ?? 'minutes'));
                $scheduledAt = date('Y-m-d H:i:s', time() + $delaySeconds);

                $executionId = $this->model->createFollowUpExecution([
                    'idempotency_key' => $idempotencyKey,
                    'campaign_id' => $campaign->campaign_id,
                    'step_id' => $step1->step_id,
                    'tenant_id' => $campaign->tenant_id,
                    'branch_id' => $campaign->branch_id,
                    'member_id' => $mid,
                    'status' => 'scheduled',
                    'scheduled_at' => $scheduledAt,
                ]);

                if ($executionId) {
                    $enqueuedCount++;
                }
            }
        }

        return $enqueuedCount;
    }

    public function evaluateScheduledCampaigns(?string $tenantId = null): int
    {
        $campaigns = $this->model->getFollowUpCampaignsByTrigger($tenantId, 'scheduled');
        $enqueuedCount = 0;

        foreach ($campaigns as $campaign) {
            if ($campaign->status !== 'active') {
                continue;
            }

            if (empty($campaign->scheduled_at)) {
                continue;
            }

            $tzName = $campaign->timezone ?: 'UTC';
            try {
                $tz = new DateTimeZone($tzName);
            } catch (Throwable $e) {
                $tz = new DateTimeZone('UTC');
            }

            $nowLocal = new DateTime('now', $tz);
            $scheduledLocal = new DateTime($campaign->scheduled_at, $tz);
            if ($nowLocal < $scheduledLocal) {
                continue;
            }

            $steps = $this->model->getFollowUpSteps($campaign->campaign_id, $campaign->tenant_id);
            if (empty($steps)) {
                continue;
            }
            $step1 = $steps[0];

            $audience = $this->model->getFollowUpAudience($campaign->campaign_id, $campaign->tenant_id);
            if (!$audience) {
                continue;
            }

            $memberIds = [];
            if ($this->followUpService !== null) {
                $memberIds = $this->followUpService->resolveAudienceMemberIds($audience, $campaign->tenant_id, $campaign->branch_id);
            } else {
                $type = $audience->audience_type ?? 'selected';
                if ($type === 'single' && !empty($audience->member_id)) {
                    $memberIds = [$audience->member_id];
                } elseif ($type === 'selected' && !empty($audience->selected_member_ids)) {
                    $memberIds = is_string($audience->selected_member_ids) ? json_decode($audience->selected_member_ids, true) : (array) $audience->selected_member_ids;
                }
            }

            $occurrence = "scheduled_{$campaign->scheduled_at}";

            foreach ($memberIds as $mid) {
                $mid = (string) $mid;
                $idempotencyKey = hash('sha256', "{$campaign->campaign_id}:{$step1->step_id}:{$mid}:{$occurrence}");

                $existing = $this->model->getExecutionByIdempotencyKey($idempotencyKey, $campaign->tenant_id);
                if ($existing) {
                    continue;
                }

                $delaySeconds = self::calculateDelaySeconds((int) ($step1->delay_amount ?? 0), (string) ($step1->delay_unit ?? 'minutes'));
                $scheduledAt = date('Y-m-d H:i:s', time() + $delaySeconds);

                $executionId = $this->model->createFollowUpExecution([
                    'idempotency_key' => $idempotencyKey,
                    'campaign_id' => $campaign->campaign_id,
                    'step_id' => $step1->step_id,
                    'tenant_id' => $campaign->tenant_id,
                    'branch_id' => $campaign->branch_id,
                    'member_id' => $mid,
                    'status' => 'scheduled',
                    'scheduled_at' => $scheduledAt,
                ]);

                if ($executionId) {
                    $enqueuedCount++;
                }
            }
        }

        return $enqueuedCount;
    }

    public function evaluateMonthlyTriggers(?string $tenantId = null): int
    {
        $campaigns = $this->model->getFollowUpCampaignsByTrigger($tenantId, 'new_month');
        $enqueuedCount = 0;

        foreach ($campaigns as $campaign) {
            if ($campaign->status !== 'active') {
                continue;
            }

            $config = $this->parseTriggerConfig($campaign);
            $dayTarget = strtolower(trim((string) ($config['day_target'] ?? 'first_day')));

            $tzName = $campaign->timezone ?: 'Africa/Lagos';
            try {
                $tz = new DateTimeZone($tzName);
            } catch (Throwable $e) {
                $tz = new DateTimeZone('Africa/Lagos');
            }

            $nowLocal = new DateTime('now', $tz);
            $dayOfMonth = (int) $nowLocal->format('j');
            $lastDayOfMonth = (int) $nowLocal->format('t');

            $matches = false;
            if ($dayTarget === 'first_day' && $dayOfMonth === 1) {
                $matches = true;
            } elseif ($dayTarget === 'last_day' && $dayOfMonth === $lastDayOfMonth) {
                $matches = true;
            }

            if (!$matches) {
                continue;
            }

            $steps = $this->model->getFollowUpSteps($campaign->campaign_id, $campaign->tenant_id);
            if (empty($steps)) {
                continue;
            }
            $step1 = $steps[0];

            $occurrenceMonth = $nowLocal->format('Y-m');
            $members = method_exists($this->model, 'getMembersWithEmail')
                ? $this->model->getMembersWithEmail($campaign->tenant_id, $campaign->branch_id, 10000)
                : $this->model->getMembersByBranch($campaign->branch_id, $campaign->tenant_id);

            foreach ($members as $member) {
                $mid = (string) ($member->member_id ?? $member['member_id']);
                $occurrence = "monthly_{$occurrenceMonth}_{$dayTarget}";
                $idempotencyKey = hash('sha256', "{$campaign->campaign_id}:{$step1->step_id}:{$mid}:{$occurrence}");

                $existing = $this->model->getExecutionByIdempotencyKey($idempotencyKey, $campaign->tenant_id);
                if ($existing) {
                    continue;
                }

                $delaySeconds = self::calculateDelaySeconds((int) ($step1->delay_amount ?? 0), (string) ($step1->delay_unit ?? 'minutes'));
                $scheduledAt = date('Y-m-d H:i:s', time() + $delaySeconds);

                $executionId = $this->model->createFollowUpExecution([
                    'idempotency_key' => $idempotencyKey,
                    'campaign_id' => $campaign->campaign_id,
                    'step_id' => $step1->step_id,
                    'tenant_id' => $campaign->tenant_id,
                    'branch_id' => $campaign->branch_id,
                    'member_id' => $mid,
                    'status' => 'scheduled',
                    'scheduled_at' => $scheduledAt,
                ]);

                if ($executionId) {
                    $enqueuedCount++;
                }
            }
        }

        return $enqueuedCount;
    }

    public function evaluateYearlyTriggers(?string $tenantId = null): int
    {
        $campaigns = $this->model->getFollowUpCampaignsByTrigger($tenantId, 'new_year');
        $enqueuedCount = 0;

        foreach ($campaigns as $campaign) {
            if ($campaign->status !== 'active') {
                continue;
            }

            $config = $this->parseTriggerConfig($campaign);
            $dayTarget = strtolower(trim((string) ($config['day_target'] ?? 'jan_1')));

            $tzName = $campaign->timezone ?: 'Africa/Lagos';
            try {
                $tz = new DateTimeZone($tzName);
            } catch (Throwable $e) {
                $tz = new DateTimeZone('Africa/Lagos');
            }

            $nowLocal = new DateTime('now', $tz);
            $monthDay = $nowLocal->format('m-d');

            $matches = false;
            if ($dayTarget === 'jan_1' && $monthDay === '01-01') {
                $matches = true;
            } elseif ($dayTarget === 'dec_31' && $monthDay === '12-31') {
                $matches = true;
            }

            if (!$matches) {
                continue;
            }

            $steps = $this->model->getFollowUpSteps($campaign->campaign_id, $campaign->tenant_id);
            if (empty($steps)) {
                continue;
            }
            $step1 = $steps[0];

            $occurrenceYear = $nowLocal->format('Y');
            $members = method_exists($this->model, 'getMembersWithEmail')
                ? $this->model->getMembersWithEmail($campaign->tenant_id, $campaign->branch_id, 10000)
                : $this->model->getMembersByBranch($campaign->branch_id, $campaign->tenant_id);

            foreach ($members as $member) {
                $mid = (string) ($member->member_id ?? $member['member_id']);
                $occurrence = "yearly_{$occurrenceYear}_{$dayTarget}";
                $idempotencyKey = hash('sha256', "{$campaign->campaign_id}:{$step1->step_id}:{$mid}:{$occurrence}");

                $existing = $this->model->getExecutionByIdempotencyKey($idempotencyKey, $campaign->tenant_id);
                if ($existing) {
                    continue;
                }

                $delaySeconds = self::calculateDelaySeconds((int) ($step1->delay_amount ?? 0), (string) ($step1->delay_unit ?? 'minutes'));
                $scheduledAt = date('Y-m-d H:i:s', time() + $delaySeconds);

                $executionId = $this->model->createFollowUpExecution([
                    'idempotency_key' => $idempotencyKey,
                    'campaign_id' => $campaign->campaign_id,
                    'step_id' => $step1->step_id,
                    'tenant_id' => $campaign->tenant_id,
                    'branch_id' => $campaign->branch_id,
                    'member_id' => $mid,
                    'status' => 'scheduled',
                    'scheduled_at' => $scheduledAt,
                ]);

                if ($executionId) {
                    $enqueuedCount++;
                }
            }
        }

        return $enqueuedCount;
    }

    private function parseTriggerConfig(object $campaign): array
    {
        if (isset($campaign->trigger_config)) {
            if (is_array($campaign->trigger_config)) {
                return $campaign->trigger_config;
            }
            if (is_string($campaign->trigger_config)) {
                $decoded = json_decode($campaign->trigger_config, true);
                return is_array($decoded) ? $decoded : [];
            }
        }
        return [];
    }
}
