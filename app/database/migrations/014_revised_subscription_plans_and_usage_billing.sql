-- Migration 014: Revised Subscription Plans (Individual & Network Tiers) and Communication Usage Billing (No Wallet)
-- Preserves existing subscriptions and transaction history.
-- Authoritative Plan Limits:
-- Starter: ₦3,500/mo, ₦36,960/yr (save ₦5,040), 100 members, 0 additional branches.
-- Growth: ₦8,500/mo, ₦89,760/yr (save ₦12,240), 250 members, 1 additional branch.
-- Advanced: ₦18,500/mo, ₦195,360/yr (save ₦26,640), 1,000 members, 3 additional branches.
-- Network Essential: ₦25,000/mo, ₦264,000/yr (save ₦36,000), 5,000 members, 5 additional branches.
-- Network Growth: ₦30,000/mo, ₦316,800/yr (save ₦43,200), 7,500 members, 10 additional branches.
-- Network Enterprise: ₦35,000/mo, ₦369,600/yr (save ₦50,400), 10,000 members, 20 additional branches.

-- 1. Ensure category and additional_branch_limit columns exist in subscription_plans
-- Leave new attributes unset on existing custom plans; the application derives
-- category and branch allowance from the existing plan key/branch_limit.
SET @dbname = DATABASE();
SET @tablename = 'subscription_plans';

-- Add category column if not exists
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = 'category'
  ) > 0,
  'SELECT 1',
  'ALTER TABLE subscription_plans ADD COLUMN `category` ENUM(\'individual\', \'network\') NULL DEFAULT NULL AFTER `name`;'
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

-- Add additional_branch_limit column if not exists
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = 'additional_branch_limit'
  ) > 0,
  'SELECT 1',
  'ALTER TABLE subscription_plans ADD COLUMN `additional_branch_limit` INT NULL DEFAULT NULL AFTER `member_limit`;'
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

-- 2. Keep nullable limits available for plans whose policy is unlimited.
ALTER TABLE `subscription_plans`
    MODIFY COLUMN `member_limit` INT NULL DEFAULT NULL;

-- Insert missing catalogue entries without overwriting existing or inactive rows.
INSERT IGNORE INTO `subscription_plans` (`plan_key`, `name`, `category`, `description`, `monthly_price`, `annual_price`, `annual_discount_percentage`, `member_limit`, `additional_branch_limit`, `branch_limit`, `features`, `is_active`)
VALUES
('starter', 'Starter', 'individual', 'Ideal for growing fellowships and single church plants. Main fellowship plus zero additional branches.', 3500.00, 36960.00, 12.00, 100, 0, 1, JSON_ARRAY('Up to 100 members', '0 additional branches (main fellowship only)', 'Core member records and directory', 'Attendance tracking', 'Events and basic reporting', 'Basic follow-up functionality'), 1)
;

INSERT IGNORE INTO `subscription_plans` (`plan_key`, `name`, `category`, `description`, `monthly_price`, `annual_price`, `annual_discount_percentage`, `member_limit`, `additional_branch_limit`, `branch_limit`, `features`, `is_active`)
VALUES
('growth', 'Growth', 'individual', 'Perfect for established fellowships and expanding ministries. Main fellowship plus 1 additional branch.', 8500.00, 89760.00, 12.00, 250, 1, 2, JSON_ARRAY('Up to 250 members', '1 additional branch', 'Branch-level permissions and data access', 'Core member & attendance tracking', 'Events and reporting', 'Follow-up campaigns'), 1)
;

INSERT IGNORE INTO `subscription_plans` (`plan_key`, `name`, `category`, `description`, `monthly_price`, `annual_price`, `annual_discount_percentage`, `member_limit`, `additional_branch_limit`, `branch_limit`, `features`, `is_active`)
VALUES
('advanced', 'Advanced', 'individual', 'Comprehensive management for multi-branch ministries. Main fellowship plus 3 additional branches.', 18500.00, 195360.00, 12.00, 1000, 3, 4, JSON_ARRAY('Up to 1,000 members', 'Up to 3 additional branches', 'Advanced reporting & analytics', 'Finance and budget management', 'Approval workflows & expanded permissions', 'Automated follow-up sequences'), 1)
;

-- Revise only rows that still match the active defaults seeded by 011/013.
UPDATE `subscription_plans`
SET `description` = 'Ideal for growing fellowships and single church plants. Main fellowship plus zero additional branches.',
    `member_limit` = 100, `additional_branch_limit` = 0, `branch_limit` = 1,
    `features` = JSON_ARRAY('Up to 100 members', '0 additional branches (main fellowship only)', 'Core member records and directory', 'Attendance tracking', 'Events and basic reporting', 'Basic follow-up functionality')
WHERE `plan_key` = 'starter' AND `is_active` = 1 AND `name` = 'Starter'
  AND `description` = 'Ideal for growing fellowships and single church plants'
  AND `monthly_price` = 3500.00 AND `annual_price` = 36960.00 AND `annual_discount_percentage` = 12.00
  AND `member_limit` = 150 AND `branch_limit` = 1 AND `additional_branch_limit` IS NULL
  AND `features` = JSON_ARRAY('Up to 150 members', 'Single branch', 'Standard member directory', 'Attendance & Events', 'Basic Financial Reports');

