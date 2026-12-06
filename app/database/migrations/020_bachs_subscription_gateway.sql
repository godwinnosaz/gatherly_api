-- Migration 020: Bachs Subscription Gateway, Plan Entitlements & Access Enforcement
-- Establishes Bachs gateway schema extensions, plan entitlements, and index integrity.

-- 1. Extend subscription_plans with explicit communication & feature quota columns
ALTER TABLE `subscription_plans`
    ADD COLUMN IF NOT EXISTS `email_automated_limit` INT NULL DEFAULT 200 AFTER `branch_limit`,
    ADD COLUMN IF NOT EXISTS `bulk_email_enabled` TINYINT(1) NOT NULL DEFAULT 0 AFTER `email_automated_limit`,
    ADD COLUMN IF NOT EXISTS `is_available_for_checkout` TINYINT(1) NOT NULL DEFAULT 1 AFTER `is_active`;

-- 2. Seed / Update canonical commercial plans
-- Starter: ₦3,500/mo, ₦36,960/yr, 100 members, 200 automated emails/mo, 0 additional branches
INSERT IGNORE INTO `subscription_plans` (
    `plan_key`, `name`, `category`, `description`, `monthly_price`, `annual_price`,
    `annual_discount_percentage`, `member_limit`, `additional_branch_limit`, `branch_limit`,
    `email_automated_limit`, `bulk_email_enabled`, `features`, `is_active`, `is_available_for_checkout`
)
VALUES (
    'starter', 'Starter', 'individual',
    'Ideal for growing fellowships and single church plants. Main fellowship plus zero additional branches.',
    3500.00, 36960.00, 12.00, 100, 0, 1, 200, 0,
    JSON_ARRAY(
        'Up to 100 members',
        '0 additional branches (main fellowship only)',
        'Up to 200 automated emails per month',
        'Core member records and directory',
        'Attendance tracking and check-in',
        'Events and basic financial reporting'
    ),
    1, 1
)
;

-- Growth: ₦8,500/mo, ₦89,760/yr, unlimited members under fair-use policy, unlimited automated & bulk emails under fair-use policy, 1 additional branch
INSERT IGNORE INTO `subscription_plans` (
    `plan_key`, `name`, `category`, `description`, `monthly_price`, `annual_price`,
    `annual_discount_percentage`, `member_limit`, `additional_branch_limit`, `branch_limit`,
    `email_automated_limit`, `bulk_email_enabled`, `features`, `is_active`, `is_available_for_checkout`
)
VALUES (
    'growth', 'Growth', 'individual',
    'Perfect for established fellowships and expanding ministries. Unlimited members and communication under fair-use policy.',
    8500.00, 89760.00, 12.00, NULL, 1, 2, NULL, 1,
    JSON_ARRAY(
        'Unlimited members under fair-use policy',
        '1 additional branch included',
        'Unlimited automated & bulk emails under fair use',
        'Branch-level permissions and data access',
        'Advanced attendance & leadership insights',
        'Automated follow-up campaigns & SMS integration'
    ),
    1, 1
)
;

-- Advanced: ₦18,500/mo, ₦195,360/yr
INSERT IGNORE INTO `subscription_plans` (
    `plan_key`, `name`, `category`, `description`, `monthly_price`, `annual_price`,
    `annual_discount_percentage`, `member_limit`, `additional_branch_limit`, `branch_limit`,
    `email_automated_limit`, `bulk_email_enabled`, `features`, `is_active`, `is_available_for_checkout`
)
VALUES (
    'advanced', 'Advanced', 'individual',
    'Comprehensive management for multi-branch ministries. Main fellowship plus 3 additional branches.',
    18500.00, 195360.00, 12.00, 1000, 3, 4, NULL, 1,
    JSON_ARRAY(
        'Up to 1,000 members',
        'Up to 3 additional branches',
        'Full financial accounting & budget workflows',
        'Advanced member analytics & reports',
        'Automated follow-up sequences & multi-channel campaigns',
        'Priority email and support'
    ),
    1, 1
)
;

