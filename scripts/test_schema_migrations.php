<?php

require_once __DIR__ . '/schema_migrations_lib.php';
require_once dirname(__DIR__) . '/app/services/BillingService.php';
require_once dirname(__DIR__) . '/app/services/EntitlementService.php';

function migrationTestAssert(string $name, bool $passed, array &$failures): void
{
    if (!$passed) {
        $failures[] = $name;
    }
}

function migrationTestThrows(callable $callback): bool
{
    try {
        $callback();
    } catch (Throwable $exception) {
        return true;
    }
    return false;
}

$failures = [];
$migrationDirectory = dirname(__DIR__) . '/app/database/migrations';
$files = SchemaMigrationTools::migrationFiles($migrationDirectory);
$names = array_map('basename', $files);

migrationTestAssert('all 35 migrations have valid lexical execution order', count($files) === 35, $failures);
migrationTestAssert('001a follows 001', $names[1] === '001a_normalize_departments_id_lengths.sql', $failures);
migrationTestAssert(
    '032 makes legacy branch administrator invitation Super Admin-only',
    in_array('032_super_admin_only_branch_admin_invitations.sql', $names, true) &&
        strpos(file_get_contents($migrationDirectory . '/032_super_admin_only_branch_admin_invitations.sql'), 'is_tenant_assignable = 0') !== false,
    $failures
);
SchemaMigrationTools::assertAppliedMigrationOrder(array_slice($names, 0, 3), $files);
migrationTestAssert(
    'migration ledger must be a contiguous execution-order prefix',
    migrationTestThrows(function () use ($names, $files) {
        SchemaMigrationTools::assertAppliedMigrationOrder([$names[0], $names[2]], $files);
    }),
    $failures
);
$index008a = array_search('008a_required_application_schema.sql', $names, true);
$index009 = array_search('009_performance_composite_indexes.sql', $names, true);
migrationTestAssert('008a executes before 009', $index008a !== false && $index009 !== false && $index008a < $index009, $failures);

$split = SchemaMigrationTools::splitSqlStatements(
    "-- a comment with ;\nINSERT INTO `example` VALUES ('value;still one'); # another ;\nSELECT \"two;parts\";"
);
migrationTestAssert('SQL splitting ignores semicolons in comments and strings', count($split) === 2, $failures);
$bomSplit = SchemaMigrationTools::splitSqlStatements("\xEF\xBB\xBF-- UTF-8 BOM comment\nCREATE TABLE bom_probe (id INT NOT NULL)");
migrationTestAssert(
    'SQL splitting strips a UTF-8 BOM before the leading comment',
    count($bomSplit) === 1 && strpos($bomSplit[0], "\xEF\xBB\xBF") === false && strpos($bomSplit[0], 'CREATE TABLE bom_probe') !== false,
    $failures
);
migrationTestAssert(
    'unterminated SQL strings fail closed',
    migrationTestThrows(function () {
        SchemaMigrationTools::splitSqlStatements("SELECT 'unfinished");
    }),
    $failures
);

$hash = hash('sha256', 'migration-content');
migrationTestAssert('matching migration checksum is accepted', SchemaMigrationTools::checksumMatches($hash, $hash), $failures);
migrationTestAssert('changed migration checksum is rejected', !SchemaMigrationTools::checksumMatches($hash, hash('sha256', 'changed-content')), $failures);
migrationTestAssert(
    'dirty migration states block normal execution',
    SchemaMigrationTools::hasDirtyRuns([['state' => 'running']]) &&
        SchemaMigrationTools::hasDirtyRuns([['state' => 'failed']]) &&
        !SchemaMigrationTools::hasDirtyRuns([['state' => 'applied'], ['state' => 'resolved_retry']]),
    $failures
);

