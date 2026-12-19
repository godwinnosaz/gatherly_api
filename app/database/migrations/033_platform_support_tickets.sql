-- Gatherly platform owner console: customer support ticketing
-- Safe to apply once through the existing migration runner.
CREATE TABLE IF NOT EXISTS support_tickets (
    id INT NOT NULL AUTO_INCREMENT,
    ticket_id VARCHAR(64) NOT NULL,
    tenant_id VARCHAR(64) NOT NULL,
    created_by_user_id VARCHAR(64) NOT NULL,
    subject VARCHAR(200) NOT NULL,
    category VARCHAR(32) NOT NULL DEFAULT 'general',
    priority ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
    status ENUM('open','in_progress','waiting_customer','resolved','closed') NOT NULL DEFAULT 'open',
    assigned_platform_user_id VARCHAR(64) NULL,
    last_message_at DATETIME NULL,
    resolved_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_support_ticket_id (ticket_id),
    KEY idx_support_ticket_tenant (tenant_id),
    KEY idx_support_ticket_status_priority (status, priority),
    KEY idx_support_ticket_assignee (assigned_platform_user_id),
    KEY idx_support_ticket_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS support_ticket_messages (
    id INT NOT NULL AUTO_INCREMENT,
    message_id VARCHAR(64) NOT NULL,
    ticket_id VARCHAR(64) NOT NULL,
    author_type ENUM('tenant','platform') NOT NULL,
    author_id VARCHAR(64) NOT NULL,
    body TEXT NOT NULL,
    is_internal TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_support_message_id (message_id),
    KEY idx_support_messages_ticket_created (ticket_id, created_at),
    KEY idx_support_messages_internal (ticket_id, is_internal)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