UPDATE `subscription_plans`
SET `description` = 'Perfect for established fellowships and expanding ministries. Main fellowship plus 1 additional branch.',
    `member_limit` = 250, `additional_branch_limit` = 1, `branch_limit` = 2,
    `features` = JSON_ARRAY('Up to 250 members', '1 additional branch', 'Branch-level permissions and data access', 'Core member & attendance tracking', 'Events and reporting', 'Follow-up campaigns')
WHERE `plan_key` = 'growth' AND `is_active` = 1 AND `name` = 'Growth'
  AND `description` = 'Perfect for established fellowships and expanding ministries'
  AND `monthly_price` = 8500.00 AND `annual_price` = 89760.00 AND `annual_discount_percentage` = 12.00
  AND `member_limit` = 500 AND `branch_limit` = 3 AND `additional_branch_limit` IS NULL
  AND `features` = JSON_ARRAY('Up to 500 members', 'Up to 3 branches', 'Advanced Attendance & Insights', 'SMS Messaging & Follow-ups', 'Budget & Approval Workflows');

UPDATE `subscription_plans`
SET `description` = 'Comprehensive management for multi-branch ministries. Main fellowship plus 3 additional branches.',
    `member_limit` = 1000, `additional_branch_limit` = 3, `branch_limit` = 4,
    `features` = JSON_ARRAY('Up to 1,000 members', 'Up to 3 additional branches', 'Advanced reporting & analytics', 'Finance and budget management', 'Approval workflows & expanded permissions', 'Automated follow-up sequences')
WHERE `plan_key` = 'advanced' AND `is_active` = 1 AND `name` = 'Advanced'
  AND `description` = 'Comprehensive tools for larger fellowships and multi-unit ministries'
  AND `monthly_price` = 18500.00 AND `annual_price` = 195360.00 AND `annual_discount_percentage` = 12.00
  AND `member_limit` = 2000 AND `branch_limit` = 5 AND `additional_branch_limit` IS NULL
  AND `features` = JSON_ARRAY('Up to 2,000 members', 'Up to 5 branches', 'Full Financial Accounting', 'Advanced Member Analytics', 'Automated Follow-up Sequences');

-- This legacy key is revised only when it exactly matches the default 011/013 row.
UPDATE `subscription_plans`
SET `name` = 'Network Essential', `category` = 'network',
    `description` = 'Multi-campus fellowship oversight and network governance. Parent organization plus 5 additional branches.',
    `member_limit` = 5000, `additional_branch_limit` = 5, `branch_limit` = 6,
    `features` = JSON_ARRAY('Up to 5,000 members network-wide', 'Up to 5 additional branches', 'Network dashboard & branch dashboards', 'Coordinator & branch admin assignments', 'Network-wide consolidated reports', 'Centralized or separate branch billing')
WHERE `plan_key` = 'network' AND `is_active` = 1 AND `name` = 'Network'
  AND `description` = 'Complete multi-campus fellowship oversight and network governance'
  AND `monthly_price` = 25000.00 AND `annual_price` = 264000.00 AND `annual_discount_percentage` = 12.00
  AND `member_limit` = 10000 AND `branch_limit` = 20 AND `additional_branch_limit` IS NULL
  AND `features` = JSON_ARRAY('Configurable network allowance (up to 10,000 members)', 'Up to 20 branches included', 'Centralized or Independent Branch Billing', 'Network-wide Reporting & Coordination', 'Dedicated Priority Support');

INSERT IGNORE INTO `subscription_plans` (`plan_key`, `name`, `category`, `description`, `monthly_price`, `annual_price`, `annual_discount_percentage`, `member_limit`, `additional_branch_limit`, `branch_limit`, `features`, `is_active`)
VALUES
('network_essential', 'Network Essential', 'network', 'Multi-campus fellowship oversight and network governance. Parent organization plus 5 additional branches.', 25000.00, 264000.00, 12.00, 5000, 5, 6, JSON_ARRAY('Up to 5,000 members network-wide', 'Up to 5 additional branches', 'Network dashboard & branch dashboards', 'Coordinator & branch admin assignments', 'Network-wide consolidated reports', 'Centralized or separate branch billing'), 1)
;

INSERT IGNORE INTO `subscription_plans` (`plan_key`, `name`, `category`, `description`, `monthly_price`, `annual_price`, `annual_discount_percentage`, `member_limit`, `additional_branch_limit`, `branch_limit`, `features`, `is_active`)
VALUES
('network_growth', 'Network Growth', 'network', 'Enhanced multi-campus governance with expanded leadership and communication tools. Parent organization plus 10 additional branches.', 30000.00, 316800.00, 12.00, 7500, 10, 11, JSON_ARRAY('Up to 7,500 members network-wide', 'Up to 10 additional branches', 'All Network Essential features', 'Enhanced reporting & branch comparisons', 'Expanded leadership & admin controls', 'Network-wide campaign management'), 1)
;