migrationTestAssert(
    'integration-test preflight accepts only the dedicated loopback test schema and account',
    !migrationTestThrows(function () {
        SchemaMigrationTools::validateIntegrationTestConfiguration([
            'DB_HOST' => '127.0.0.1', 'DB_NAME' => 'gatherly_integration_test',
            'DB_USER' => 'gatherly_integration_test_app', 'DB_PASS' => 'synthetic',
            'DB_PORT' => 3306, 'APP_ENV' => 'local',
        ], ['mysql']);
    }),
    $failures
);
migrationTestAssert(
    'integration-test preflight rejects the active local database',
    migrationTestThrows(function () {
        SchemaMigrationTools::validateIntegrationTestConfiguration([
            'DB_HOST' => '127.0.0.1', 'DB_NAME' => 'gatherly_local',
            'DB_USER' => 'gatherly_integration_test_app', 'DB_PASS' => 'synthetic',
            'DB_PORT' => 3306, 'APP_ENV' => 'local',
        ], ['mysql']);
    }),
    $failures
);
$validConfiguration = [
    'DB_HOST' => '127.0.0.1',
    'DB_NAME' => 'gatherly_local',
    'DB_USER' => 'gatherly_local_app',
    'DB_PASS' => '',
];
SchemaMigrationTools::validateConfiguration($validConfiguration, ['mysql'], true);
migrationTestAssert(
    'missing database configuration fails preflight',
    migrationTestThrows(function () {
        SchemaMigrationTools::validateConfiguration([], ['mysql']);
    }),
    $failures
);
migrationTestAssert(
    'missing PDO MySQL fails preflight',
    migrationTestThrows(function () use ($validConfiguration) {
        SchemaMigrationTools::validateConfiguration($validConfiguration, ['sqlite']);
    }),
    $failures
);
migrationTestAssert(
    'local-only preflight rejects remote database targets',
    migrationTestThrows(function () use ($validConfiguration) {
        $configuration = $validConfiguration;
        $configuration['DB_HOST'] = 'db.example.invalid';
        SchemaMigrationTools::validateConfiguration($configuration, ['mysql'], true);
    }),
    $failures
);

$enumExpected = SchemaMigrationTools::schemaExpectations(
    "ALTER TABLE subscription_plans ADD COLUMN category ENUM('individual', 'network') NULL DEFAULT NULL"
);
$enumActual = [
    'tables' => [
        'subscription_plans' => [
            'columns' => [
                'category' => [
                    'type' => "enum('individual','network')",
                    'nullable' => true,
                    'auto_increment' => false,
                    'default' => null,
                    'on_update' => false,
                ],
            ],
            'indexes' => [],
            'constraints' => [],
        ],
    ],
];
migrationTestAssert(
    'schema postcondition correctly parses and verifies ENUM definitions',
    SchemaMigrationTools::compareSchemaExpectations($enumExpected, $enumActual) === [],
    $failures
);
$enumFamilyExpected = SchemaMigrationTools::schemaExpectations(
    'ALTER TABLE subscription_plans ADD COLUMN category ENUM NULL DEFAULT NULL'
);
$enumFamilyActual = [
    'tables' => [
        'subscription_plans' => [
            'columns' => [
                'category' => [
                    'type' => "enum('individual','network')",
                    'nullable' => true,
                    'auto_increment' => false,
                    'default' => null,
                    'on_update' => false,
                ],
            ],
            'indexes' => [],
            'constraints' => [],
        ],
    ],
];
migrationTestAssert(
    'schema postcondition accepts an ENUM family when SQL uses dynamic DDL',
    SchemaMigrationTools::compareSchemaExpectations($enumFamilyExpected, $enumFamilyActual) === [],
    $failures
);
$syntheticSql = "CREATE TABLE `sample` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `payload` JSON NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_sample_payload` (`payload`)
) ENGINE=InnoDB;";
$expected = SchemaMigrationTools::schemaExpectations($syntheticSql);
$actual = [
    'tables' => [
        'sample' => [
            'columns' => [
                'id' => ['type' => 'int(11)', 'nullable' => false, 'auto_increment' => true, 'default' => null, 'on_update' => false],
                'payload' => ['type' => 'longtext', 'nullable' => true, 'auto_increment' => false, 'default' => null, 'on_update' => false],
            ],
            'indexes' => [
                'primary' => ['columns' => ['id'], 'unique' => true],
                'uniq_sample_payload' => ['columns' => ['payload'], 'unique' => true],
            ],
            'constraints' => [],
        ],
    ],
];
migrationTestAssert(
    'schema postcondition accepts MariaDB JSON storage and matching keys',
    SchemaMigrationTools::compareSchemaExpectations($expected, $actual) === [],
    $failures
);
$wrongIndex = $actual;
$wrongIndex['tables']['sample']['indexes']['uniq_sample_payload']['columns'] = ['id'];
migrationTestAssert(
    'schema postcondition detects an index with the wrong column definition',
    in_array(
        'sample index uniq_sample_payload definition',
        SchemaMigrationTools::compareSchemaExpectations($expected, $wrongIndex),
        true
    ),
    $failures
);
unset($actual['tables']['sample']['indexes']['uniq_sample_payload']);
migrationTestAssert(
    'schema postcondition detects missing indexes',
    in_array('sample index uniq_sample_payload', SchemaMigrationTools::compareSchemaExpectations($expected, $actual), true),
    $failures
);
$foreignKeyExpected = SchemaMigrationTools::schemaExpectations(
    'CREATE TABLE `child` (`parent_id` INT NOT NULL, KEY `idx_child_parent` (`parent_id`), CONSTRAINT `fk_child_parent` FOREIGN KEY (`parent_id`) REFERENCES `parent` (`id`) ON DELETE CASCADE ON UPDATE RESTRICT)'
);
$foreignKeyActual = [
    'tables' => [
        'child' => [
            'columns' => [
                'parent_id' => [
                    'type' => 'int(11)',
                    'nullable' => false,
                    'auto_increment' => false,
                    'default' => null,
                    'on_update' => false,
                ],
            ],
            'indexes' => ['idx_child_parent' => ['columns' => ['parent_id'], 'unique' => false]],
            'constraints' => [
                'fk_child_parent' => [
                    'columns' => ['parent_id'],
                    'referenced_table' => 'parent',
                    'referenced_columns' => ['id'],
                    'delete_rule' => 'CASCADE',
                    'update_rule' => 'RESTRICT',
                ],
            ],
        ],
    ],
];
migrationTestAssert(
    'schema postcondition parses foreign-key target and delete/update rules',
    SchemaMigrationTools::compareSchemaExpectations($foreignKeyExpected, $foreignKeyActual) === [],
    $failures
);

