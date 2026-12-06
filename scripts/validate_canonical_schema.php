<?php

$rootDir = dirname(__DIR__);
require_once $rootDir . '/app/libraries/CanonicalSchema.php';

$drivers = PDO::getAvailableDrivers();
if (!in_array('mysql', $drivers, true) && !in_array('pdo_mysql', $drivers, true)) {
    fwrite(STDERR, "Canonical schema validation cannot run in this environment because the PDO MySQL driver is not installed.\n");
    fwrite(STDERR, "Installed drivers: " . (empty($drivers) ? 'none' : implode(', ', $drivers)) . "\n");
    fwrite(STDERR, "This is an environment requirement, not a Gatherly application bug.\n");
    exit(1);
}

require_once $rootDir . '/app/config/config.php';

$dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';

try {
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "Validation failed: unable to connect to database: " . $e->getMessage() . PHP_EOL);
    exit(1);
}

$requiredTables = [
    'tenants',
    'users',
    'user_roles',
    'branches',
    'user_branches',
    'members',
    'member_branches',
    'departments',
    'member_departments',
    'events',
    'event_registrations',
    'attendance_sessions',
    'attendance_records',
    'fund_categories',
    'finance_accounts',
    'finances',
    'notifications',
    'flows',
    'invitations'
];

$existing = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN, 0);
$missingTables = array_values(array_diff($requiredTables, $existing));
if ($missingTables) {
    fwrite(STDERR, "Missing required schema tables: " . implode(', ', $missingTables) . PHP_EOL);
    exit(1);
}

$checks = [
    'orphan_users' => "SELECT COUNT(*) AS total FROM users u LEFT JOIN tenants t ON t.tenant_id = u.tenant_id WHERE t.tenant_id IS NULL",
    'orphan_branches' => "SELECT COUNT(*) AS total FROM branches b LEFT JOIN tenants t ON t.tenant_id = b.tenant_id WHERE t.tenant_id IS NULL",
    'orphan_members' => "SELECT COUNT(*) AS total FROM members m LEFT JOIN tenants t ON t.tenant_id = m.tenant_id WHERE t.tenant_id IS NULL",
    'cross_tenant_user_branches' => "SELECT COUNT(*) AS total FROM user_branches ub LEFT JOIN users u ON u.user_id = ub.user_id AND u.tenant_id = ub.tenant_id LEFT JOIN branches b ON b.branch_id = ub.branch_id AND b.tenant_id = ub.tenant_id WHERE u.user_id IS NULL OR b.branch_id IS NULL",
    'cross_tenant_member_branches' => "SELECT COUNT(*) AS total FROM member_branches mb LEFT JOIN members m ON m.member_id = mb.member_id AND m.tenant_id = mb.tenant_id LEFT JOIN branches b ON b.branch_id = mb.branch_id AND b.tenant_id = mb.tenant_id WHERE m.member_id IS NULL OR b.branch_id IS NULL",
    'duplicate_tenant_emails' => "SELECT COUNT(*) AS total FROM (SELECT tenant_id, email, COUNT(*) AS c FROM users GROUP BY tenant_id, email HAVING c > 1) x",
    'duplicate_tenant_branch_slugs' => "SELECT COUNT(*) AS total FROM (SELECT tenant_id, slug, COUNT(*) AS c FROM branches GROUP BY tenant_id, slug HAVING c > 1) x",
    'null_required_tenant_values' => "SELECT COUNT(*) AS total FROM users WHERE tenant_id IS NULL OR tenant_id = '' UNION ALL SELECT COUNT(*) AS total FROM branches WHERE tenant_id IS NULL OR tenant_id = '' UNION ALL SELECT COUNT(*) AS total FROM members WHERE tenant_id IS NULL OR tenant_id = ''"
];

$issues = [];
foreach ($checks as $label => $sql) {
    $result = $pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
    $count = (int) ($result['total'] ?? 0);
    if ($count > 0) {
        $issues[$label] = $count;
    }
}

if ($issues) {
    echo "Canonical schema validation failed.\n";
    foreach ($issues as $label => $count) {
        echo sprintf("- %s: %d issue(s)\n", $label, $count);
    }
    exit(1);
}

echo "Canonical schema validation passed.\n";
