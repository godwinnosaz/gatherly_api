<?php

require_once __DIR__ . '/schema_migrations_lib.php';

function migrationOptions(array $arguments): array
{
    $options = [
        'help' => false,
        'local_only' => false,
        'integration_test' => false,
        'resolve_dirty' => null,
        'resolution' => null,
        'confirmation' => null,
        'note' => null,
    ];

    foreach ($arguments as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
        } elseif ($argument === '--local-only') {
            $options['local_only'] = true;
        } elseif ($argument === '--integration-test') {
            $options['integration_test'] = true;
        } elseif (strpos($argument, '--resolve-dirty=') === 0) {
            $options['resolve_dirty'] = substr($argument, strlen('--resolve-dirty='));
        } elseif (strpos($argument, '--resolution=') === 0) {
            $options['resolution'] = substr($argument, strlen('--resolution='));
        } elseif (strpos($argument, '--confirm=') === 0) {
            $options['confirmation'] = substr($argument, strlen('--confirm='));
        } elseif (strpos($argument, '--note=') === 0) {
            $options['note'] = substr($argument, strlen('--note='));
        } else {
            throw new InvalidArgumentException('Unknown option: ' . $argument);
        }
    }

    if ($options['resolve_dirty'] !== null) {
        if (!in_array($options['resolution'], ['applied', 'retry'], true)) {
            throw new InvalidArgumentException('--resolve-dirty requires --resolution=applied or --resolution=retry.');
        }
        if (trim((string) $options['note']) === '') {
            throw new InvalidArgumentException('--resolve-dirty requires a non-empty --note.');
        }
        $requiredConfirmation = $options['resolution'] === 'applied'
            ? 'I_VERIFIED_ALL_MIGRATION_EFFECTS'
            : 'I_RESTORED_PRE_MIGRATION_STATE';
        if ($options['confirmation'] !== $requiredConfirmation) {
            throw new InvalidArgumentException(
                'Dirty migration resolution requires --confirm=' . $requiredConfirmation
            );
        }
    } elseif ($options['resolution'] !== null || $options['confirmation'] !== null || $options['note'] !== null) {
        throw new InvalidArgumentException('--resolution, --confirm, and --note are only valid with --resolve-dirty.');
    }

    return $options;
}

function migrationUsage(): string
{
    return "Usage:\n" .
        "  php scripts/run_schema_migrations.php [--local-only]\n" .
        "  php scripts/run_schema_migrations.php --integration-test\n" .
        "  php scripts/run_schema_migrations.php --resolve-dirty=<migration.sql> --resolution=applied --confirm=I_VERIFIED_ALL_MIGRATION_EFFECTS --note=\"operator verification\" [--local-only]\n" .
        "  php scripts/run_schema_migrations.php --resolve-dirty=<migration.sql> --resolution=retry --confirm=I_RESTORED_PRE_MIGRATION_STATE --note=\"operator recovery\" [--local-only]\n\n" .
        "Normal execution never retries a dirty migration. MariaDB DDL may implicitly commit; recovery is always operator-led.\n";
}

function migrationConfiguration(): array
{
    $configuration = [];
    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_PORT'] as $name) {
        if (defined($name)) {
            $configuration[$name] = constant($name);
        }
    }
    return $configuration;
}