foreach ($files as $file) {
    $sql = file_get_contents($file);
    migrationTestAssert(
        basename($file) . ' has parseable SQL and schema expectations',
        $sql !== false &&
            SchemaMigrationTools::splitSqlStatements($sql) !== [] &&
            is_array(SchemaMigrationTools::schemaExpectations($sql)),
        $failures
    );
}

$rbacMigrationSql = file_get_contents($migrationDirectory . '/027_tenant_dynamic_role_assignments.sql');
$rbacMigration = SchemaMigrationTools::schemaExpectations($rbacMigrationSql);
migrationTestAssert(
    '027 creates tenant roles, permission links, assignments and role audit history',
    isset($rbacMigration['tables']['tenant_roles']) &&
        isset($rbacMigration['tables']['permissions']) &&
        isset($rbacMigration['tables']['tenant_role_permissions']) &&
        isset($rbacMigration['tables']['user_role_assignments']) &&
        isset($rbacMigration['tables']['tenant_role_audit_logs']),
    $failures
);
migrationTestAssert(
    '027 enforces tenant ownership for role assignments and permission links',
    isset($rbacMigration['tables']['tenant_roles']['constraints']['fk_tenant_roles_tenant']) &&
        isset($rbacMigration['tables']['tenant_role_permissions']['constraints']['fk_tenant_role_permissions_role']) &&
        isset($rbacMigration['tables']['user_role_assignments']['constraints']['fk_user_role_assignments_user']) &&
        isset($rbacMigration['tables']['user_role_assignments']['constraints']['fk_user_role_assignments_role']),
    $failures
);
migrationTestAssert(
    '027 converts legacy role enums to extensible tenant role keys',
    isset($rbacMigration['tables']['users']['columns']['role']) &&
        $rbacMigration['tables']['users']['columns']['role']['type'] === 'VARCHAR(64)' &&
        isset($rbacMigration['tables']['user_roles']['columns']['role']) &&
        $rbacMigration['tables']['user_roles']['columns']['role']['type'] === 'VARCHAR(64)' &&
        isset($rbacMigration['tables']['invitations']['columns']['role']) &&
        $rbacMigration['tables']['invitations']['columns']['role']['type'] === 'VARCHAR(64)',
    $failures
);
migrationTestAssert(
    '027 persists the active role assignment on tenant sessions and invitations',
    isset($rbacMigration['tables']['sessions']['columns']['active_role_assignment_id']) &&
        isset($rbacMigration['tables']['sessions']['constraints']['fk_sessions_active_role_assignment']) &&
        isset($rbacMigration['tables']['invitations']['columns']['role_id']) &&
        isset($rbacMigration['tables']['invitations']['constraints']['fk_invitations_tenant_role']),
    $failures
);
migrationTestAssert(
    '027 keeps roles.manage non-delegable and excludes platform permissions',
    strpos($rbacMigrationSql, "('roles.manage', 'roles', 'manage'") !== false &&
        strpos($rbacMigrationSql, "('roles.manage', 'roles', 'manage', 'Create roles and assign permissions and users', 1, 0)") !== false &&
        strpos($rbacMigrationSql, "p.permission_key <> 'tenants.create_fellowship'") !== false &&
        strpos($rbacMigrationSql, "'entitlements.enterprise.manage'") === false,
    $failures
);
migrationTestAssert(
    'all migration table and foreign-key dependencies are ordered',
    !migrationTestThrows(function () use ($files) {
        SchemaMigrationTools::assertMigrationDependencies($files, []);
    }),
    $failures
);

