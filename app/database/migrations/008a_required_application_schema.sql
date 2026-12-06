-- Create verified tables still used by the current application but absent from
-- the canonical migration foundation. Keep this before 009, which indexes
-- budget_requests.

CREATE TABLE IF NOT EXISTS `announcements` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `announcement_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `content` TEXT NOT NULL,
    `target_audience` VARCHAR(255) NULL DEFAULT 'all',
    `status` ENUM('draft', 'published', 'archived') NULL DEFAULT 'published',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_announcements_announcement_id` (`announcement_id`),
    KEY `idx_announcements_user_id` (`user_id`),
    KEY `idx_announcements_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `approval_logs` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `log_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `entity_type` VARCHAR(100) NOT NULL,
    `entity_id` VARCHAR(64) NOT NULL,
    `action` ENUM('created', 'submitted', 'reviewed', 'approved', 'declined', 'returned', 'completed') NOT NULL,
    `stage` VARCHAR(100) NOT NULL,
    `comment` TEXT NULL,
    `acted_by_user_id` VARCHAR(64) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_approval_logs_log_id` (`log_id`),
    KEY `idx_approval_logs_user_id` (`user_id`),
    KEY `idx_approval_logs_tenant_id` (`tenant_id`),
    KEY `idx_approval_logs_entity` (`entity_type`, `entity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `attendance` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `attendance_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `event_id` VARCHAR(64) NOT NULL,
    `member_id` VARCHAR(64) NOT NULL,
    `status` ENUM('present', 'absent', 'late', 'excused') NULL DEFAULT 'present',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_attendance_attendance_id` (`attendance_id`),
    KEY `idx_attendance_user_id` (`user_id`),
    KEY `idx_attendance_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `branding` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `logo_url` VARCHAR(500) NULL,
    `primary_color` VARCHAR(20) NULL DEFAULT '#0F172A',
    `secondary_color` VARCHAR(20) NULL DEFAULT '#EAB308',
    `custom_domain` VARCHAR(255) NULL,
    `app_name_override` VARCHAR(255) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_branding_tenant_id` (`tenant_id`),
    KEY `idx_branding_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `budget_requests` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `request_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `department_id` VARCHAR(64) NULL,
    `account_id` VARCHAR(64) NULL,
    `requested_by_user_id` VARCHAR(64) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `amount` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `purpose` TEXT NULL,
    `status` ENUM('draft', 'submitted', 'under_review', 'approved', 'declined', 'returned', 'completed') NOT NULL DEFAULT 'draft',
    `current_stage` ENUM('unit_head', 'secretary', 'president', 'completed') NOT NULL DEFAULT 'unit_head',
    `reviewed_by_user_id` VARCHAR(64) NULL,
    `approved_by_user_id` VARCHAR(64) NULL,
    `declined_by_user_id` VARCHAR(64) NULL,
    `review_comment` TEXT NULL,
    `approval_comment` TEXT NULL,
    `decline_reason` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_budget_requests_request_id` (`request_id`),
    KEY `idx_budget_requests_user_id` (`user_id`),
    KEY `idx_budget_requests_tenant_id` (`tenant_id`),
    KEY `idx_budget_requests_status` (`status`),
    KEY `idx_budget_requests_stage` (`current_stage`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `budget_request_items` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `item_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `request_id` VARCHAR(64) NOT NULL,
    `item_name` VARCHAR(255) NOT NULL,
    `quantity` INT NOT NULL DEFAULT 1,
    `unit_cost` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `total` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_budget_request_items_item_id` (`item_id`),
    KEY `idx_budget_request_items_user_id` (`user_id`),
    KEY `idx_budget_request_items_tenant_id` (`tenant_id`),
    KEY `idx_budget_request_items_request_id` (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `chats` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `chat_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `user_id_1` VARCHAR(64) NOT NULL,
    `user_id_2` VARCHAR(64) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_chats_chat_id` (`chat_id`),
    UNIQUE KEY `uniq_chats_pair` (`user_id_1`, `user_id_2`),
    KEY `idx_chats_user_id` (`user_id`),
    KEY `idx_chats_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `messages` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `message_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `chat_id` VARCHAR(64) NOT NULL,
    `sender_user_id` VARCHAR(64) NOT NULL,
    `message` TEXT NOT NULL,
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_messages_message_id` (`message_id`),
    KEY `idx_messages_user_id` (`user_id`),
    KEY `idx_messages_tenant_id` (`tenant_id`),
    KEY `idx_messages_chat_id` (`chat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Branch ownership is used by current event creation, filtering, and reporting.
ALTER TABLE `events`
    ADD COLUMN `branch_id` VARCHAR(64) NULL AFTER `tenant_id`,
    ADD KEY `idx_events_tenant_branch` (`tenant_id`, `branch_id`),
    ADD CONSTRAINT `fk_events_branch`
        FOREIGN KEY (`branch_id`) REFERENCES `branches` (`branch_id`)
        ON DELETE SET NULL ON UPDATE CASCADE;

-- Match the public notification payload capacity in the reference schema.
ALTER TABLE `notifications`
    MODIFY COLUMN `title` VARCHAR(255) NOT NULL,
    MODIFY COLUMN `type` VARCHAR(100) NOT NULL DEFAULT 'general';
