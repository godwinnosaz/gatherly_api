-- Migration 010: Support branch-scoped invitations and coordinator role in invitations table
-- Allows invitations to directly associate an incoming administrator or user with a specific campus fellowship.

ALTER TABLE `invitations`
    ADD COLUMN `branch_id` VARCHAR(64) NULL AFTER `tenant_id`,
    MODIFY COLUMN `role` ENUM('platform_admin','fellowship_coordinator','super_admin','pastor','fellowship_admin','president','secretary','finance_officer','unit_head','department_leader','member') NOT NULL,
    ADD KEY `idx_invitations_tenant_branch` (`tenant_id`, `branch_id`);