$legacyMigration = file_get_contents($migrationDirectory . '/008a_required_application_schema.sql');
$expectedLegacyTables = [
    'announcements', 'approval_logs', 'attendance', 'branding',
    'budget_requests', 'budget_request_items', 'chats', 'messages',
];
$legacyExpectations = SchemaMigrationTools::schemaExpectations($legacyMigration);
migrationTestAssert(
    '008a creates every active legacy table used by current SQL',
    array_diff($expectedLegacyTables, array_keys($legacyExpectations['tables'])) === [],
    $failures
);
migrationTestAssert(
    '008a adds branch ownership required by event queries',
    isset($legacyExpectations['tables']['events']['columns']['branch_id']) &&
        isset($legacyExpectations['tables']['events']['indexes']['idx_events_tenant_branch']) &&
        isset($legacyExpectations['tables']['events']['constraints']['fk_events_branch']),
    $failures
);
migrationTestAssert(
    '008a corrects notification field lengths without changing its current default',
    isset($legacyExpectations['tables']['notifications']['columns']['title']) &&
        $legacyExpectations['tables']['notifications']['columns']['title']['type'] === 'VARCHAR(255)' &&
        isset($legacyExpectations['tables']['notifications']['columns']['type']) &&
        $legacyExpectations['tables']['notifications']['columns']['type']['type'] === 'VARCHAR(100)',
    $failures
);
$migration014 = SchemaMigrationTools::schemaExpectations(
    file_get_contents($migrationDirectory . '/014_revised_subscription_plans_and_usage_billing.sql')
);
$migration020 = SchemaMigrationTools::schemaExpectations(
    file_get_contents($migrationDirectory . '/020_bachs_subscription_gateway.sql')
);
migrationTestAssert(
    'dynamic 014 DDL is included in post-migration checks',
    isset($migration014['tables']['subscription_plans']['columns']['category']) &&
        isset($migration014['tables']['subscription_plans']['columns']['additional_branch_limit']) &&
        $migration014['tables']['subscription_plans']['columns']['category']['nullable'] &&
        $migration014['tables']['subscription_plans']['columns']['additional_branch_limit']['nullable'],
    $failures
);
migrationTestAssert(
    '020 conditional indexes are parsed by their actual names',
    isset($migration020['tables']['payment_transactions']['indexes']['idx_payments_gateway_ref']) &&
        isset($migration020['tables']['payment_transactions']['indexes']['idx_payments_gateway_session']) &&
        isset($migration020['tables']['webhook_events']['indexes']['idx_webhook_events_gateway_type']) &&
        $migration020['tables']['organization_subscriptions']['columns']['gateway']['nullable'],
    $failures
);

$billingReflection = new ReflectionClass(BillingService::class);
$billing = $billingReflection->newInstanceWithoutConstructor();
$fallbackMethod = $billingReflection->getMethod('getHardcodedFallbackPlans');
$fallbackMethod->setAccessible(true);
$fallbackPlans = $fallbackMethod->invoke($billing);
$growthPlan = null;
foreach ($fallbackPlans as $plan) {
    if ($plan['plan_key'] === 'growth') {
        $growthPlan = $plan;
        break;
    }
}
migrationTestAssert(
    'Growth fallback is unlimited and its feature description agrees',
    $growthPlan !== null &&
        $growthPlan['member_limit'] === null &&
        strpos($growthPlan['description'], 'Unlimited members') !== false &&
        count(array_filter($growthPlan['features'], function ($feature) {
            return stripos($feature, 'unlimited members') !== false;
        })) === 1,
    $failures
);

$formattedPlan = $billingReflection->getMethod('formatPlan');
$formattedPlan->setAccessible(true);
$formattedGrowth = $formattedPlan->invoke($billing, (object) [
    'plan_key' => 'growth',
    'member_limit' => null,
    'features' => '[]',
]);
migrationTestAssert('database-backed nullable Growth limit remains null in API output', $formattedGrowth['member_limit'] === null, $failures);

