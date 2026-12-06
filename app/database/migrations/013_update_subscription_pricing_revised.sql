-- Migration 013: Update Subscription Plans to Revised Pricing Tiers (12% Annual Discount)
-- Sets monthly and annual prices:
-- Starter:  ₦3,500/mo, ₦36,960/yr (Annual Savings: ₦5,040, Monthly equiv: ₦3,080)
-- Growth:   ₦8,500/mo, ₦89,760/yr (Annual Savings: ₦12,240, Monthly equiv: ₦7,480)
-- Advanced: ₦18,500/mo, ₦195,360/yr (Annual Savings: ₦26,640, Monthly equiv: ₦16,280)
-- Network:  ₦25,000/mo, ₦264,000/yr (Annual Savings: ₦36,000, Monthly equiv: ₦22,000)

-- Explicitly revise only standard rows that still match 011/012 defaults.
-- Custom values and deliberately inactive catalogue rows are left untouched.
UPDATE `subscription_plans`
SET `monthly_price` = 3500.00, `annual_discount_percentage` = 12.00, `annual_price` = 36960.00
WHERE `plan_key` = 'starter' AND `is_active` = 1
  AND `monthly_price` = 3000.00 AND `annual_price` = 31680.00
  AND `annual_discount_percentage` = 12.00;

UPDATE `subscription_plans`
SET `monthly_price` = 8500.00, `annual_discount_percentage` = 12.00, `annual_price` = 89760.00
WHERE `plan_key` = 'growth' AND `is_active` = 1
  AND `monthly_price` = 8000.00 AND `annual_price` = 84480.00
  AND `annual_discount_percentage` = 12.00;

UPDATE `subscription_plans`
SET `monthly_price` = 18500.00, `annual_discount_percentage` = 12.00, `annual_price` = 195360.00
WHERE `plan_key` = 'advanced' AND `is_active` = 1
  AND `monthly_price` = 18000.00 AND `annual_price` = 190080.00
  AND `annual_discount_percentage` = 12.00;

UPDATE `subscription_plans`
SET `monthly_price` = 25000.00, `annual_discount_percentage` = 12.00, `annual_price` = 264000.00
WHERE `plan_key` = 'network' AND `is_active` = 1
  AND `monthly_price` = 25000.00 AND `annual_price` = 264000.00
  AND `annual_discount_percentage` = 12.00;
