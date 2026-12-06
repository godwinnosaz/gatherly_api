-- Migration 009: Composite Performance Indexes for High-Scale Multi-Tenancy
-- Phase 8: Performance, Reliability & Observability Hardening
-- DO NOT EXECUTE DIRECTLY IN THIS ENVIRONMENT WITHOUT STANDARD MIGRATION RUNNER

-- 1. Attendance Records composite indexing
ALTER TABLE `attendance_records`
    ADD KEY `idx_attendance_records_tenant_session` (`tenant_id`, `session_id`),
    ADD KEY `idx_attendance_records_tenant_member_status` (`tenant_id`, `member_id`, `status`);

-- 2. Attendance Sessions date-range indexing
ALTER TABLE `attendance_sessions`
    ADD KEY `idx_attendance_sessions_tenant_date` (`tenant_id`, `session_date`);

-- 3. Finances status, type, and transaction date indexing
ALTER TABLE `finances`
    ADD KEY `idx_finances_tenant_status_type` (`tenant_id`, `status`, `type`),
    ADD KEY `idx_finances_tenant_date` (`tenant_id`, `transaction_date`);

-- 4. Members directory status and deterministic sorting indexing
ALTER TABLE `members`
    ADD KEY `idx_members_tenant_status` (`tenant_id`, `status`),
    ADD KEY `idx_members_tenant_name` (`tenant_id`, `last_name`, `first_name`);

-- 5. Events date ordering and status indexing
ALTER TABLE `events`
    ADD KEY `idx_events_tenant_date` (`tenant_id`, `event_date`);

-- 6. Notifications inbox composite indexing
ALTER TABLE `notifications`
    ADD KEY `idx_notifications_tenant_user_read` (`tenant_id`, `user_id`, `is_read`, `created_at`);

-- 7. Budget Requests approval stage workflow indexing
ALTER TABLE `budget_requests`
    ADD KEY `idx_budget_requests_tenant_stage_status` (`tenant_id`, `current_stage`, `status`, `id`);

-- 8. Member Department roster indexing
ALTER TABLE `member_departments`
    ADD KEY `idx_member_dept_tenant_dept` (`tenant_id`, `department_id`),
    ADD KEY `idx_member_dept_tenant_member` (`tenant_id`, `member_id`);
