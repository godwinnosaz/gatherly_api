-- Migration 008: Follow-up Performance and Member History Optimizations
-- Phase 2 Feature Set End-to-End Completion
-- DO NOT EXECUTE DIRECTLY IN THIS ENVIRONMENT

-- 1. Index for member engagement follow-up history queries
ALTER TABLE `follow_up_executions`
    ADD KEY `idx_follow_up_executions_member_history` (`tenant_id`, `member_id`, `created_at`),
    ADD KEY `idx_follow_up_executions_campaign_activity` (`campaign_id`, `created_at`);

-- 2. Indexes for campaign querying by status, branch, and trigger type
ALTER TABLE `follow_up_campaigns`
    ADD KEY `idx_follow_up_campaigns_lookup` (`tenant_id`, `status`, `trigger_type`),
    ADD KEY `idx_follow_up_campaigns_branch_status` (`tenant_id`, `branch_id`, `status`);
