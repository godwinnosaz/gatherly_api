<?php
declare(strict_types=1);

/**
 * One-time Gatherly Platform Owner bootstrap.
 * Run only from the production cPanel terminal:
 *   php scripts/bootstrap_platform_owner.php --confirm-production
 * Password is read interactively and is never accepted via argv/environment.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_isatty')) {
    fwrite(STDERR, "This bootstrap must run in an interactive Linux/Unix terminal.\n");
    exit(1);
}
if (!posix_isatty(STDIN)) {
    fwrite(STDERR, "An interactive terminal is required; refusing non-interactive execution.\n");
    exit(1);
}
if (!in_array('--confirm-production', $argv, true)) {
    fwrite(STDERR, "Refusing to run without --confirm-production.\n");
    exit(1);
}

$expectedDatabase = 'uxxogqnd_gatherly_db';
$firstName = 'Godwin';
$lastName = 'Osaro';
$email = 'osarogodwin17@gmail.com';

$appRoot = dirname(__DIR__) . '/app';
chdir($appRoot);
require_once $appRoot . '/bootstrap.php';

if (!defined('APP_ENV') || APP_ENV !== 'production') {
    fwrite(STDERR, "Refusing: APP_ENV is not production.\n");
    exit(1);
}
if (!defined('DB_NAME') || DB_NAME !== $expectedDatabase) {
    fwrite(STDERR, "Refusing: configured database does not match the approved production database.\n");
    exit(1);
}
if (!defined('DB_HOST') || !defined('DB_USER') || trim((string) DB_HOST) === '' || trim((string) DB_USER) === '') {
    fwrite(STDERR, "Refusing: production database configuration is incomplete.\n");
    exit(1);
}
if (strlen((string) JWT_SECRET) < 32) {
    fwrite(STDERR, "Refusing: production JWT secret is not configured securely.\n");
    exit(1);
}

fwrite(STDOUT, "Gatherly Platform Owner bootstrap\n");
fwrite(STDOUT, "Target database: " . DB_NAME . "\n");
fwrite(STDOUT, "Account: {$firstName} {$lastName} <{$email}>\n");
fwrite(STDOUT, "Type CREATE-OWNER to continue: ");
$confirmation = trim((string) fgets(STDIN));
if ($confirmation !== 'CREATE-OWNER') {
    fwrite(STDERR, "Cancelled.\n");
    exit(1);
}

function readHidden(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $disabled = false;
    if (function_exists('shell_exec')) {
        @shell_exec('stty -echo 2>/dev/null');
        $disabled = true;
    }
    try {
        $value = fgets(STDIN);
        fwrite(STDOUT, "\n");
        return trim((string) $value);
    } finally {
        if ($disabled && function_exists('shell_exec')) {
            @shell_exec('stty echo 2>/dev/null');
        }
    }
}

$password = readHidden('New password (minimum 14 characters): ');
$confirmPassword = readHidden('Confirm password: ');
if (strlen($password) < 14 || !hash_equals($password, $confirmPassword)) {
    $password = $confirmPassword = '';
    fwrite(STDERR, "Password validation failed. No changes made.\n");
    exit(1);
}
if (preg_match('/\s/', $password)) {
    $password = $confirmPassword = '';
    fwrite(STDERR, "Password must not contain whitespace. No changes made.\n");
    exit(1);
}
$hash = password_hash($password, PASSWORD_DEFAULT);
$password = $confirmPassword = '';
if (!is_string($hash) || $hash === '') {
    fwrite(STDERR, "Password hashing failed. No changes made.\n");
    exit(1);
}

$db = null;
try {
    $db = new Database();

    // Verify the expected schema exists before beginning any write.
    foreach (['platform_users', 'platform_user_permissions', 'platform_audit_logs'] as $table) {
        $db->queryStrict("SHOW TABLES LIKE :table_name");
        $db->bindStrict(':table_name', $table);
        if (!$db->singleStrict()) {
            throw new RuntimeException("Required platform schema is missing: {$table}. Apply migration 019 first.");
        }
    }

    $db->beginTransaction();

    $db->queryStrict("SELECT COUNT(*) AS total FROM platform_users WHERE role = 'platform_owner'");
    $owners = (int) ($db->singleStrict()->total ?? 0);
    if ($owners > 0) {
        throw new RuntimeException('A platform_owner account already exists. Bootstrap is permanently blocked.');
    }

    $db->queryStrict("SELECT COUNT(*) AS total FROM platform_audit_logs WHERE action = 'platform.owner.bootstrap'");
    $bootstraps = (int) ($db->singleStrict()->total ?? 0);
    if ($bootstraps > 0) {
        throw new RuntimeException('A prior owner bootstrap audit record exists. Bootstrap is permanently blocked.');
    }

    $db->queryStrict('SELECT COUNT(*) AS total FROM platform_users WHERE email = :email');
    $db->bindStrict(':email', $email);
    if ((int) ($db->singleStrict()->total ?? 0) > 0) {
        throw new RuntimeException('The target email already exists in platform_users. No account was changed.');
    }

    $platformUserId = 'plt_usr_' . bin2hex(random_bytes(12));
    $db->queryStrict("
        INSERT INTO platform_users
            (platform_user_id, email, password, first_name, last_name, role, status, created_at, updated_at)
        VALUES
            (:uid, :email, :password, :first_name, :last_name, 'platform_owner', 'active', NOW(), NOW())
    ");
    $db->bindStrict(':uid', $platformUserId);
    $db->bindStrict(':email', $email);
    $db->bindStrict(':password', $hash);
    $db->bindStrict(':first_name', $firstName);
    $db->bindStrict(':last_name', $lastName);
    $db->executeStrict();

    $auditId = 'pau_' . bin2hex(random_bytes(16));
    $details = json_encode([
        'email' => $email,
        'role' => 'platform_owner',
        'method' => 'one_time_cli_bootstrap'
    ], JSON_UNESCAPED_SLASHES);

    $db->queryStrict("
        INSERT INTO platform_audit_logs
            (audit_id, actor_id, actor_role, action, resource_type, resource_id,
             target_tenant_id, ip_address, user_agent, outcome, details, created_at)
        VALUES
            (:audit_id, 'cli', 'system', 'platform.owner.bootstrap', 'platform_user',
             :resource_id, NULL, NULL, 'CLI one-time bootstrap', 'success', :details, NOW())
    ");
    $db->bindStrict(':audit_id', $auditId);
    $db->bindStrict(':resource_id', $platformUserId);
    $db->bindStrict(':details', $details);
    $db->executeStrict();

    $db->commit();
    fwrite(STDOUT, "SUCCESS: Platform Owner account created and audit record committed.\n");
    fwrite(STDOUT, "Platform user ID: {$platformUserId}\n");
    fwrite(STDOUT, "Sign in at: https://gatherly.com.ng/platform/login\n");
    fwrite(STDOUT, "The bootstrap is now permanently blocked by the owner/audit checks.\n");
} catch (Throwable $e) {
    if ($db instanceof Database && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "FAILED: " . $e->getMessage() . "\n");
    exit(1);
}
