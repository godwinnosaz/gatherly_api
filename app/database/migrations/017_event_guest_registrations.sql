CREATE TABLE IF NOT EXISTS `event_guest_registrations` (
    `registration_id` VARCHAR(64) NOT NULL,
    `event_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `guest_name` VARCHAR(255) NOT NULL,
    `email` VARCHAR(255) NOT NULL,
    `phone` VARCHAR(64) NULL,
    `date_of_birth` DATE NULL,
    `status` VARCHAR(32) NOT NULL DEFAULT 'registered',
    `source` VARCHAR(32) NOT NULL DEFAULT 'public',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`registration_id`),
    UNIQUE KEY `uq_event_guest_email` (`event_id`, `email`),
    KEY `idx_event_guest_registrations_event` (`event_id`),
    KEY `idx_event_guest_registrations_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
