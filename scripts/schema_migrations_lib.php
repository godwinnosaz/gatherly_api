<?php

final class SchemaMigrationTools
{
    public static function migrationFiles(string $directory): array
    {
        if (!is_dir($directory)) {
            throw new RuntimeException('Migration directory does not exist: ' . $directory);
        }

        $files = glob($directory . DIRECTORY_SEPARATOR . '*.sql');
        if ($files === false || $files === []) {
            throw new RuntimeException('No migration files found in ' . $directory);
        }

        sort($files, SORT_STRING);
        $previousOrder = null;
        $seenNames = [];

        foreach ($files as $file) {
            $name = basename($file);
            if (!preg_match('/^(\d{3})([a-z]?)_[a-z0-9_]+\.sql$/i', $name, $matches)) {
                throw new RuntimeException('Invalid migration filename: ' . $name);
            }
            if (isset($seenNames[$name])) {
                throw new RuntimeException('Duplicate migration filename: ' . $name);
            }
            $seenNames[$name] = true;

            $order = [(int) $matches[1], strtolower($matches[2])];
            if ($previousOrder !== null && (
                $previousOrder[0] > $order[0] ||
                ($previousOrder[0] === $order[0] && strcmp($previousOrder[1], $order[1]) > 0)
            )) {
                throw new RuntimeException('Migration filenames are not in execution order at ' . $name);
            }
            $previousOrder = $order;
        }

        return $files;
    }

    public static function validateConfiguration(array $configuration, array $drivers, bool $localOnly = false): void
    {
        foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $name) {
            if (!array_key_exists($name, $configuration) || ($name !== 'DB_PASS' && trim((string) $configuration[$name]) === '')) {
                throw new RuntimeException('Required database configuration is missing: ' . $name);
            }
        }

        if (!in_array('mysql', $drivers, true)) {
            throw new RuntimeException('PDO MySQL is required. Available drivers: ' . implode(', ', $drivers));
        }

