CREATE TABLE IF NOT EXISTS `tenants` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `tenant_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `name` VARCHAR(255) NOT NULL,
    `slug` VARCHAR(255) NOT NULL,
    `owner_user_id` VARCHAR(64) NULL,
    `parent_tenant_id` VARCHAR(64) NULL,
    `plan_id` VARCHAR(64) NULL,
    `status` ENUM('active','suspended','trial') NOT NULL DEFAULT 'trial',
    `onboarding_step` INT NOT NULL DEFAULT 1,
    `onboarding_completed` TINYINT(1) NOT NULL DEFAULT 0,
    `ministry_type` VARCHAR(100) NULL,
    `denomination` VARCHAR(150) NULL,
    `location` VARCHAR(255) NULL,
    `contact_email` VARCHAR(255) NULL,
    `contact_phone` VARCHAR(50) NULL,
    `website` VARCHAR(255) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_tenants_tenant_id` (`tenant_id`),
    UNIQUE KEY `uniq_tenants_slug` (`slug`),
    KEY `idx_tenants_user_id` (`user_id`),
    KEY `idx_tenants_owner_user_id` (`owner_user_id`),
    KEY `idx_tenants_parent_tenant_id` (`parent_tenant_id`),
    KEY `idx_tenants_plan_id` (`plan_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `users` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `user_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `email` VARCHAR(255) NOT NULL,
    `password` VARCHAR(255) NOT NULL,
    `role` ENUM('platform_admin','fellowship_coordinator','super_admin','pastor','fellowship_admin','president','secretary','finance_officer','unit_head','department_leader','member') NOT NULL DEFAULT 'member',
    `name` VARCHAR(255) NOT NULL,
    `status` ENUM('active','inactive','pending') NOT NULL DEFAULT 'pending',
    `last_login` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_users_user_id` (`user_id`),
    UNIQUE KEY `uniq_users_tenant_email` (`tenant_id`, `email`),
    KEY `idx_users_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `user_roles` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `user_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `role` ENUM('platform_admin','fellowship_coordinator','super_admin','pastor','fellowship_admin','president','secretary','finance_officer','unit_head','department_leader','member') NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_user_roles_tenant_user_role` (`tenant_id`, `user_id`, `role`),
    KEY `idx_user_roles_user_id` (`user_id`),
    KEY `idx_user_roles_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `branches` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `branch_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `name` VARCHAR(150) NOT NULL,
    `slug` VARCHAR(150) NOT NULL,
    `address` VARCHAR(255) NULL,
    `location` VARCHAR(255) NULL,
    `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_branches_branch_id` (`branch_id`),
    UNIQUE KEY `uniq_branches_tenant_slug` (`tenant_id`, `slug`),
    KEY `idx_branches_tenant_id` (`tenant_id`),
    KEY `idx_branches_tenant_status` (`tenant_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `user_branches` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `user_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `branch_id` VARCHAR(64) NOT NULL,
    `scope` ENUM('assigned','manager','all') NOT NULL DEFAULT 'assigned',
    `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_user_branches_membership` (`tenant_id`, `user_id`, `branch_id`),
    KEY `idx_user_branches_tenant_branch_user` (`tenant_id`, `branch_id`, `user_id`),
    KEY `idx_user_branches_tenant_user_status` (`tenant_id`, `user_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `members` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `member_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `first_name` VARCHAR(100) NOT NULL,
    `last_name` VARCHAR(100) NOT NULL,
    `email` VARCHAR(255) NULL,
    `phone` VARCHAR(50) NULL,
    `gender` ENUM('M','F') NULL,
    `status` ENUM('active','inactive','archived','pending') NOT NULL DEFAULT 'active',
    `spiritual_growth_level` VARCHAR(100) NULL DEFAULT 'believer',
    `date_of_birth` DATE NULL,
    `address` VARCHAR(255) NULL,
    `joined_at` DATE NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_members_member_id` (`member_id`),
    KEY `idx_members_user_id` (`user_id`),
    KEY `idx_members_tenant_id` (`tenant_id`),
    KEY `idx_members_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `member_branches` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `member_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `branch_id` VARCHAR(64) NOT NULL,
    `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `is_primary` TINYINT(1) NOT NULL DEFAULT 0,
    `joined_at` DATE NULL,
    `left_at` DATE NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_member_branches_membership` (`tenant_id`, `member_id`, `branch_id`),
    KEY `idx_member_branches_tenant_branch_member` (`tenant_id`, `branch_id`, `member_id`),
    KEY `idx_member_branches_tenant_member_status` (`tenant_id`, `member_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `departments` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `department_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `name` VARCHAR(150) NOT NULL,
    `description` TEXT NULL,
    `leader_member_id` VARCHAR(64) NULL,
    `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_departments_department_id` (`department_id`),
    KEY `idx_departments_user_id` (`user_id`),
    KEY `idx_departments_tenant_id` (`tenant_id`),
    KEY `idx_departments_leader_member_id` (`leader_member_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `member_departments` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `member_id` VARCHAR(64) NOT NULL,
    `department_id` VARCHAR(64) NOT NULL,
    `role` VARCHAR(100) NOT NULL DEFAULT 'member',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_member_departments_member_department` (`member_id`, `department_id`),
    KEY `idx_member_departments_user_id` (`user_id`),
    KEY `idx_member_departments_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `invitations` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `email` VARCHAR(255) NOT NULL,
    `role` ENUM('platform_admin','super_admin','pastor','fellowship_admin','president','secretary','finance_officer','unit_head','department_leader','member') NOT NULL,
    `token` VARCHAR(255) NOT NULL,
    `status` ENUM('pending','accepted','expired') NOT NULL DEFAULT 'pending',
    `expires_at` DATETIME NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_invitations_token` (`token`),
    KEY `idx_invitations_user_id` (`user_id`),
    KEY `idx_invitations_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `events` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `event_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `event_date` DATETIME NOT NULL,
    `end_date` DATETIME NULL,
    `location` VARCHAR(255) NULL,
    `type` VARCHAR(100) NOT NULL,
    `status` ENUM('scheduled','ongoing','completed','cancelled') NOT NULL DEFAULT 'scheduled',
    `max_attendees` INT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_events_event_id` (`event_id`),
    KEY `idx_events_user_id` (`user_id`),
    KEY `idx_events_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `event_registrations` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `registration_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `event_id` VARCHAR(64) NOT NULL,
    `member_id` VARCHAR(64) NOT NULL,
    `status` ENUM('rsvp','checked_in','cancelled') NOT NULL DEFAULT 'rsvp',
    `checked_in_at` DATETIME NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_event_registrations_registration_id` (`registration_id`),
    UNIQUE KEY `uniq_event_registrations_event_member` (`event_id`, `member_id`),
    KEY `idx_event_registrations_user_id` (`user_id`),
    KEY `idx_event_registrations_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `attendance_sessions` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `session_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `event_id` VARCHAR(64) NULL,
    `title` VARCHAR(255) NOT NULL,
    `session_date` DATE NOT NULL,
    `type` VARCHAR(100) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_attendance_sessions_session_id` (`session_id`),
    KEY `idx_attendance_sessions_user_id` (`user_id`),
    KEY `idx_attendance_sessions_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `attendance_records` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `record_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `session_id` VARCHAR(64) NOT NULL,
    `member_id` VARCHAR(64) NOT NULL,
    `status` ENUM('present','absent','excused') NOT NULL DEFAULT 'present',
    `marked_by_user_id` VARCHAR(64) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_attendance_records_record_id` (`record_id`),
    UNIQUE KEY `uniq_attendance_records_session_member` (`session_id`, `member_id`),
    KEY `idx_attendance_records_user_id` (`user_id`),
    KEY `idx_attendance_records_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `fund_categories` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `category_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `name` VARCHAR(150) NOT NULL,
    `type` ENUM('income','expense') NOT NULL,
    `description` TEXT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_fund_categories_category_id` (`category_id`),
    KEY `idx_fund_categories_user_id` (`user_id`),
    KEY `idx_fund_categories_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `finance_accounts` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `account_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `parent_account_id` VARCHAR(64) NULL,
    `department_id` VARCHAR(64) NULL,
    `account_name` VARCHAR(150) NOT NULL,
    `account_code` VARCHAR(50) NULL,
    `account_type` ENUM('main','unit','sub_account') NOT NULL DEFAULT 'unit',
    `opening_balance` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `current_balance` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `status` ENUM('active','inactive') NOT NULL DEFAULT 'active',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_finance_accounts_account_id` (`account_id`),
    KEY `idx_finance_accounts_user_id` (`user_id`),
    KEY `idx_finance_accounts_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `finances` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `transaction_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `account_id` VARCHAR(64) NULL,
    `category_id` VARCHAR(64) NULL,
    `member_id` VARCHAR(64) NULL,
    `budget_request_id` VARCHAR(64) NULL,
    `type` ENUM('income','expense') NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL,
    `payment_method` ENUM('cash','bank_transfer','online','cheque','pos') NULL,
    `description` TEXT NULL,
    `reference_number` VARCHAR(255) NULL,
    `transaction_date` DATE NOT NULL,
    `status` ENUM('pending','completed','cancelled') NOT NULL DEFAULT 'completed',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_finances_transaction_id` (`transaction_id`),
    KEY `idx_finances_user_id` (`user_id`),
    KEY `idx_finances_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `notification_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `title` VARCHAR(200) NOT NULL,
    `message` TEXT NOT NULL,
    `type` VARCHAR(80) NOT NULL DEFAULT 'general',
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_notifications_notification_id` (`notification_id`),
    KEY `idx_notifications_user_id` (`user_id`),
    KEY `idx_notifications_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `flows` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `flow_id` VARCHAR(64) NOT NULL,
    `user_id` VARCHAR(64) NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `flow_key` VARCHAR(120) NOT NULL,
    `name` VARCHAR(160) NOT NULL,
    `type` VARCHAR(80) NOT NULL DEFAULT 'custom',
    `description` TEXT NULL,
    `status` ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    `flow_json` LONGTEXT NOT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_flows_flow_id` (`flow_id`),
    UNIQUE KEY `uniq_flows_tenant_key` (`tenant_id`, `flow_key`),
    KEY `idx_flows_user_id` (`user_id`),
    KEY `idx_flows_tenant_id` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