function connectForMigrations(array $configuration): PDO
{
    $port = isset($configuration['DB_PORT']) && (string) $configuration['DB_PORT'] !== ''
        ? ';port=' . (int) $configuration['DB_PORT']
        : '';
    $dsn = 'mysql:host=' . $configuration['DB_HOST'] . $port .
        ';dbname=' . $configuration['DB_NAME'] . ';charset=utf8mb4';

    try {
        return new PDO($dsn, $configuration['DB_USER'], $configuration['DB_PASS'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (Throwable $exception) {
        throw new RuntimeException(
            'Database connection failed for configured database "' . $configuration['DB_NAME'] .
            '" on host "' . $configuration['DB_HOST'] . '": ' . $exception->getMessage(),
            0,
            $exception
        );
    }
}

function migrationTrackingSchemas(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `migration` VARCHAR(255) NOT NULL,
            `checksum` CHAR(64) NOT NULL,
            `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_schema_migrations_migration` (`migration`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE IF NOT EXISTS `schema_migration_runs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `migration` VARCHAR(255) NOT NULL,
            `checksum` CHAR(64) NOT NULL,
            `state` VARCHAR(24) NOT NULL,
            `started_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `completed_at` TIMESTAMP NULL DEFAULT NULL,
            `error_message` TEXT NULL,
            `recovery_note` TEXT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_schema_migration_runs_state` (`state`),
            KEY `idx_schema_migration_runs_migration` (`migration`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
    ];
}

function ensureMigrationTracking(PDO $pdo): void
{
    foreach (migrationTrackingSchemas() as $schemaSql) {
        $pdo->exec($schemaSql);
        SchemaMigrationTools::verifySchema($pdo, $schemaSql);
    }
}

function databaseTableNames(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT TABLE_NAME FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\''
    )->fetchAll(PDO::FETCH_COLUMN);

    return array_map('strtolower', $rows);
}

function migrationRunRows(PDO $pdo, ?string $migration = null, bool $dirtyOnly = false): array
{
    $sql = 'SELECT id, migration, checksum, state, started_at, completed_at, error_message, recovery_note
            FROM schema_migration_runs';
    $where = [];
    $parameters = [];
    if ($migration !== null) {
        $where[] = 'migration = :migration';
        $parameters[':migration'] = $migration;
    }
    if ($dirtyOnly) {
        $where[] = "state IN ('running', 'failed')";
    }
    if ($where !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY id';

    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function assertMigrationHistory(PDO $pdo, array $migrationFiles, array $migrationMap): void
{
    $applied = $pdo->query('SELECT migration, checksum FROM schema_migrations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    SchemaMigrationTools::assertAppliedMigrationOrder(
        array_column($applied, 'migration'),
        $migrationFiles
    );
    $known = [];
    foreach ($migrationFiles as $file) {
        $known[basename($file)] = true;
    }

    foreach ($applied as $row) {
        $name = $row['migration'];
        if (!isset($known[$name])) {
            throw new RuntimeException(
                'Applied migration is missing from the migration directory: ' . $name .
                '. Restore the exact file before continuing.'
            );
        }
        if (!SchemaMigrationTools::checksumMatches($row['checksum'], $migrationMap[$name]['checksum'])) {
            throw new RuntimeException(
                'Checksum mismatch for applied migration ' . $name .
                '. Do not edit or rerun it; investigate the database and restore the recorded source.'
            );
        }
    }
}

function dirtyRunMessage(array $runs): string
{
    $details = [];
    foreach ($runs as $run) {
        $details[] = $run['migration'] . ' (' . $run['state'] . ', run ' . $run['id'] . ')';
    }

    return 'Unresolved migration run(s): ' . implode(', ', $details) .
        '. Inspect the database and schema_migration_runs, then use the documented operator recovery flow.';
}

function resolveDirtyMigration(PDO $pdo, array $options, array $migrationMap): void
{
    $name = basename((string) $options['resolve_dirty']);
    if (!isset($migrationMap[$name])) {
        throw new RuntimeException('Unknown migration for dirty-state resolution: ' . $name);
    }

    $runs = migrationRunRows($pdo, $name, true);
    if (count($runs) !== 1) {
        throw new RuntimeException('Expected exactly one unresolved run for ' . $name . '; found ' . count($runs) . '.');
    }
    $run = $runs[0];
    if (!SchemaMigrationTools::checksumMatches($run['checksum'], $migrationMap[$name]['checksum'])) {
        throw new RuntimeException(
            'The migration file checksum changed after the failed run. Restore the exact file before recovery.'
        );
    }

    $appliedQuery = $pdo->prepare('SELECT checksum FROM schema_migrations WHERE migration = :migration LIMIT 1');
    $appliedQuery->execute([':migration' => $name]);
    $appliedChecksum = $appliedQuery->fetchColumn();

    if ($options['resolution'] === 'applied') {
        SchemaMigrationTools::verifySchema($pdo, $migrationMap[$name]['sql']);
        if ($appliedChecksum !== false && !SchemaMigrationTools::checksumMatches(
            (string) $appliedChecksum,
            $migrationMap[$name]['checksum']
        )) {
            throw new RuntimeException('The migration ledger contains a different checksum for ' . $name . '.');
        }
        if ($appliedChecksum === false) {
            $insert = $pdo->prepare('INSERT INTO schema_migrations (migration, checksum) VALUES (:migration, :checksum)');
            $insert->execute([':migration' => $name, ':checksum' => $migrationMap[$name]['checksum']]);
        }
        $state = 'resolved_applied';
    } else {
        if ($appliedChecksum !== false) {
            throw new RuntimeException('Cannot authorize a retry while ' . $name . ' is recorded as applied.');
        }
        SchemaMigrationTools::assertExpectedSchemaAbsent($pdo, $migrationMap[$name]['sql']);
        $state = 'resolved_retry';
    }

    $update = $pdo->prepare(
        'UPDATE schema_migration_runs
         SET state = :state, completed_at = CURRENT_TIMESTAMP, recovery_note = :note
         WHERE id = :id'
    );
    $update->execute([
        ':state' => $state,
        ':note' => trim((string) $options['note']),
        ':id' => $run['id'],
    ]);

    echo 'Resolved ' . $name . ' as ' . $state . '. No migration SQL was executed by this recovery command.' . PHP_EOL;
}

function assertMemberContactUniquenessPreconditions(PDO $pdo): void
{
    $checks = [
        'email' => "SELECT COUNT(*) FROM (SELECT tenant_id, email FROM members WHERE email IS NOT NULL GROUP BY tenant_id, email HAVING COUNT(*) > 1) duplicate_emails",
        'phone' => "SELECT COUNT(*) FROM (SELECT tenant_id, phone FROM members WHERE phone IS NOT NULL GROUP BY tenant_id, phone HAVING COUNT(*) > 1) duplicate_phones",
    ];

    $duplicates = [];
    foreach ($checks as $field => $sql) {
        if ((int) $pdo->query($sql)->fetchColumn() > 0) {
            $duplicates[] = $field;
        }
    }

    if ($duplicates !== []) {
        throw new RuntimeException(
            'Migration 022 cannot add tenant-scoped member contact uniqueness because duplicate ' .
            implode(' and ', $duplicates) .
            ' values exist within at least one tenant. Resolve duplicates within each tenant first; ' .
            'cross-tenant reuse is allowed. No migration run was marked dirty.'
        );
    }
}

function runMigrations(PDO $pdo, array $migrationFiles, array $migrationMap): void
{
    $dirtyRuns = migrationRunRows($pdo, null, true);
    if (SchemaMigrationTools::hasDirtyRuns($dirtyRuns)) {
        throw new RuntimeException(dirtyRunMessage($dirtyRuns));
    }

    assertMigrationHistory($pdo, $migrationFiles, $migrationMap);
    SchemaMigrationTools::assertMigrationDependencies($migrationFiles, databaseTableNames($pdo));

    foreach ($migrationFiles as $file) {
        $name = basename($file);
        $checksum = $migrationMap[$name]['checksum'];
        $existing = $pdo->prepare('SELECT checksum FROM schema_migrations WHERE migration = :migration LIMIT 1');
        $existing->execute([':migration' => $name]);
        $appliedChecksum = $existing->fetchColumn();
        if ($appliedChecksum !== false) {
            if (!SchemaMigrationTools::checksumMatches((string) $appliedChecksum, $checksum)) {
                throw new RuntimeException('Checksum mismatch for applied migration ' . $name . '.');
            }
            echo 'Already applied and checksum verified: ' . $name . PHP_EOL;
            continue;
        }

        if ($name === '022_tenant_scoped_member_contact_uniqueness.sql') {
            assertMemberContactUniquenessPreconditions($pdo);
        }

        $start = $pdo->prepare(
            "INSERT INTO schema_migration_runs (migration, checksum, state) VALUES (:migration, :checksum, 'running')"
        );
        $start->execute([':migration' => $name, ':checksum' => $checksum]);
        $runId = (int) $pdo->lastInsertId();

        try {
            foreach ($migrationMap[$name]['statements'] as $statement) {
                $pdo->exec($statement);
            }

            SchemaMigrationTools::verifySchema($pdo, $migrationMap[$name]['sql']);

            $record = $pdo->prepare('INSERT INTO schema_migrations (migration, checksum) VALUES (:migration, :checksum)');
            $record->execute([':migration' => $name, ':checksum' => $checksum]);

            $complete = $pdo->prepare(
                "UPDATE schema_migration_runs SET state = 'applied', completed_at = CURRENT_TIMESTAMP WHERE id = :id"
            );
            $complete->execute([':id' => $runId]);
        } catch (Throwable $exception) {
            $message = substr($exception->getMessage(), 0, 4000);
            try {
                $failed = $pdo->prepare(
                    "UPDATE schema_migration_runs
                     SET state = 'failed', completed_at = CURRENT_TIMESTAMP, error_message = :error
                     WHERE id = :id"
                );
                $failed->execute([':error' => $message, ':id' => $runId]);
            } catch (Throwable $stateException) {
                $message .= ' The failure state could not be updated; the durable running marker remains. ' .
                    $stateException->getMessage();
            }

            throw new RuntimeException(
                'Migration ' . $name . ' failed and is marked dirty. SQL may have partially committed; ' .
                'the runner will not retry it automatically. Database error: ' . $message,
                0,
                $exception
            );
        }

        echo 'Applied and verified: ' . $name . PHP_EOL;
    }

    echo 'Migration run complete.' . PHP_EOL;
}

$options = [];
$pdo = null;
$lockName = null;
$lockAcquired = false;
$exitCode = 0;

try {
    $options = migrationOptions(array_slice($argv, 1));
    if ($options['help']) {
        echo migrationUsage();
    } else {
        $rootDir = dirname(__DIR__);
        $migrationsDir = $rootDir . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
        $migrationFiles = SchemaMigrationTools::migrationFiles($migrationsDir);
        $migrationMap = [];

        foreach ($migrationFiles as $file) {
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException('Unable to read migration file: ' . $file);
            }
            $statements = SchemaMigrationTools::splitSqlStatements($sql);
            SchemaMigrationTools::schemaExpectations($sql);
            $migrationMap[basename($file)] = [
                'sql' => $sql,
                'statements' => $statements,
                'checksum' => hash('sha256', $sql),
            ];
        }

        if ($options['integration_test']) {
            if ($options['local_only']) {
                throw new RuntimeException('Choose one migration target mode; do not combine --local-only and --integration-test.');
            }
            $testConfigPath = $rootDir . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'integration_test.local.php';
            if (!is_file($testConfigPath)) {
                throw new RuntimeException('Dedicated integration-test configuration is missing.');
            }
            $configuration = require $testConfigPath;
            if (!is_array($configuration)) {
                throw new RuntimeException('Integration-test configuration must return an array.');
            }
            SchemaMigrationTools::validateIntegrationTestConfiguration($configuration, PDO::getAvailableDrivers());
        } else {        require_once $rootDir . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php';
        $configuration = migrationConfiguration();
        SchemaMigrationTools::validateConfiguration($configuration, PDO::getAvailableDrivers(), $options['local_only']);
        }
        $pdo = connectForMigrations($configuration);

        $databaseName = $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($databaseName !== $configuration['DB_NAME']) {
            throw new RuntimeException('Connected database identity does not match configured DB_NAME.');
        }

        $lockName = 'gatherly_mig_' . substr(hash('sha256', (string) $databaseName), 0, 20);
        $lock = $pdo->prepare('SELECT GET_LOCK(:lock_name, 0)');
        $lock->execute([':lock_name' => $lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Another migration process holds the database migration lock.');
        }
        $lockAcquired = true;

        ensureMigrationTracking($pdo);
        if ($options['resolve_dirty'] !== null) {
            resolveDirtyMigration($pdo, $options, $migrationMap);
        } else {
            runMigrations($pdo, $migrationFiles, $migrationMap);
        }
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'Migration runner error: ' . $exception->getMessage() . PHP_EOL);
    $exitCode = 1;
} finally {
    if ($lockAcquired && $pdo instanceof PDO && $lockName !== null) {
        try {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute([':lock_name' => $lockName]);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Warning: unable to release migration lock cleanly: ' . $exception->getMessage() . PHP_EOL);
        }
    }
}

exit($exitCode);
