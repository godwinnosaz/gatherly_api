<?php
declare(strict_types=1);

/**
 * One-time first Platform Owner bootstrap.
 *
 * The setup key verifier is supplied by the hosting environment; no setup
 * secret or database credential is stored in this source file.
 */
class PlatformOwnerBootstrapService
{
    private const APPROVED_DATABASE = 'uxxogqnd_gatherly_db';
    private const OWNER_EMAIL = 'osarogodwin17@gmail.com';

    public function create(string $password): array
    {
        if (!defined('APP_ENV') || APP_ENV !== 'production') {
            return $this->failure(403, 'This setup is available only in production mode.');
        }

        if (!defined('DB_NAME') || DB_NAME !== self::APPROVED_DATABASE) {
            return $this->failure(403, 'The configured database is not the approved production database. No changes were made.');
        }

        if (!defined('DB_HOST') || DB_HOST === '' || !defined('DB_USER') || DB_USER === ''
            || !defined('JWT_SECRET') || strlen((string) JWT_SECRET) < 32) {
            return $this->failure(503, 'Production database or application security configuration is incomplete.');
        }

        $pdo = null;
        $lockAcquired = false;

        try {
            $pdo = new PDO(
                'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_PERSISTENT => false,
                ]
            );

            $lock = $pdo->query("SELECT GET_LOCK('gatherly_platform_owner_first_bootstrap', 10)")->fetchColumn();
            if ((int) $lock !== 1) {
                return $this->failure(503, 'Another setup operation is in progress. Try again shortly.');
            }
            $lockAcquired = true;

            $requiredColumns = [
                'platform_users' => ['platform_user_id', 'email', 'password', 'first_name', 'last_name', 'role', 'status'],
                'platform_user_permissions' => ['platform_user_id', 'permission', 'granted_by'],
                'platform_audit_logs' => ['audit_id', 'actor_id', 'actor_role', 'action', 'resource_type', 'resource_id', 'ip_address', 'user_agent', 'outcome', 'details'],
            ];

            foreach ($requiredColumns as $table => $columns) {
                $check = $pdo->prepare(
                    'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
                );
                $check->execute([$table]);
                $actual = $check->fetchAll(PDO::FETCH_COLUMN);

                if (!$actual || array_diff($columns, $actual)) {
                    return $this->failure(409, 'The platform identity schema is missing or incomplete. Apply the platform bootstrap schema update first.');
                }

                $engineCheck = $pdo->prepare(
                    'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
                );
                $engineCheck->execute([$table]);
                if (strtoupper((string) $engineCheck->fetchColumn()) !== 'INNODB') {
                    return $this->failure(409, 'The platform identity tables must use InnoDB.');
                }
            }

            $pdo->beginTransaction();

            $ownerCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM platform_users WHERE role = 'platform_owner'"
            )->fetchColumn();
            $auditCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM platform_audit_logs WHERE action = 'platform.owner.bootstrap'"
            )->fetchColumn();

            if ($ownerCount !== 0 || $auditCount !== 0) {
                $pdo->rollBack();
                return $this->failure(409, 'A Platform Owner bootstrap has already been completed or recorded.');
            }

            $emailCheck = $pdo->prepare('SELECT COUNT(*) FROM platform_users WHERE email = ?');
            $emailCheck->execute([self::OWNER_EMAIL]);
            if ((int) $emailCheck->fetchColumn() !== 0) {
                $pdo->rollBack();
                return $this->failure(409, 'The intended email address already exists in platform users. No account was changed.');
            }

            $platformUserId = 'pu_' . bin2hex(random_bytes(16));
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            if (!is_string($passwordHash)) {
                throw new RuntimeException('Password hashing failed.');
            }

            $insertUser = $pdo->prepare(
                "INSERT INTO platform_users (platform_user_id, email, password, first_name, last_name, role, status)
                 VALUES (?, ?, ?, ?, ?, 'platform_owner', 'active')"
            );
            $insertUser->execute([
                $platformUserId,
                self::OWNER_EMAIL,
                $passwordHash,
                'Godwin',
                'Osaro',
            ]);

            $insertAudit = $pdo->prepare(
                "INSERT INTO platform_audit_logs
                 (audit_id, actor_id, actor_role, action, resource_type, resource_id, ip_address, user_agent, outcome, details)
                 VALUES (?, 'system', 'system', 'platform.owner.bootstrap', 'platform_user', ?, ?, ?, 'success', ?)"
            );
            $details = json_encode([
                'method' => 'api_one_time_setup',
                'email' => self::OWNER_EMAIL,
            ], JSON_UNESCAPED_SLASHES);

            $insertAudit->execute([
                'audit_' . bin2hex(random_bytes(16)),
                $platformUserId,
                substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                $details,
            ]);

            $pdo->commit();

            return [
                'status' => true,
                'message' => 'The first Platform Owner account was created successfully.',
                'account' => [
                    'first_name' => 'Godwin',
                    'last_name' => 'Osaro',
                    'email' => self::OWNER_EMAIL,
                    'role' => 'platform_owner',
                ],
                'setup_locked' => true,
                'next_step' => 'Sign in at https://gatherly.com.ng/platform/login',
            ];
        } catch (Throwable $error) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Platform Owner API bootstrap failed: ' . $error->getMessage());
            return $this->failure(500, 'Setup failed safely. Check the server error log; no success was reported.');
        } finally {
            if ($lockAcquired && $pdo instanceof PDO) {
                try {
                    $pdo->query("SELECT RELEASE_LOCK('gatherly_platform_owner_first_bootstrap')");
                } catch (Throwable $ignored) {
                    // The database connection will release the lock when closed.
                }
            }
        }
    }

    private function failure(int $statusCode, string $message): array
    {
        return [
            'status' => false,
            'status_code' => $statusCode,
            'message' => $message,
        ];
    }
}
