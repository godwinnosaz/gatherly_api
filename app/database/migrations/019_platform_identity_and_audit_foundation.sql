-- Migration 019: Platform Identity, Authentication, Authorization, and Audit Foundation
-- Establishes:
-- 1. Dedicated platform_users table for internal platform administrators and platform owner
-- 2. platform_user_permissions for granular, explicitly assigned internal permissions
-- 3. platform_audit_logs for immutable security auditing of administrative and sensitive operations

-- 1. Create platform_users table
CREATE TABLE IF NOT EXISTS `platform_users` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `platform_user_id` VARCHAR(64) NOT NULL,
    `email` VARCHAR(191) NOT NULL,
    `password` VARCHAR(255) NOT NULL,
    `first_name` VARCHAR(100) NOT NULL,
    `last_name` VARCHAR(100) NOT NULL,
    `role` ENUM('platform_owner', 'platform_admin') NOT NULL DEFAULT 'platform_admin',
    `status` ENUM('active', 'suspended', 'deactivated') NOT NULL DEFAULT 'active',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_platform_users_public_id` (`platform_user_id`),
    UNIQUE KEY `uniq_platform_users_email` (`email`),
    KEY `idx_platform_users_role_status` (`role`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 2. Create platform_user_permissions table
CREATE TABLE IF NOT EXISTS `platform_user_permissions` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `platform_user_id` VARCHAR(64) NOT NULL,
    `permission` VARCHAR(64) NOT NULL,
    `granted_by` VARCHAR(64) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_platform_user_permission` (`platform_user_id`, `permission`),
    KEY `idx_platform_user_permissions_user` (`platform_user_id`),
    CONSTRAINT `fk_platform_user_permissions_user` FOREIGN KEY (`platform_user_id`) REFERENCES `platform_users` (`platform_user_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 3. Create platform_audit_logs table
CREATE TABLE IF NOT EXISTS `platform_audit_logs` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `audit_id` VARCHAR(64) NOT NULL,
    `actor_id` VARCHAR(64) NOT NULL,
    `actor_role` VARCHAR(32) NOT NULL,
    `action` VARCHAR(100) NOT NULL,
    `resource_type` VARCHAR(64) NOT NULL,
    `resource_id` VARCHAR(64) NULL,
    `target_tenant_id` VARCHAR(64) NULL,
    `ip_address` VARCHAR(45) NULL,
    `user_agent` VARCHAR(255) NULL,
    `outcome` ENUM('success', 'denied', 'failed') NOT NULL DEFAULT 'success',
    `details` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_platform_audit_logs_audit_id` (`audit_id`),
    KEY `idx_platform_audit_logs_actor` (`actor_id`),
    KEY `idx_platform_audit_logs_action` (`action`),
    KEY `idx_platform_audit_logs_target_tenant` (`target_tenant_id`),
    KEY `idx_platform_audit_logs_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