$entitlementReflection = new ReflectionClass(EntitlementService::class);
$entitlement = $entitlementReflection->newInstanceWithoutConstructor();
$memberLimitMethod = $entitlementReflection->getMethod('resolveMemberLimit');
$memberLimitMethod->setAccessible(true);
migrationTestAssert(
    'unlimited member plan remains unlimited despite custom limit',
    $memberLimitMethod->invoke($entitlement, null, 250) === null,
    $failures
);
migrationTestAssert(
    'finite custom member allowance only raises the standard allowance',
    $memberLimitMethod->invoke($entitlement, 100, 250) === 250,
    $failures
);
$entitlementSource = file_get_contents(dirname(__DIR__) . '/app/services/EntitlementService.php');
$billingServiceSource = file_get_contents(dirname(__DIR__) . '/app/services/BillingService.php');
migrationTestAssert(
    'unlimited Growth email and member entitlements stay unlimited',
    strpos($entitlementSource, "'email_automated_limit' => \$emailAutomatedLimit") !== false &&
        strpos($entitlementSource, '$limit !== null && $current >= $limit') !== false &&
        strpos($billingServiceSource, "array_key_exists('email_automated_limit', \$plan)") !== false,
    $failures
);

$userModelSource = file_get_contents(dirname(__DIR__) . '/app/models/User.php');
$membersControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Members.php');
$runnerSource = file_get_contents(__DIR__ . '/run_schema_migrations.php');
$migration022 = SchemaMigrationTools::schemaExpectations(
    file_get_contents($migrationDirectory . '/022_tenant_scoped_member_contact_uniqueness.sql')
);
migrationTestAssert(
    'branch overview scopes legacy attendance through its tenant-owned event',
    strpos($userModelSource, 'INNER JOIN events e ON e.event_id = a.event_id AND e.tenant_id = a.tenant_id') !== false &&
        strpos($userModelSource, 'e.branch_id = :bid') !== false,
    $failures
);
migrationTestAssert(
    'member email and phone uniqueness are scoped by tenant',
    isset($migration022['tables']['members']['indexes']['uniq_members_tenant_email']) &&
        $migration022['tables']['members']['indexes']['uniq_members_tenant_email']['columns'] === ['tenant_id', 'email'] &&
        isset($migration022['tables']['members']['indexes']['uniq_members_tenant_phone']) &&
        $migration022['tables']['members']['indexes']['uniq_members_tenant_phone']['columns'] === ['tenant_id', 'phone'],
    $failures
);
migrationTestAssert(
    'member creation checks authentication email only within the current tenant',
    strpos($membersControllerSource, 'findUserByEmail($data[\'email\'], $userData->tenant_id)') !== false,
    $failures
);
migrationTestAssert(
    'cross-tenant contact matching returns only a boolean and does not block creation',
    strpos($userModelSource, 'hasMemberContactInOtherTenant') !== false &&
        strpos($userModelSource, 'tenant_id <> :tenant_id') !== false &&
        strpos($membersControllerSource, '$crossTenantContactMatch = $this->userModel->hasMemberContactInOtherTenant') !== false &&
        strpos($membersControllerSource, "'cross_tenant_contact_match' => \$crossTenantContactMatch") !== false,
    $failures
);
migrationTestAssert(
    'same-tenant email and phone duplicates are checked on create and update',
    strpos($membersControllerSource, 'hasMemberContactConflict(') !== false &&
        substr_count($membersControllerSource, 'hasMemberContactConflict(') >= 2,
    $failures
);
migrationTestAssert(
    'migration runner checks duplicate contacts before recording a dirty run',
    strpos($runnerSource, 'function assertMemberContactUniquenessPreconditions') !== false &&
        strpos($runnerSource, "if (\$name === '022_tenant_scoped_member_contact_uniqueness.sql')") !== false &&
        strpos($runnerSource, 'assertMemberContactUniquenessPreconditions($pdo);') !== false,
    $failures
);

if ($failures !== []) {
    fwrite(STDERR, 'Schema migration tests failed:' . PHP_EOL . '- ' . implode(PHP_EOL . '- ', $failures) . PHP_EOL);
    exit(1);
}

echo 'Schema migration tests passed; no database connection or migration was executed.' . PHP_EOL;
