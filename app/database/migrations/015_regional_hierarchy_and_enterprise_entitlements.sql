-- Migration 015: Regional Hierarchy & Enterprise Entitlements
-- Supports:
-- 1. Regions entity for multi-branch regional clustering within parent organization
-- 2. Optional branch-to-region assignments (branches without a region remain valid)
-- 3. Regional supervisor assignments with strict tenant and boundary isolation
-- 4. Custom enterprise branch entitlements (support for 21, 50, 100+ additional branches)
-- 5. Safe archival policy: Deleting/archiving a region never cascade-deletes branches

-- 1. Create regions table
CREATE TABLE IF NOT EXISTS `regions` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `region_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `name` VARCHAR(150) NOT NULL,
    `code` VARCHAR(50) NULL,
    `description` TEXT NULL,
    `status` ENUM('active', 'archived') NOT NULL DEFAULT 'active',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_regions_public_id` (`region_id`),
    UNIQUE KEY `uniq_regions_tenant_name` (`tenant_id`, `name`),
    KEY `idx_regions_tenant_status` (`tenant_id`, `status`),
    CONSTRAINT `fk_regions_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`tenant_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 2. Add region_id to branches table if not exists
SET @dbname = DATABASE();
SET @tablename = 'branches';

SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = 'region_id'
  ) > 0,
  'SELECT 1',
  'ALTER TABLE branches ADD COLUMN `region_id` VARCHAR(64) NULL AFTER `tenant_id`, ADD KEY `idx_branches_tenant_region` (`tenant_id`, `region_id`);'
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

-- 3. Create user_regions table (Regional supervisor assignments)
CREATE TABLE IF NOT EXISTS `user_regions` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `user_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `region_id` VARCHAR(64) NOT NULL,
    `role` VARCHAR(64) NOT NULL DEFAULT 'regional_supervisor',
    `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_user_tenant_region` (`user_id`, `tenant_id`, `region_id`),
    KEY `idx_user_regions_user` (`user_id`, `tenant_id`, `status`),
    KEY `idx_user_regions_region` (`region_id`, `status`),
    CONSTRAINT `fk_user_regions_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`tenant_id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_user_regions_region` FOREIGN KEY (`region_id`) REFERENCES `regions` (`region_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 4. Create custom_enterprise_entitlements table (Auditable Enterprise Tiering > 20 Branches)
CREATE TABLE IF NOT EXISTS `custom_enterprise_entitlements` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `entitlement_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `custom_additional_branch_limit` INT NOT NULL DEFAULT 20,
    `custom_member_limit` INT NULL,
    `approved_by_user_id` VARCHAR(64) NOT NULL,
    `notes` TEXT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_enterprise_entitlements_public_id` (`entitlement_id`),
    UNIQUE KEY `uniq_enterprise_entitlements_tenant` (`tenant_id`),
    KEY `idx_enterprise_entitlements_active` (`tenant_id`, `is_active`),
    CONSTRAINT `fk_enterprise_entitlements_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`tenant_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
