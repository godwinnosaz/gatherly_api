-- Contact uniqueness belongs to a tenant membership, not to the person globally.
-- NULL values remain repeatable; application writes normalize blank values to NULL.
-- Before applying to a populated database, check for duplicate tenant/email and
-- tenant/phone pairs. Resolve duplicates within each tenant before adding indexes.
ALTER TABLE `members`
    ADD UNIQUE KEY `uniq_members_tenant_email` (`tenant_id`, `email`),
    ADD UNIQUE KEY `uniq_members_tenant_phone` (`tenant_id`, `phone`),
    ADD KEY `idx_members_phone` (`phone`);
