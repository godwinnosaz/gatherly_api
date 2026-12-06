-- Migration 011: Subscription Billing, VPay Gateway & Network Billing Integration
-- Supports:
-- 1. Subscription plan catalogue (Starter, Growth, Advanced, Network)
-- 2. Organization subscriptions with 30-day free trial lifecycle
-- 3. Payment transactions audit trail
-- 4. Centralized vs Independent church-network billing arrangements
-- 5. Safe billing mode transitions and audit trail
-- 6. Webhook events deduplication and idempotency

CREATE TABLE IF NOT EXISTS `subscription_plans` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `plan_key` VARCHAR(64) NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `description` TEXT NULL,
    `monthly_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `annual_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `annual_discount_percentage` DECIMAL(5,2) NOT NULL DEFAULT 12.00,
    `member_limit` INT NULL DEFAULT NULL,
    `branch_limit` INT NOT NULL DEFAULT 1,
    `features` JSON NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_subscription_plans_key` (`plan_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Seed default plans if not already present
INSERT IGNORE INTO `subscription_plans` (`plan_key`, `name`, `description`, `monthly_price`, `annual_price`, `annual_discount_percentage`, `member_limit`, `branch_limit`, `features`, `is_active`)
VALUES
('starter', 'Starter', 'Ideal for growing fellowships and single church plants', 3000.00, 31680.00, 12.00, 150, 1, JSON_ARRAY('Up to 150 members', 'Single branch', 'Standard member directory', 'Attendance & Events', 'Basic Financial Reports'), 1),
('growth', 'Growth', 'Perfect for established fellowships and expanding ministries', 8000.00, 84480.00, 12.00, 500, 3, JSON_ARRAY('Up to 500 members', 'Up to 3 branches', 'Advanced Attendance & Insights', 'SMS Messaging & Follow-ups', 'Budget & Approval Workflows'), 1),
('advanced', 'Advanced', 'Comprehensive tools for larger fellowships and multi-unit ministries', 18000.00, 190080.00, 12.00, 2000, 5, JSON_ARRAY('Up to 2,000 members', 'Up to 5 branches', 'Full Financial Accounting', 'Advanced Member Analytics', 'Automated Follow-up Sequences'), 1),
('network', 'Network', 'Complete multi-campus fellowship oversight and network governance', 25000.00, 264000.00, 12.00, 10000, 20, JSON_ARRAY('Configurable network allowance (up to 10,000 members)', 'Up to 20 branches included', 'Centralized or Independent Branch Billing', 'Network-wide Reporting & Coordination', 'Dedicated Priority Support'), 1);

CREATE TABLE IF NOT EXISTS `organization_subscriptions` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `subscription_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `plan_key` VARCHAR(64) NOT NULL DEFAULT 'starter',
    `status` ENUM('trial', 'active', 'expired', 'cancelled', 'past_due') NOT NULL DEFAULT 'trial',
    `billing_frequency` ENUM('monthly', 'annual') NOT NULL DEFAULT 'monthly',
    `currency` VARCHAR(10) NOT NULL DEFAULT 'NGN',
    `trial_granted` TINYINT(1) NOT NULL DEFAULT 1,
    `trial_started_at` DATETIME NULL,
    `trial_ends_at` DATETIME NULL,
    `current_period_starts_at` DATETIME NULL,
    `current_period_ends_at` DATETIME NULL,
    `cancelled_at` DATETIME NULL,
    `network_billing_mode` ENUM('none', 'centralized', 'independent') NOT NULL DEFAULT 'none',
    `covered_branches_count` INT NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_org_subscriptions_id` (`subscription_id`),
    UNIQUE KEY `uniq_org_subscriptions_tenant` (`tenant_id`),
    KEY `idx_org_subscriptions_status` (`status`),
    KEY `idx_org_subscriptions_plan` (`plan_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `network_billing_settings` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `parent_tenant_id` VARCHAR(64) NOT NULL,
    `billing_mode` ENUM('centralized', 'independent') NOT NULL DEFAULT 'centralized',
    `notes` TEXT NULL,
    `updated_by_user_id` VARCHAR(64) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_network_billing_parent_tenant` (`parent_tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `network_branch_coverage` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `parent_tenant_id` VARCHAR(64) NOT NULL,
    `branch_tenant_id` VARCHAR(64) NOT NULL,
    `is_covered` TINYINT(1) NOT NULL DEFAULT 1,
    `covered_since` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_parent_branch_coverage` (`parent_tenant_id`, `branch_tenant_id`),
    KEY `idx_branch_coverage_branch` (`branch_tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `network_billing_transitions` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `transition_id` VARCHAR(64) NOT NULL,
    `parent_tenant_id` VARCHAR(64) NOT NULL,
    `from_mode` ENUM('centralized', 'independent') NOT NULL,
    `to_mode` ENUM('centralized', 'independent') NOT NULL,
    `initiated_by_user_id` VARCHAR(64) NOT NULL,
    `effective_date` DATETIME NOT NULL,
    `consequences_acknowledged` TINYINT(1) NOT NULL DEFAULT 1,
    `details` JSON NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_billing_transitions_id` (`transition_id`),
    KEY `idx_billing_transitions_parent` (`parent_tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `payment_transactions` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `payment_id` VARCHAR(64) NOT NULL,
    `transaction_ref` VARCHAR(128) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `branch_id` VARCHAR(64) NULL,
    `user_id` VARCHAR(64) NOT NULL,
    `plan_key` VARCHAR(64) NOT NULL,
    `billing_frequency` ENUM('monthly', 'annual') NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL,
    `currency` VARCHAR(10) NOT NULL DEFAULT 'NGN',
    `status` ENUM('pending', 'successful', 'failed', 'cancelled', 'expired') NOT NULL DEFAULT 'pending',
    `gateway` VARCHAR(32) NOT NULL DEFAULT 'vpay',
    `gateway_reference` VARCHAR(128) NULL,
    `gateway_session_id` VARCHAR(128) NULL,
    `payer_email` VARCHAR(255) NULL,
    `paid_at` DATETIME NULL,
    `period_start` DATETIME NULL,
    `period_end` DATETIME NULL,
    `gateway_response` JSON NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_payments_payment_id` (`payment_id`),
    UNIQUE KEY `uniq_payments_tx_ref` (`transaction_ref`),
    KEY `idx_payments_tenant_id` (`tenant_id`),
    KEY `idx_payments_status` (`status`),
    KEY `idx_payments_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `webhook_events` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `event_id` VARCHAR(64) NOT NULL,
    `gateway` VARCHAR(32) NOT NULL DEFAULT 'vpay',
    `event_type` VARCHAR(64) NULL,
    `transaction_ref` VARCHAR(128) NULL,
    `payload_hash` VARCHAR(64) NOT NULL,
    `payload` JSON NOT NULL,
    `processed` TINYINT(1) NOT NULL DEFAULT 0,
    `processed_at` DATETIME NULL,
    `error_message` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_webhook_events_id` (`event_id`),
    UNIQUE KEY `uniq_webhook_txref_hash` (`gateway`, `transaction_ref`, `payload_hash`),
    KEY `idx_webhook_events_txref` (`transaction_ref`),
    KEY `idx_webhook_events_processed` (`processed`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
