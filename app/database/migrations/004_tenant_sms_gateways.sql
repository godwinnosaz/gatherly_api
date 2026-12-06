CREATE TABLE IF NOT EXISTS `tenant_sms_gateways` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `sms_gateway_id` VARCHAR(64) NOT NULL,
    `tenant_id` VARCHAR(64) NOT NULL,
    `provider` VARCHAR(40) NOT NULL,
    `credential_ciphertext` TEXT NOT NULL,
    `credential_iv` VARCHAR(64) NOT NULL,
    `credential_tag` VARCHAR(64) NOT NULL,
    `sender_identity` VARCHAR(32) NOT NULL,
    `api_url` VARCHAR(512) NOT NULL DEFAULT 'https://api.httpsms.com/v1/messages/send',
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_tenant_sms_gateways_public_id` (`sms_gateway_id`),
    UNIQUE KEY `uniq_tenant_sms_gateways_tenant` (`tenant_id`),
    CONSTRAINT `fk_tenant_sms_gateways_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`tenant_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;