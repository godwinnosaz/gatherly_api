-- Migration 007: SMS Delivery Webhooks and Campaign Analytics
-- Phase 2C: SMS Delivery Webhooks + Campaign Analytics
-- DO NOT EXECUTE DIRECTLY IN THIS ENVIRONMENT

-- 1. Extend sms_messages table to support delivered status and timestamp
ALTER TABLE `sms_messages`
    MODIFY COLUMN `status` ENUM('sending','queued','processing','sent','delivered','failed') NOT NULL DEFAULT 'sending',
    ADD COLUMN `delivered_at` DATETIME NULL AFTER `sent_at`,
    ADD KEY `idx_sms_messages_provider_msg` (`tenant_id`, `provider_message_id`),
    ADD KEY `idx_sms_messages_status_delivered` (`tenant_id`, `status`, `delivered_at`);

-- 2. Extend follow_up_executions table to support delivered status and timestamp
ALTER TABLE `follow_up_executions`
    MODIFY COLUMN `status` ENUM('scheduled', 'processing', 'sent', 'delivered', 'failed', 'cancelled', 'skipped') NOT NULL DEFAULT 'scheduled',
    ADD COLUMN `delivered_at` DATETIME NULL AFTER `completed_at`,
    ADD KEY `idx_follow_up_executions_campaign_status` (`campaign_id`, `status`);

-- 3. Add webhook secret column to tenant_sms_gateways
ALTER TABLE `tenant_sms_gateways`
    ADD COLUMN `webhook_secret` VARCHAR(128) NULL AFTER `api_url`;

-- 4. Create webhook event idempotency table
CREATE TABLE IF NOT EXISTS `sms_delivery_events` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `event_id` VARCHAR(128) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `sms_message_id` VARCHAR(64) NOT NULL,
    `provider` VARCHAR(40) NOT NULL,
    `provider_message_id` VARCHAR(128) NOT NULL,
    `event_type` VARCHAR(64) NOT NULL,
    `normalized_status` ENUM('queued','sent','delivered','failed','rejected','unknown') NOT NULL,
    `raw_payload` JSON NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_delivery_events_event_id` (`event_id`),
    KEY `idx_delivery_events_provider_msg` (`tenant_id`, `provider_message_id`),
    KEY `idx_delivery_events_message` (`sms_message_id`),
    CONSTRAINT `fk_delivery_events_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`tenant_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
