-- Migration 030: allow region-scoped invitations to persist their requested scope.
ALTER TABLE invitations
    MODIFY COLUMN scope_type ENUM('tenant', 'branch', 'region', 'department')
    NOT NULL DEFAULT 'tenant';
