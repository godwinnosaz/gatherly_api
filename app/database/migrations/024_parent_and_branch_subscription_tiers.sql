-- Migration 024: Parent church and independently billed branch subscription tiers.
-- Safe catalogue update: does not delete organizations, subscriptions, payments, or branches.

-- The prior catalogue constrained categories to individual/network and forced branch_limit to a number.
-- Branch-specific plans and unlimited Enterprise limits require these two columns to support the new model.
ALTER TABLE subscription_plans
  MODIFY COLUMN category VARCHAR(32) NOT NULL DEFAULT 'individual',
  MODIFY COLUMN branch_limit INT NULL DEFAULT NULL;

UPDATE subscription_plans
SET name = 'Growth',
    category = 'individual',
    description = 'For a single growing church or fellowship workspace. Branch creation is not included.',
    monthly_price = 3000.00,
    annual_price = 31680.00,
    annual_discount_percentage = 12.00,
    member_limit = NULL,
    additional_branch_limit = 0,
    branch_limit = 1,
    features = JSON_ARRAY(
      'All Gatherly features included',
      'Unlimited members',
      'Single church workspace',
      'Expanded administration and reporting',
      'No branch creation'
    ),
    is_active = 1,
    is_available_for_checkout = 1
WHERE plan_key = 'growth';

UPDATE subscription_plans
SET name = 'Enterprise',
    category = 'network',
    description = 'For churches and fellowships that need multiple branches with parent-funded or independently billed arrangements.',
    monthly_price = 5000.00,
    annual_price = 52800.00,
    annual_discount_percentage = 12.00,
    member_limit = NULL,
    additional_branch_limit = NULL,
    branch_limit = NULL,
    features = JSON_ARRAY(
      'All Gatherly features included',
      'Unlimited members',
      'Parent church administration',
      'Create and manage unlimited branches',
      'Each branch can be parent-funded or independently subscribed at ₦1,500 or ₦3,000',
      'Network-wide coordination and reporting'
    ),
    is_active = 1,
    is_available_for_checkout = 1
WHERE plan_key = 'network';

INSERT INTO subscription_plans (
  plan_key, name, category, description, monthly_price, annual_price,
  annual_discount_percentage, member_limit, additional_branch_limit,
  branch_limit, email_automated_limit, bulk_email_enabled, features,
  is_active, is_available_for_checkout
)
SELECT 'branch_starter', 'Branch Starter', 'branch',
  'Starter subscription for an independently billed branch.',
  1500.00, 15840.00, 12.00, NULL, 0, 1, NULL, 1,
  JSON_ARRAY('All Gatherly features included', 'Independent branch workspace', 'Unlimited members'),
  1, 1
WHERE NOT EXISTS (SELECT 1 FROM subscription_plans WHERE plan_key = 'branch_starter');

INSERT INTO subscription_plans (
  plan_key, name, category, description, monthly_price, annual_price,
  annual_discount_percentage, member_limit, additional_branch_limit,
  branch_limit, email_automated_limit, bulk_email_enabled, features,
  is_active, is_available_for_checkout
)
SELECT 'branch_growth', 'Branch Growth', 'branch',
  'Growth subscription for an independently billed branch.',
  3000.00, 31680.00, 12.00, NULL, 0, 1, NULL, 1,
  JSON_ARRAY('All Gatherly features included', 'Independent branch workspace', 'Expanded administration and reporting', 'Unlimited members'),
  1, 1
WHERE NOT EXISTS (SELECT 1 FROM subscription_plans WHERE plan_key = 'branch_growth');

UPDATE subscription_plans
SET name = 'Branch Starter', category = 'branch', monthly_price = 1500.00,
    annual_price = 15840.00, member_limit = NULL, additional_branch_limit = 0,
    branch_limit = 1, is_active = 1, is_available_for_checkout = 1
WHERE plan_key = 'branch_starter';

UPDATE subscription_plans
SET name = 'Branch Growth', category = 'branch', monthly_price = 3000.00,
    annual_price = 31680.00, member_limit = NULL, additional_branch_limit = 0,
    branch_limit = 1, is_active = 1, is_available_for_checkout = 1
WHERE plan_key = 'branch_growth';
