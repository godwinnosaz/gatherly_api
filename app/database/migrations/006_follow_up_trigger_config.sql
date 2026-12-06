-- Migration 006: Add trigger_config to follow_up_campaigns
-- Phase 2B: Intelligent Member Follow-up Triggers
-- DO NOT EXECUTE DIRECTLY IN THIS ENVIRONMENT

ALTER TABLE `follow_up_campaigns`
    ADD COLUMN `trigger_config` JSON NULL AFTER `trigger_type`;
