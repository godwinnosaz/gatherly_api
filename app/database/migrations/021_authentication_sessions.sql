-- Authentication sessions bind tenant and platform access tokens to revocable
-- database records. Ownership is verified against the authoritative identity
-- tables by Controller; nullable scope-specific IDs avoid conditional FKs.
CREATE TABLE IF NOT EXISTS `sessions` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `session_id` VARCHAR(64) NOT NULL,
    `auth_scope` ENUM('tenant', 'platform') NOT NULL,
    `tenant_id` VARCHAR(64) NULL,
    `user_id` VARCHAR(64) NULL,
    `platform_user_id` VARCHAR(64) NULL,
    `jti_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `revoked_at` DATETIME NULL,
    `revocation_reason` VARCHAR(32) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_sessions_session_id` (`session_id`),
    UNIQUE KEY `uniq_sessions_jti_hash` (`jti_hash`),
    KEY `idx_sessions_tenant_user_expiry` (`auth_scope`, `tenant_id`, `user_id`, `expires_at`),
    KEY `idx_sessions_platform_user_expiry` (`auth_scope`, `platform_user_id`, `expires_at`),
    KEY `idx_sessions_expiry_revoked` (`expires_at`, `revoked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