-- Update only the exact active defaults produced by migration 014. Custom
-- plan values, entitlements, checkout availability, and inactive states remain.
UPDATE `subscription_plans`
SET `email_automated_limit` = 200, `bulk_email_enabled` = 0
WHERE `plan_key` = 'starter' AND `is_active` = 1
  AND `description` = 'Ideal for growing fellowships and single church plants. Main fellowship plus zero additional branches.'
  AND `monthly_price` = 3500.00 AND `annual_price` = 36960.00 AND `annual_discount_percentage` = 12.00
  AND `member_limit` = 100 AND `additional_branch_limit` = 0 AND `branch_limit` = 1
  AND `features` = JSON_ARRAY('Up to 100 members', '0 additional branches (main fellowship only)', 'Core member records and directory', 'Attendance tracking', 'Events and basic reporting', 'Basic follow-up functionality');

UPDATE `subscription_plans`
SET `description` = 'Perfect for established fellowships and expanding ministries. Unlimited members and communication under fair-use policy.',
    `member_limit` = NULL, `email_automated_limit` = NULL, `bulk_email_enabled` = 1,
    `features` = JSON_ARRAY(
        'Unlimited members under fair-use policy',
        '1 additional branch included',
        'Unlimited automated & bulk emails under fair use',
        'Branch-level permissions and data access',
        'Advanced attendance & leadership insights',
        'Automated follow-up campaigns & SMS integration'
    )
WHERE `plan_key` = 'growth' AND `is_active` = 1 AND `name` = 'Growth'
  AND `description` = 'Perfect for established fellowships and expanding ministries. Main fellowship plus 1 additional branch.'
  AND `monthly_price` = 8500.00 AND `annual_price` = 89760.00 AND `annual_discount_percentage` = 12.00
  AND `member_limit` = 250 AND `additional_branch_limit` = 1 AND `branch_limit` = 2
  AND `features` = JSON_ARRAY('Up to 250 members', '1 additional branch', 'Branch-level permissions and data access', 'Core member & attendance tracking', 'Events and reporting', 'Follow-up campaigns');

UPDATE `subscription_plans`
SET `email_automated_limit` = NULL, `bulk_email_enabled` = 1,
    `features` = JSON_ARRAY(
        'Up to 1,000 members',
        'Up to 3 additional branches',
        'Full financial accounting & budget workflows',
        'Advanced member analytics & reports',
        'Automated follow-up sequences & multi-channel campaigns',
        'Priority email and support'
    )
WHERE `plan_key` = 'advanced' AND `is_active` = 1 AND `name` = 'Advanced'
  AND `description` = 'Comprehensive management for multi-branch ministries. Main fellowship plus 3 additional branches.'
  AND `monthly_price` = 18500.00 AND `annual_price` = 195360.00 AND `annual_discount_percentage` = 12.00
  AND `member_limit` = 1000 AND `additional_branch_limit` = 3 AND `branch_limit` = 4
  AND `features` = JSON_ARRAY('Up to 1,000 members', 'Up to 3 additional branches', 'Advanced reporting & analytics', 'Finance and budget management', 'Approval workflows & expanded permissions', 'Automated follow-up sequences');

-- 3. Extend organization_subscriptions with gateway and cancellation details
ALTER TABLE `organization_subscriptions`
    ADD COLUMN IF NOT EXISTS `gateway` VARCHAR(32) NULL DEFAULT NULL AFTER `currency`,
    ADD COLUMN IF NOT EXISTS `gateway_subscription_id` VARCHAR(128) NULL AFTER `gateway`,
    ADD COLUMN IF NOT EXISTS `gateway_customer_id` VARCHAR(128) NULL AFTER `gateway_subscription_id`,
    ADD COLUMN IF NOT EXISTS `cancel_at_period_end` TINYINT(1) NOT NULL DEFAULT 0 AFTER `cancelled_at`,
    ADD COLUMN IF NOT EXISTS `cancellation_reason` VARCHAR(255) NULL AFTER `cancel_at_period_end`;

-- 4. Extend payment_transactions and webhook_events indexes
ALTER TABLE `payment_transactions`
    ADD KEY IF NOT EXISTS `idx_payments_gateway_ref` (`gateway`, `gateway_reference`),
    ADD KEY IF NOT EXISTS `idx_payments_gateway_session` (`gateway`, `gateway_session_id`),
    ADD KEY IF NOT EXISTS `idx_payments_gateway_txref` (`gateway`, `transaction_ref`);

ALTER TABLE `webhook_events`
    ADD KEY IF NOT EXISTS `idx_webhook_events_gateway_type` (`gateway`, `event_type`);
