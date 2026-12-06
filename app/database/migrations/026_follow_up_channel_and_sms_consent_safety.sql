-- Migration 026: persist follow-up delivery channel and fail closed on missing SMS consent.
-- Legacy active campaigns did not store a channel; pause them so administrators can review
-- and explicitly resume them with a chosen channel rather than silently switching delivery.
ALTER TABLE follow_up_campaigns
  ADD COLUMN channel ENUM('email', 'sms') NOT NULL DEFAULT 'email' AFTER trigger_type;

UPDATE follow_up_campaigns
SET status = 'paused', updated_at = NOW()
WHERE status = 'active';

-- A missing consent record is not consent. Make future consent rows opt out by default.
ALTER TABLE member_communication_consents
  MODIFY COLUMN consent_status ENUM('opted_in', 'opted_out') NOT NULL DEFAULT 'opted_out';
