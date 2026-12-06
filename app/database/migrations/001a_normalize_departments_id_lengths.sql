-- Normalize the legacy departments public-id columns to the canonical 64-character format.
-- This is a safe schema-only adjustment for columns that already store canonical public IDs.
-- No data is rewritten; only the column lengths are tightened to match the canonical contract.

ALTER TABLE `departments`
    MODIFY `department_id` VARCHAR(64) NOT NULL,
    MODIFY `user_id` VARCHAR(64) NULL,
    MODIFY `tenant_id` VARCHAR(64) NOT NULL,
    MODIFY `leader_member_id` VARCHAR(64) NULL;