        if ($localOnly) {
            $host = strtolower(trim((string) $configuration['DB_HOST'], '[]'));
            if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true) || $configuration['DB_NAME'] !== 'gatherly_local') {
                throw new RuntimeException('--local-only requires DB_HOST to be loopback and DB_NAME to be gatherly_local.');
            }
        }
    }

    public static function validateIntegrationTestConfiguration(array $configuration, array $drivers): void
    {
        self::validateConfiguration($configuration, $drivers, false);
        $host = strtolower(trim((string) $configuration['DB_HOST'], '[]'));
        if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true) ||
            $configuration['DB_NAME'] !== 'gatherly_integration_test' ||
            $configuration['DB_USER'] !== 'gatherly_integration_test_app' ||
            (int) ($configuration['DB_PORT'] ?? 3306) !== 3306 ||
            ($configuration['APP_ENV'] ?? null) !== 'local') {
            throw new RuntimeException('--integration-test requires the exact loopback Gatherly disposable test schema and dedicated test account.');
        }
    }

    public static function checksumMatches(string $storedChecksum, string $currentChecksum): bool
    {
        return hash_equals($storedChecksum, $currentChecksum);
    }

    public static function hasDirtyRuns(array $runs): bool
    {
        foreach ($runs as $run) {
            if (in_array($run['state'] ?? null, ['running', 'failed'], true)) {
                return true;
            }
        }

        return false;
    }

    public static function assertAppliedMigrationOrder(array $appliedNames, array $migrationFiles): void
    {
        $expectedNames = array_map('basename', $migrationFiles);
        foreach ($appliedNames as $index => $name) {
            if (!isset($expectedNames[$index]) || $expectedNames[$index] !== $name) {
                throw new RuntimeException(
                    'Applied migration history is not a valid execution-order prefix at ' . $name .
                    '. Inspect the ledger and schema before continuing.'
                );
            }
        }
    }

    public static function splitSqlStatements(string $sql): array
    {
        // SQL files saved by Windows editors may include a UTF-8 BOM. Remove
        // it before comment/statement parsing so MySQL never receives it.
        if (strncmp($sql, "\xEF\xBB\xBF", 3) === 0) {
            $sql = substr($sql, 3);
        }

        $statements = [];
        $buffer = '';
        $state = 'normal';
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';

            if ($state === 'line_comment') {
                $buffer .= $char;
                if ($char === "\n") {
                    $state = 'normal';
                }
                continue;
            }

            if ($state === 'block_comment') {
                $buffer .= $char;
                if ($char === '*' && $next === '/') {
                    $buffer .= $next;
                    $i++;
                    $state = 'normal';
                }
                continue;
            }

            if ($state === 'single' || $state === 'double' || $state === 'backtick') {
                $buffer .= $char;
                if ($char === '\\' && $state !== 'backtick' && $next !== '') {
                    $buffer .= $next;
                    $i++;
                    continue;
                }

                $closing = $state === 'single' ? "'" : ($state === 'double' ? '"' : '`');
                if ($char === $closing) {
                    if ($next === $closing) {
                        $buffer .= $next;
                        $i++;
                    } else {
                        $state = 'normal';
                    }
                }
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $state = $char === "'" ? 'single' : ($char === '"' ? 'double' : 'backtick');
                $buffer .= $char;
                continue;
            }

            if ($char === '#' || ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2])))) {
                $state = 'line_comment';
                $buffer .= $char;
                if ($char === '-') {
                    $buffer .= $next;
                    $i++;
                }
                continue;
            }

            if ($char === '/' && $next === '*') {
                $state = 'block_comment';
                $buffer .= '/*';
                $i++;
                continue;
            }

            if ($char === ';') {
                if (trim($buffer) !== '') {
                    $statements[] = trim($buffer);
                }
                $buffer = '';
                continue;
            }

            $buffer .= $char;
        }

        if (in_array($state, ['single', 'double', 'backtick', 'block_comment'], true)) {
            throw new RuntimeException('Migration contains an unterminated quoted value or block comment.');
        }

        if (trim($buffer) !== '') {
            $statements[] = trim($buffer);
        }

        return $statements;
    }

    public static function schemaExpectations(string $sql): array
    {
        $expected = ['tables' => []];
        foreach (self::ddlStatements($sql) as $ddl) {
            if (preg_match('/^CREATE\s+TABLE\b/i', $ddl)) {
                $table = self::tableNameAfter($ddl, '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([a-z0-9_]+)`?/i');
                $open = strpos($ddl, '(');
                if ($table === null || $open === false) {
                    continue;
                }

                $body = self::parenthesizedBody($ddl, $open);
                $expected['tables'][$table] = self::emptyTableExpectation(true) + ($expected['tables'][$table] ?? []);
                $expected['tables'][$table]['created'] = true;
                foreach (self::splitTopLevel($body) as $clause) {
                    self::addClauseExpectation($expected['tables'][$table], $clause);
                }
                continue;
            }

            if (preg_match('/^ALTER\s+TABLE\b/i', $ddl)) {
                $table = self::tableNameAfter($ddl, '/^ALTER\s+TABLE\s+`?([a-z0-9_]+)`?/i');
                if ($table === null || !preg_match('/^ALTER\s+TABLE\s+`?[a-z0-9_]+`?\s+([\s\S]*)$/i', $ddl, $matches)) {
                    continue;
                }

                if (!isset($expected['tables'][$table])) {
                    $expected['tables'][$table] = self::emptyTableExpectation(false);
                }
                foreach (self::splitTopLevel(rtrim(trim($matches[1]), ';')) as $clause) {
                    self::addClauseExpectation($expected['tables'][$table], $clause);
                }
                continue;
            }

            if (preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+`?([a-z0-9_]+)`?\s+ON\s+`?([a-z0-9_]+)`?/i', $ddl, $matches)) {
                $table = strtolower($matches[2]);
                if (!isset($expected['tables'][$table])) {
                    $expected['tables'][$table] = self::emptyTableExpectation(false);
                }
                $expected['tables'][$table]['indexes'][strtolower($matches[1])] = self::parseIndexDefinition(
                    $ddl,
                    stripos($ddl, 'CREATE UNIQUE INDEX') === 0
                );
            }
        }

        ksort($expected['tables']);
        return $expected;
    }

    public static function compareSchemaExpectations(array $expected, array $actual): array
    {
        $missing = [];
        foreach (($expected['tables'] ?? []) as $table => $tableExpected) {
            if (!isset($actual['tables'][$table])) {
                $missing[] = 'table ' . $table;
                continue;
            }

            $tableActual = $actual['tables'][$table];
            foreach (($tableExpected['columns'] ?? []) as $column => $columnExpected) {
                if (!isset($tableActual['columns'][$column])) {
                    $missing[] = $table . '.' . $column;
                    continue;
                }
                if (!self::columnMatches($columnExpected, $tableActual['columns'][$column])) {
                    $missing[] = $table . '.' . $column . ' definition';
                }
            }

            foreach (($tableExpected['indexes'] ?? []) as $index => $_) {
                $indexName = strtolower($index);
                if (!isset($tableActual['indexes'][$indexName])) {
                    $missing[] = $table . ' index ' . $index;
                } elseif ($tableExpected['indexes'][$indexName] !== $tableActual['indexes'][$indexName]) {
                    $missing[] = $table . ' index ' . $index . ' definition';
                }
            }
            foreach (($tableExpected['constraints'] ?? []) as $constraint => $_) {
                $constraintName = strtolower($constraint);
                if (!isset($tableActual['constraints'][$constraintName])) {
                    $missing[] = $table . ' constraint ' . $constraint;
                } elseif ($tableExpected['constraints'][$constraintName] !== $tableActual['constraints'][$constraintName]) {
                    $missing[] = $table . ' constraint ' . $constraint . ' definition';
                }
            }
        }

        return $missing;
    }

    public static function verifySchema(PDO $pdo, string $sql): void
    {
        $expected = self::schemaExpectations($sql);
        if ($expected['tables'] === []) {
            return;
        }

        $actual = self::readActualSchema($pdo, array_keys($expected['tables']));
        $missing = self::compareSchemaExpectations($expected, $actual);
        if ($missing !== []) {
            throw new RuntimeException('Post-migration schema verification failed: ' . implode(', ', $missing));
        }
    }

    public static function assertMigrationDependencies(array $files, array $existingTables): void
    {
        $available = array_fill_keys(array_map('strtolower', $existingTables), true);

        foreach ($files as $file) {
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException('Unable to read migration file: ' . $file);
            }

            foreach (self::ddlOperations($sql) as $operation) {
                if ($operation['type'] === 'create') {
                    foreach ($operation['references'] as $referencedTable) {
                        if ($referencedTable !== $operation['table'] && !isset($available[$referencedTable])) {
                            throw new RuntimeException(
                                basename($file) . ' creates ' . $operation['table'] .
                                ' before referenced table ' . $referencedTable
                            );
                        }
                    }
                    $available[$operation['table']] = true;
                } else {
                    if (!isset($available[$operation['table']])) {
                        throw new RuntimeException(
                            basename($file) . ' alters ' . $operation['table'] . ' before it exists'
                        );
                    }
                    foreach ($operation['references'] as $referencedTable) {
                        if ($referencedTable !== $operation['table'] && !isset($available[$referencedTable])) {
                            throw new RuntimeException(
                                basename($file) . ' references ' . $referencedTable .
                                ' before it exists in an ALTER TABLE statement'
                            );
                        }
                    }
                }
            }
        }
    }

    public static function assertExpectedSchemaAbsent(PDO $pdo, string $sql): void
    {
        $expected = self::schemaExpectations($sql);
        if ($expected['tables'] === []) {
            return;
        }

        $actual = self::readActualSchema($pdo, array_keys($expected['tables']));
        $present = [];
        foreach ($expected['tables'] as $table => $tableExpected) {
            if (!isset($actual['tables'][$table])) {
                continue;
            }
            if (!empty($tableExpected['created'])) {
                $present[] = 'table ' . $table;
                continue;
            }
            foreach (($tableExpected['columns'] ?? []) as $column => $_) {
                if (isset($actual['tables'][$table]['columns'][$column]) &&
                    self::columnMatches($tableExpected['columns'][$column], $actual['tables'][$table]['columns'][$column])) {
                    $present[] = $table . '.' . $column;
                }
            }
            foreach (($tableExpected['indexes'] ?? []) as $index => $_) {
                if (isset($actual['tables'][$table]['indexes'][strtolower($index)])) {
                    $present[] = $table . ' index ' . $index;
                }
            }
            foreach (($tableExpected['constraints'] ?? []) as $constraint => $_) {
                if (isset($actual['tables'][$table]['constraints'][strtolower($constraint)])) {
                    $present[] = $table . ' constraint ' . $constraint;
                }
            }
        }

        if ($present !== []) {
            throw new RuntimeException(
                'Cannot authorize a retry while migration schema objects remain: ' . implode(', ', $present)
            );
        }
    }

    private static function readActualSchema(PDO $pdo, array $tableNames): array
    {
        $actual = ['tables' => []];
        $columnQuery = $pdo->prepare(
            'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table'
        );
        $indexQuery = $pdo->prepare(
            'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table
             ORDER BY INDEX_NAME, SEQ_IN_INDEX'
        );
        $constraintQuery = $pdo->prepare(
            'SELECT kcu.CONSTRAINT_NAME, kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME,
                    kcu.REFERENCED_COLUMN_NAME, kcu.ORDINAL_POSITION,
                    rc.DELETE_RULE, rc.UPDATE_RULE
             FROM information_schema.TABLE_CONSTRAINTS tc
             INNER JOIN information_schema.KEY_COLUMN_USAGE kcu
                ON kcu.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
                AND kcu.TABLE_NAME = tc.TABLE_NAME
                AND kcu.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
             LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
                ON rc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
                AND rc.TABLE_NAME = tc.TABLE_NAME
                AND rc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
             WHERE tc.CONSTRAINT_SCHEMA = DATABASE()
                AND tc.TABLE_NAME = :table
                AND tc.CONSTRAINT_TYPE = \'FOREIGN KEY\'
             ORDER BY kcu.CONSTRAINT_NAME, kcu.ORDINAL_POSITION'
        );

        foreach ($tableNames as $table) {
            $table = strtolower($table);
            $actualTable = ['columns' => [], 'indexes' => [], 'constraints' => []];

            $columnQuery->execute([':table' => $table]);
            foreach ($columnQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $actualTable['columns'][strtolower($row['COLUMN_NAME'])] = [
                    'type' => $row['COLUMN_TYPE'],
                    'nullable' => strtoupper($row['IS_NULLABLE']) === 'YES',
                    'auto_increment' => stripos($row['EXTRA'], 'auto_increment') !== false,
                    'default' => self::normalizeDefault($row['COLUMN_DEFAULT']),
                    'on_update' => stripos($row['EXTRA'], 'on update current_timestamp') !== false,
                ];
            }

            if ($actualTable['columns'] !== []) {
                $indexQuery->execute([':table' => $table]);
                foreach ($indexQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $indexName = strtolower($row['INDEX_NAME']);
                    if (!isset($actualTable['indexes'][$indexName])) {
                        $actualTable['indexes'][$indexName] = [
                            'columns' => [],
                            'unique' => (int) $row['NON_UNIQUE'] === 0,
                        ];
                    }
                    if ($row['COLUMN_NAME'] !== null) {
                        $actualTable['indexes'][$indexName]['columns'][] = strtolower($row['COLUMN_NAME']);
                    }
                }

                $constraintQuery->execute([':table' => $table]);
                foreach ($constraintQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $constraintName = strtolower($row['CONSTRAINT_NAME']);
                    if (!isset($actualTable['constraints'][$constraintName])) {
                        $actualTable['constraints'][$constraintName] = [
                            'columns' => [],
                            'referenced_table' => strtolower((string) $row['REFERENCED_TABLE_NAME']),
                            'referenced_columns' => [],
                            'delete_rule' => strtoupper((string) $row['DELETE_RULE']),
                            'update_rule' => strtoupper((string) $row['UPDATE_RULE']),
                        ];
                    }
                    $actualTable['constraints'][$constraintName]['columns'][] = strtolower($row['COLUMN_NAME']);
                    $actualTable['constraints'][$constraintName]['referenced_columns'][] =
                        strtolower((string) $row['REFERENCED_COLUMN_NAME']);
                }

                $actual['tables'][$table] = $actualTable;
            }
        }

        return $actual;
    }

    private static function emptyTableExpectation(bool $created): array
    {
        return [
            'created' => $created,
            'columns' => [],
            'indexes' => [],
            'constraints' => [],
        ];
    }

    private static function addClauseExpectation(array &$table, string $clause): void
    {
        $clause = trim($clause);
        if (
            !preg_match('/^(?:ADD|MODIFY|PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FOREIGN|CHECK)\b/i', $clause)
            && preg_match('/^(?:`([^`]+)`|([a-z0-9_]+))\s+([\s\S]+)$/i', $clause, $matches)
        ) {
            $columnName = $matches[1] !== '' ? $matches[1] : $matches[2];
            $table['columns'][strtolower($columnName)] = self::parseColumnDefinition($matches[3]);
            return;
        }

        if (
            !preg_match('/^(?:ADD\s+)?(?:PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FOREIGN|CHECK)\b/i', $clause)
            && preg_match('/^(?:ADD\s+(?:COLUMN\s+)?(?:IF\s+NOT\s+EXISTS\s+)?|MODIFY(?:\s+COLUMN)?\s+)(?:`([^`]+)`|([a-z0-9_]+))\s+([\s\S]+)$/i', $clause, $matches)
        ) {
            $columnName = $matches[1] !== '' ? $matches[1] : $matches[2];
            $table['columns'][strtolower($columnName)] = self::parseColumnDefinition($matches[3]);
            return;
        }

        if (preg_match('/^(?:ADD\s+)?PRIMARY\s+KEY\b/i', $clause)) {
            $table['indexes']['primary'] = self::parseIndexDefinition($clause, true);
            return;
        }

        if (preg_match('/^(?:ADD\s+)?(?:UNIQUE\s+)?(?:KEY|INDEX)\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([a-z0-9_]+)`?/i', $clause, $matches)) {
            $table['indexes'][strtolower($matches[1])] = self::parseIndexDefinition(
                $clause,
                (bool) preg_match('/^(?:ADD\s+)?UNIQUE\b/i', $clause)
            );
            return;
        }

        if (preg_match('/^(?:ADD\s+)?CONSTRAINT\s+`?([a-z0-9_]+)`?/i', $clause, $matches)) {
            if (preg_match(
                '/FOREIGN\s+KEY\s*\(([^)]+)\)\s+REFERENCES\s+`?([a-z0-9_]+)`?\s*\(([^)]+)\)/i',
                $clause,
                $foreignKey
            )) {
                preg_match('/\bON\s+DELETE\s+(CASCADE|SET\s+NULL|RESTRICT|NO\s+ACTION)/i', $clause, $deleteMatch);
                preg_match('/\bON\s+UPDATE\s+(CASCADE|SET\s+NULL|RESTRICT|NO\s+ACTION)/i', $clause, $updateMatch);
                $table['constraints'][strtolower($matches[1])] = [
                    'columns' => self::parseIdentifierList($foreignKey[1]),
                    'referenced_table' => strtolower($foreignKey[2]),
                    'referenced_columns' => self::parseIdentifierList($foreignKey[3]),
                    'delete_rule' => strtoupper($deleteMatch[1] ?? 'RESTRICT'),
                    'update_rule' => strtoupper($updateMatch[1] ?? 'RESTRICT'),
                ];
            }
        }
    }

    private static function parseIndexDefinition(string $definition, bool $unique): array
    {
        $open = strpos($definition, '(');
        $columns = $open === false
            ? []
            : self::parseIdentifierList(self::parenthesizedBody($definition, $open));
        return ['columns' => $columns, 'unique' => $unique];
    }

    private static function parseIdentifierList(string $list): array
    {
        $identifiers = [];
        foreach (self::splitTopLevel($list) as $part) {
            if (preg_match('/`([^`]+)`/', $part, $matches)) {
                $identifiers[] = strtolower($matches[1]);
            } elseif (preg_match('/^\s*([a-z0-9_]+)/i', $part, $matches)) {
                $identifiers[] = strtolower($matches[1]);
            }
        }
        return $identifiers;
    }

    private static function parseColumnDefinition(string $definition): array
    {
        if (!preg_match('/^\s*((?:enum|set)\s*\([^)]*\)|[a-z]+(?:\s*\([^)]*\))?(?:\s+unsigned)?)/i', $definition, $matches)) {
            throw new RuntimeException('Unable to parse migration column definition: ' . $definition);
        }

        return [
            'type' => $matches[1],
            'nullable' => !preg_match('/\bNOT\s+NULL\b/i', $definition),
            'auto_increment' => (bool) preg_match('/\bAUTO_INCREMENT\b/i', $definition),
            'default' => self::parseDefault($definition),
            'on_update' => (bool) preg_match('/\bON\s+UPDATE\s+CURRENT_TIMESTAMP(?:\(\))?/i', $definition),
        ];
    }

    private static function normalizeType(string $type): string
    {
        $type = strtolower(preg_replace('/\s+/', '', trim($type)));
        $type = preg_replace('/\b(int|tinyint|smallint|mediumint|bigint)\(\d+\)/', '$1', $type);
        return $type;
    }

    private static function compatibleColumnType(string $expected, string $actual): bool
    {
        $expectedType = self::normalizeType($expected);
        $actualType = self::normalizeType($actual);
        return $expectedType === $actualType ||
            ($expectedType === 'json' && $actualType === 'longtext') ||
            (in_array($expectedType, ['enum', 'set'], true) && preg_match('/^' . $expectedType . '\(/', $actualType) === 1);
    }

    private static function columnMatches(array $expected, array $actual): bool
    {
        return self::compatibleColumnType($expected['type'], $actual['type']) &&
            $expected['nullable'] === $actual['nullable'] &&
            $expected['auto_increment'] === $actual['auto_increment'] &&
            $expected['default'] === $actual['default'] &&
            $expected['on_update'] === $actual['on_update'];
    }

    private static function parseDefault(string $definition): ?string
    {
        if (!preg_match('/\bDEFAULT\s+(NULL|\'(?:\\\\.|\'\'|[^\'])*\'|"(?:\\\\.|""|[^"])*"|CURRENT_TIMESTAMP(?:\(\))?|[-+]?\d+(?:\.\d+)?)/i', $definition, $matches)) {
            return null;
        }
        return self::normalizeDefault($matches[1]);
    }

    private static function normalizeDefault($value): ?string
    {
        if ($value === null || strtoupper(trim((string) $value)) === 'NULL') {
            return null;
        }
        $value = trim((string) $value);
        if (strlen($value) >= 2 && (
            ($value[0] === "'" && substr($value, -1) === "'") ||
            ($value[0] === '"' && substr($value, -1) === '"')
        )) {
            $value = substr($value, 1, -1);
            $value = str_replace(["''", '""', "\\'"], ["'", '"', "'"], $value);
        }
        $value = strtolower($value);
        if ($value === 'current_timestamp()') {
            return 'current_timestamp';
        }
        return $value;
    }

    private static function ddlStatements(string $sql): array
    {
        $ddl = [];
        foreach (self::splitSqlStatements($sql) as $statement) {
            if (preg_match('/\b(?:CREATE\s+TABLE|ALTER\s+TABLE|CREATE\s+(?:UNIQUE\s+)?INDEX)\b/i', $statement, $match, PREG_OFFSET_CAPTURE)) {
                $ddl[] = trim(substr($statement, $match[0][1]));
            }

            if (preg_match_all("/'((?:\\\\\\\\.|''|[^'])*)'/s", $statement, $literals)) {
                foreach ($literals[1] as $literal) {
                    $literal = str_replace(["\\\\'", "''"], "'", $literal);
                    if (preg_match('/^\s*(?:CREATE\s+TABLE|ALTER\s+TABLE|CREATE\s+(?:UNIQUE\s+)?INDEX)\b/i', $literal)) {
                        $ddl[] = trim($literal);
                    }
                }
            }
        }
        return $ddl;
    }

    private static function ddlOperations(string $sql): array
    {
        $operations = [];
        foreach (self::ddlStatements($sql) as $ddl) {
            if (preg_match('/^CREATE\s+TABLE\b/i', $ddl)) {
                $table = self::tableNameAfter($ddl, '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([a-z0-9_]+)`?/i');
                $open = strpos($ddl, '(');
                if ($table === null || $open === false) {
                    continue;
                }
                $references = [];
                if (preg_match_all('/\bREFERENCES\s+`?([a-z0-9_]+)`?/i', self::parenthesizedBody($ddl, $open), $matches)) {
                    $references = array_values(array_unique(array_map('strtolower', $matches[1])));
                }
                $operations[] = ['type' => 'create', 'table' => $table, 'references' => $references];
                continue;
            }

            if (preg_match('/^ALTER\s+TABLE\b/i', $ddl)) {
                $table = self::tableNameAfter($ddl, '/^ALTER\s+TABLE\s+`?([a-z0-9_]+)`?/i');
                if ($table !== null) {
                    $references = [];
                    if (preg_match_all('/\bREFERENCES\s+`?([a-z0-9_]+)`?/i', $ddl, $matches)) {
                        $references = array_values(array_unique(array_map('strtolower', $matches[1])));
                    }
                    $operations[] = ['type' => 'alter', 'table' => $table, 'references' => $references];
                }
                continue;
            }

            if (preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+`?[a-z0-9_]+`?\s+ON\s+`?([a-z0-9_]+)`?/i', $ddl, $matches)) {
                $operations[] = ['type' => 'alter', 'table' => strtolower($matches[1]), 'references' => []];
            }
        }
        return $operations;
    }

    private static function tableNameAfter(string $sql, string $pattern): ?string
    {
        return preg_match($pattern, trim($sql), $matches) ? strtolower($matches[1]) : null;
    }

    private static function parenthesizedBody(string $sql, int $open): string
    {
        $depth = 0;
        $quote = '';
        $backtick = false;
        $length = strlen($sql);

        for ($i = $open; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';
            if ($backtick) {
                if ($char === '`') {
                    $backtick = false;
                }
                continue;
            }
            if ($quote !== '') {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    if ($next === $quote) {
                        $i++;
                    } else {
                        $quote = '';
                    }
                }
                continue;
            }
            if ($char === '`') {
                $backtick = true;
            } elseif ($char === "'" || $char === '"') {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')' && --$depth === 0) {
                return substr($sql, $open + 1, $i - $open - 1);
            }
        }

        throw new RuntimeException('Unable to parse parenthesized migration definition.');
    }

    private static function splitTopLevel(string $sql): array
    {
        $clauses = [];
        $start = 0;
        $depth = 0;
        $quote = '';
        $backtick = false;
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';

            if ($backtick) {
                if ($char === '`') {
                    $backtick = false;
                }
                continue;
            }
            if ($quote !== '') {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    if ($next === $quote) {
                        $i++;
                    } else {
                        $quote = '';
                    }
                }
                continue;
            }
            if ($char === '`') {
                $backtick = true;
            } elseif ($char === "'" || $char === '"') {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $clauses[] = trim(substr($sql, $start, $i - $start));
                $start = $i + 1;
            }
        }

        $last = trim(substr($sql, $start));
        if ($last !== '') {
            $clauses[] = $last;
        }
        return $clauses;
    }
}
