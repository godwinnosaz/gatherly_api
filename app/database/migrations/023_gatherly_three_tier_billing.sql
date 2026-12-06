-- Migration 023: Gatherly three-tier pricing and branch-level billing ownership
-- Safe source migration: preserves payment history and existing subscription rows.
-- Commercial catalogue: Starter ₦1,500, Growth ₦3,000, Network ₦5,000.
-- All current product features are available on every tier. Branch allowances are
-- the differentiator; member and communication limits are unlimited (NULL).

UPDATE subscription_plans
SET name = 'Starter',
    category = 'individual',
    description = 'For a single fellowship or church organization.',
    monthly_price = 1500.00,
    annual_price = 15840.00,
    annual_discount_percentage = 12.00,
    member_limit = NULL,
    additional_branch_limit = 0,
    branch_limit = 1,
    email_automated_limit = NULL,
    bulk_email_enabled = 1,
    features = JSON_ARRAY(
      'All Gatherly features included',
      'Unlimited members',
      'Main organization workspace',
      'Attendance, events and follow-up management',
      'Finance, reports and communications',
      'No additional parent-funded branches included'
    ),
    is_active = 1,
    is_available_for_checkout = 1
WHERE plan_key = 'starter';

UPDATE subscription_plans
SET name = 'Growth',
    category = 'individual',
    description = 'For growing organizations with Unlimited members and one additional parent-funded branch.',
    monthly_price = 3000.00,
    annual_price = 31680.00,
    annual_discount_percentage = 12.00,
    member_limit = NULL,
    additional_branch_limit = 1,
    branch_limit = 2,
    email_automated_limit = NULL,
    bulk_email_enabled = 1,
    features = JSON_ARRAY(
      'All Gatherly features included',
      'Unlimited members',
      'Main organization workspace',
      'One additional parent-funded branch',
      'Attendance, events and follow-up management',
      'Finance, reports and communications'
    ),
    is_active = 1,
    is_available_for_checkout = 1
WHERE plan_key = 'growth';

UPDATE subscription_plans
SET name = 'Network',
    category = 'network',
    description = 'For multi-campus churches and fellowships with up to three additional parent-funded branches.',
    monthly_price = 5000.00,
    annual_price = 52800.00,
    annual_discount_percentage = 12.00,
    member_limit = NULL,
    additional_branch_limit = 3,
    branch_limit = 4,
    email_automated_limit = NULL,
    bulk_email_enabled = 1,
    features = JSON_ARRAY(
      'All Gatherly features included',
      'Unlimited members',
      'Main organization workspace',
      'Three additional parent-funded branches',
      'Network-wide coordination and reporting',
      'Each branch may instead maintain its own subscription'
    ),
    is_active = 1,
    is_available_for_checkout = 1
WHERE plan_key = 'network';

-- Seed Network when the legacy catalogue has no canonical network row.
INSERT INTO subscription_plans (
  plan_key, name, category, description, monthly_price, annual_price,
  annual_discount_percentage, member_limit, additional_branch_limit,
  branch_limit, email_automated_limit, bulk_email_enabled, features,
  is_active, is_available_for_checkout
)
SELECT
  'network', 'Network', 'network',
  'For multi-campus churches and fellowships with up to three additional parent-funded branches.',
  5000.00, 52800.00, 12.00, NULL, 3, 4, NULL, 1,
  JSON_ARRAY(
    'All Gatherly features included',
    'Unlimited members',
    'Main organization workspace',
    'Three additional parent-funded branches',
    'Network-wide coordination and reporting',
    'Each branch may instead maintain its own subscription'
  ), 1, 1
WHERE NOT EXISTS (SELECT 1 FROM subscription_plans WHERE plan_key = 'network');

-- Legacy tiers are no longer offered for new checkout. Existing subscription
-- and payment rows remain intact and can still be read for historical records.
UPDATE subscription_plans
SET is_active = 0, is_available_for_checkout = 0
WHERE plan_key IN ('advanced', 'network_essential', 'network_growth', 'network_enterprise');

-- Per-child-organization billing ownership. Existing global network settings are
-- used only to backfill the initial branch preference; later changes are per branch.
ALTER TABLE tenants
  ADD COLUMN IF NOT EXISTS branch_billing_mode ENUM('parent','independent') NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS billing_owner_tenant_id VARCHAR(64) NULL DEFAULT NULL;

UPDATE tenants child
LEFT JOIN network_billing_settings settings
  ON settings.parent_tenant_id = child.parent_tenant_id
SET child.branch_billing_mode = CASE
      WHEN settings.billing_mode = 'independent' THEN 'independent'
      ELSE 'parent'
    END,
    child.billing_owner_tenant_id = CASE
      WHEN settings.billing_mode = 'independent' THEN child.tenant_id
      ELSE child.parent_tenant_id
    END
WHERE child.parent_tenant_id IS NOT NULL
  AND (child.branch_billing_mode IS NULL OR child.billing_owner_tenant_id IS NULL);

ALTER TABLE tenants
  ADD KEY IF NOT EXISTS idx_tenants_billing_owner (billing_owner_tenant_id),
  ADD KEY IF NOT EXISTS idx_tenants_parent_billing (parent_tenant_id, branch_billing_mode);

CREATE TABLE IF NOT EXISTS network_branch_billing_changes (
  id BIGINT NOT NULL AUTO_INCREMENT,
  change_id VARCHAR(64) NOT NULL,
  parent_tenant_id VARCHAR(64) NOT NULL,
  branch_tenant_id VARCHAR(64) NOT NULL,
  from_mode ENUM('parent','independent') NOT NULL,
  to_mode ENUM('parent','independent') NOT NULL,
  billing_owner_tenant_id VARCHAR(64) NOT NULL,
  changed_by_user_id VARCHAR(64) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_network_branch_billing_change (change_id),
  KEY idx_network_branch_billing_history (parent_tenant_id, branch_tenant_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;