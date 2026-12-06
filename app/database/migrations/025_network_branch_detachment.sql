-- Migration 025: auditable conversion of a network branch into a standalone organization.
-- Tenant-scoped records are intentionally not moved or deleted; tenant_id remains unchanged.

CREATE TABLE IF NOT EXISTS network_branch_detachments (
  id BIGINT NOT NULL AUTO_INCREMENT,
  detachment_id VARCHAR(64) NOT NULL,
  parent_tenant_id VARCHAR(64) NOT NULL,
  branch_tenant_id VARCHAR(64) NOT NULL,
  previous_billing_mode ENUM('parent','independent') NOT NULL,
  standalone_plan_key VARCHAR(64) NOT NULL,
  previous_plan_key VARCHAR(64) NULL,
  previous_subscription_status VARCHAR(32) NULL,
  initiated_by_user_id VARCHAR(64) NOT NULL,
  notes VARCHAR(500) NULL,
  preserved_context JSON NULL,
  detached_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_network_branch_detachment (detachment_id),
  KEY idx_network_branch_detachments_parent (parent_tenant_id, detached_at),
  KEY idx_network_branch_detachments_branch (branch_tenant_id, detached_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
