-- Migration 012: Update Subscription Plans to 12% Annual Discount and Authoritative Pricing
-- Sets annual prices using formula: annual_price = round(monthly_price * 12 * 0.88)
-- Starter:  ₦31,680 (Savings: ₦4,320)
-- Growth:   ₦84,480 (Savings: ₦11,520)
-- Advanced: ₦190,080 (Savings: ₦25,920)
-- Network:  ₦264,000 (Savings: ₦36,000)

-- These are explicit catalogue revisions from the values seeded by 011.
-- Guard on the prior standard values so custom or inactive plans are preserved.
UPDATE `subscription_plans`
SET `annual_discount_percentage` = 12.00, `annual_price` = 31680.00
WHERE `plan_key` = 'starter' AND `is_active` = 1
  AND `monthly_price` = 3000.00 AND `annual_price` = 31680.00
  AND `annual_discount_percentage` = 12.00;

UPDATE `subscription_plans`
SET `annual_discount_percentage` = 12.00, `annual_price` = 84480.00
WHERE `plan_key` = 'growth' AND `is_active` = 1
  AND `monthly_price` = 8000.00 AND `annual_price` = 84480.00
  AND `annual_discount_percentage` = 12.00;

UPDATE `subscription_plans`
SET `annual_discount_percentage` = 12.00, `annual_price` = 190080.00
WHERE `plan_key` = 'advanced' AND `is_active` = 1
  AND `monthly_price` = 18000.00 AND `annual_price` = 190080.00
  AND `annual_discount_percentage` = 12.00;

UPDATE `subscription_plans`
SET `annual_discount_percentage` = 12.00, `annual_price` = 264000.00
WHERE `plan_key` = 'network' AND `is_active` = 1
  AND `monthly_price` = 25000.00 AND `annual_price` = 264000.00
  AND `annual_discount_percentage` = 12.00;