INSERT IGNORE INTO `subscription_plans` (`plan_key`, `name`, `category`, `description`, `monthly_price`, `annual_price`, `annual_discount_percentage`, `member_limit`, `additional_branch_limit`, `branch_limit`, `features`, `is_active`)
VALUES
('network_enterprise', 'Network Enterprise', 'network', 'Large-scale network administration, consolidated financial oversight, and enterprise scalability. Parent organization plus 20 additional branches.', 35000.00, 369600.00, 12.00, 10000, 20, 21, JSON_ARRAY('Up to 10,000 members network-wide', 'Up to 20 additional branches', 'All Network Growth features', 'Advanced consolidated reports & financial oversight', 'Advanced leadership & permission hierarchy', 'Expanded communication & automation workflows', 'Priority onboarding and support foundations'), 1)
;

-- 4. Communication Usage Records Table (Pay-As-You-Go / Invoicing usage tracking; STRICTLY NO WALLET / NO CONNECTS)
CREATE TABLE IF NOT EXISTS `communication_usage_records` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `usage_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `branch_id` VARCHAR(64) NULL,
    `campaign_id` VARCHAR(64) NULL,
    `message_id` VARCHAR(64) NULL,
    `channel` ENUM('whatsapp', 'sms') NOT NULL DEFAULT 'whatsapp',
    `provider` VARCHAR(40) NOT NULL,
    `provider_message_id` VARCHAR(128) NULL,
    `message_category` VARCHAR(32) NOT NULL DEFAULT 'utility',
    `template_name` VARCHAR(128) NULL,
    `recipient_phone` VARCHAR(32) NULL,
    `recipient_count` INT NOT NULL DEFAULT 1,
    `dispatch_status` ENUM('pending', 'dispatched', 'failed') NOT NULL DEFAULT 'dispatched',
    `delivery_status` ENUM('unknown', 'sent', 'delivered', 'read', 'failed') NOT NULL DEFAULT 'unknown',
    `estimated_cost` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `actual_cost` DECIMAL(10,2) NULL,
    `currency` VARCHAR(3) NOT NULL DEFAULT 'NGN',
    `usage_period` VARCHAR(7) NOT NULL,
    `reconciliation_status` ENUM('unreconciled', 'reconciled', 'disputed') NOT NULL DEFAULT 'unreconciled',
    `invoice_reference` VARCHAR(64) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_communication_usage_public_id` (`usage_id`),
    KEY `idx_comm_usage_tenant_period` (`tenant_id`, `usage_period`),
    KEY `idx_comm_usage_tenant_branch` (`tenant_id`, `branch_id`),
    KEY `idx_comm_usage_campaign` (`campaign_id`),
    KEY `idx_comm_usage_provider_msg` (`tenant_id`, `provider_message_id`),
    KEY `idx_comm_usage_channel_status` (`tenant_id`, `channel`, `dispatch_status`),
    CONSTRAINT `fk_comm_usage_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`tenant_id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_comm_usage_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`branch_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 5. WhatsApp & Communication Channel Onboarding Settings
CREATE TABLE IF NOT EXISTS `communication_channel_settings` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `setting_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `branch_id` VARCHAR(64) NULL,
    `channel` ENUM('whatsapp', 'sms') NOT NULL DEFAULT 'whatsapp',
    `provider` VARCHAR(40) NOT NULL DEFAULT 'meta_cloud',
    `waba_id` VARCHAR(128) NULL,
    `phone_number_id` VARCHAR(128) NULL,
    `phone_number` VARCHAR(32) NULL,
    `display_name` VARCHAR(128) NULL,
    `display_name_status` ENUM('not_submitted', 'pending', 'approved', 'declined') NOT NULL DEFAULT 'not_submitted',
    `quality_rating` VARCHAR(32) NULL DEFAULT 'GREEN',
    `onboarding_status` ENUM('disconnected', 'initiated', 'connected', 'restricted') NOT NULL DEFAULT 'disconnected',
    `credentials_encrypted` TEXT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_channel_settings_public_id` (`setting_id`),
    UNIQUE KEY `uniq_tenant_branch_channel` (`tenant_id`, `branch_id`, `channel`),
    KEY `idx_channel_settings_tenant` (`tenant_id`),
    CONSTRAINT `fk_channel_settings_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`tenant_id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_channel_settings_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`branch_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 6. Recipient Consent and Opt-Out Tracking Table
CREATE TABLE IF NOT EXISTS `member_communication_consents` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `tenant_id` VARCHAR(64) NOT NULL,
    `member_id` VARCHAR(64) NOT NULL,
    `channel` ENUM('whatsapp', 'sms') NOT NULL DEFAULT 'whatsapp',
    `consent_status` ENUM('opted_in', 'opted_out') NOT NULL DEFAULT 'opted_in',
    `opted_out_at` DATETIME NULL,
    `opt_out_reason` VARCHAR(255) NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_tenant_member_channel_consent` (`tenant_id`, `member_id`, `channel`),
    KEY `idx_consents_tenant_status` (`tenant_id`, `channel`, `consent_status`),
    CONSTRAINT `fk_consents_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`tenant_id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_consents_member` FOREIGN KEY (`member_id`) REFERENCES `members` (`member_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
