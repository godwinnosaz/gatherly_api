# Gatherly canonical database foundation

The Gatherly backend has historically mixed several schema conventions, including:

- internal integer keys (`id`)
- public resource IDs (`tenant_id`, `user_id`, `branch_id`, `member_id`, `event_id`)
- tenant-scoped lookups with compatibility fallbacks
- multiple SQL files created at different times with different assumptions

This directory now defines the canonical model that all future Gatherly development must follow.

## Canonical ID strategy

Use one clear rule across the application:

- `id`: internal database primary key, integer auto-increment, never exposed as the canonical business identifier
- `*_id`: public, business-safe identifier stored as a string, used for API payloads, cross-table joins, and tenant/branch ownership checks

Examples:

- `tenants.id` is internal PK
- `tenants.tenant_id` is the canonical tenant identifier for joins and auth claims
- `users.user_id` is the canonical user identifier in tokens and tenant membership lookups
- `branches.branch_id` is the canonical branch identifier for branch-scoped access
- `members.member_id` is the canonical member identifier

This strategy matches the existing SQL dump in `uxxogqnd_gatherly_db.sql` and avoids ambiguous multi-ID compatibility logic.

## Canonical ownership model

The authoritative hierarchy is:

Tenant -> Branches -> Users/Members -> Resources

Rules:

- A tenant owns its users, members, departments, events, finance records, budgets, and onboarding state.
- A branch belongs to exactly one tenant.
- User and member membership records must carry both `tenant_id` and `branch_id` when branch-scoped.
- Cross-tenant or cross-branch references are not valid.
- Resource tables must specify the owning tenant even if they also support branch-level filtering.

## Canonical migration rule

All schema changes must go through the migration system under `app/database/migrations/`.

- `001_canonical_foundation.sql` defines the authoritative schema for the core SaaS domain.
- `002_canonical_constraints.sql` adds the cross-table integrity rules.
- The current sequence contains 24 files, including `008a_required_application_schema.sql`, which creates the active legacy tables required before migration 009, and `022_tenant_scoped_member_contact_uniqueness.sql`, which enforces per-tenant member email/phone uniqueness while allowing cross-tenant reuse.
- `scripts/run_schema_migrations.php` validates filenames/order and applied checksums, acquires a MariaDB advisory lock, records durable `running`/`failed` state before each migration, and verifies schema postconditions.
- `scripts/validate_canonical_schema.php` checks tenant, branch, and foreign-key integrity.

This replaces the previous pattern of multiple ad hoc SQL files and runtime schema guessing.

MariaDB DDL may implicitly commit, so the runner does not claim that a
transaction makes a migration atomic. A failed or interrupted migration is
left dirty and blocks normal execution. Never automatically rerun it or
manually mark it applied: inspect the recorded checksum, error, and actual
schema, then use the explicit operator recovery flow in the runner help and
the [local migration-readiness report](../../../gatherly_frontend/docs/development/LOCAL_DATABASE_MIGRATION_READINESS.md).

The corrected local sequence has only passed static parsing and automated
tests so far. Before any migration execution, test the exact files against a
disposable MariaDB 10.11.16 schema and review the plan catalogue and recovery
results. Do not use the historical MySQL dump as a baseline or run this
sequence against an existing ledger without a separate reconciliation.
