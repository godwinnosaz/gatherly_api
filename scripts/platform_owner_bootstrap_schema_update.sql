-- Gatherly first Platform Owner bootstrap schema
-- Run this in phpMyAdmin against the production Gatherly database.
-- This creates only the three platform identity/audit tables. It does not create an account.

CREATE TABLE IF NOT EXISTS `platform_users` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `platform_user_id` VARCHAR(64) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `password` VARCHAR(255) NOT NULL,
  `first_name` VARCHAR(100) NOT NULL,
  `last_name` VARCHAR(100) NOT NULL,
  `role` ENUM('platform_owner','platform_admin') NOT NULL DEFAULT 'platform_admin',
  `status` ENUM('active','suspended','deactivated') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_platform_users_public_id` (`platform_user_id`),
  UNIQUE KEY `uniq_platform_users_email` (`email`),
  KEY `idx_platform_users_role_status` (`role`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `platform_user_permissions` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `platform_user_id` VARCHAR(64) NOT NULL,
  `permission` VARCHAR(64) NOT NULL,
  `granted_by` VARCHAR(64) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_platform_user_permission` (`platform_user_id`, `permission`),
  KEY `idx_platform_user_permissions_user` (`platform_user_id`),
  CONSTRAINT `fk_platform_user_permissions_user`
    FOREIGN KEY (`platform_user_id`) REFERENCES `platform_users` (`platform_user_id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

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
  `outcome` ENUM('success','denied','failed') NOT NULL DEFAULT 'success',
  `details` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_platform_audit_logs_audit_id` (`audit_id`),
  KEY `idx_platform_audit_logs_actor` (`actor_id`),
  KEY `idx_platform_audit_logs_action` (`action`),
  KEY `idx_platform_audit_logs_target_tenant` (`target_tenant_id`),
  KEY `idx_platform_audit_logs_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Verification: all three tables should be returned.
SELECT TABLE_NAME, ENGINE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('platform_users', 'platform_user_permissions', 'platform_audit_logs')
ORDER BY TABLE_NAME;

-- Both counts must be zero before first-owner setup.
SELECT COUNT(*) AS existing_platform_owners
FROM platform_users
WHERE role = 'platform_owner';

SELECT COUNT(*) AS prior_owner_bootstrap_events
FROM platform_audit_logs
WHERE action = 'platform.owner.bootstrap';
