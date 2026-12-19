<?php

require_once dirname(__DIR__) . '/app/libraries/Authorization.php';
require_once dirname(__DIR__) . '/app/helpers/jwt_helper.php';

if (!defined('URLROOT')) {
    define('URLROOT', 'https://apiv.gatherly.com.ng');
}

class AuthSessionTestResponseException extends RuntimeException
{
    public $statusCode;
    public $responseBody;

    public function __construct($statusCode, $message, $responseBody = null)
    {
        parent::__construct($message);
        $this->statusCode = (int) $statusCode;
        $this->responseBody = $responseBody;
    }
}

class ResponseHelper
{
    public static function success($message = 'Success', $data = null, $statusCode = 200, $extra = [])
    {
        $body = ['status' => true, 'message' => $message];
        if ($data !== null) {
            $body['data'] = $data;
        }
        throw new AuthSessionTestResponseException($statusCode, $message, $body);
    }

    public static function error($message = 'Error', $statusCode = 400, $data = null)
    {
        throw new AuthSessionTestResponseException($statusCode, $message);
    }
}

class AuthSessionTestDatabase
{
    public $activeSession = true;
    public $failQuery = false;
    public $affectedRows = null;
    public $sql = '';
    public $bindings = [];
    public $sessionRecord = null;
    private $lastAffectedRows = 0;

    public function query($sql)
    {
        $this->sql = $sql;
        $this->bindings = [];
    }

    public function bind($parameter, $value)
    {
        $this->bindings[$parameter] = $value;
    }

    public function single()
    {
        if ($this->failQuery) {
            throw new RuntimeException('Simulated database failure');
        }
        if (!$this->activeSession || !$this->sessionRecord) {
            return false;
        }

        $ownerColumn = ($this->bindings[':auth_scope'] ?? '') === 'tenant'
            ? ':user_id'
            : ':platform_user_id';
        foreach ([
            ':session_id' => ':session_id',
            ':auth_scope' => ':auth_scope',
            ':owner_id' => $ownerColumn,
            ':jti_hash' => ':jti_hash',
        ] as $queryBinding => $recordBinding) {
            if (($this->bindings[$queryBinding] ?? null) !== ($this->sessionRecord[$recordBinding] ?? null)) {
                return false;
            }
        }
        if (($this->bindings[':auth_scope'] ?? '') === 'tenant'
            && ($this->bindings[':tenant_id'] ?? null) !== ($this->sessionRecord[':tenant_id'] ?? null)
        ) {
            return false;
        }

        return (object) [
            'session_id' => $this->bindings[':session_id'],
            'active_role_assignment_id' => $this->sessionRecord[':active_role_assignment_id'] ?? 101
        ];
    }

    public function execute()
    {
        if ($this->failQuery) {
            throw new RuntimeException('Simulated database failure');
        }
        if (strpos($this->sql, 'INSERT INTO sessions') !== false) {
            $this->sessionRecord = $this->bindings;
            $this->activeSession = true;
            $this->lastAffectedRows = 1;
        } elseif (strpos($this->sql, 'UPDATE sessions') !== false) {
            $ownerColumn = ($this->bindings[':auth_scope'] ?? '') === 'tenant'
                ? ':user_id'
                : ':platform_user_id';
            $matchesRecord = $this->sessionRecord
                && ($this->bindings[':session_id'] ?? null) === ($this->sessionRecord[':session_id'] ?? null)
                && ($this->bindings[':auth_scope'] ?? null) === ($this->sessionRecord[':auth_scope'] ?? null)
                && ($this->bindings[':owner_id'] ?? null) === ($this->sessionRecord[$ownerColumn] ?? null)
                && ($this->bindings[':jti_hash'] ?? null) === ($this->sessionRecord[':jti_hash'] ?? null);
            if (($this->bindings[':auth_scope'] ?? '') === 'tenant') {
                $matchesRecord = $matchesRecord
                    && ($this->bindings[':tenant_id'] ?? null) === ($this->sessionRecord[':tenant_id'] ?? null);
            }
            $this->lastAffectedRows = $matchesRecord && $this->activeSession ? 1 : 0;
            if ($this->affectedRows !== null) {
                $this->lastAffectedRows = $this->affectedRows;
            }
            if ($this->lastAffectedRows === 1) {
                $this->activeSession = false;
            }
        }
        return true;
    }

    public function rowCount()
    {
        return $this->affectedRows ?? $this->lastAffectedRows;
    }
}

class AuthSessionTestUserModel
{
    public $status = 'active';
    public $tenantStatus = 'active';

    public function getAuthenticatedUser($userId, $tenantId)
    {
        if ($userId !== 'tenant-user-1' || $tenantId !== 'tenant-1' || $this->status !== 'active') {
            return false;
        }
        return (object) [
            'user_id' => 'tenant-user-1',
            'tenant_id' => 'tenant-1',
            'email' => 'test@example.invalid',
            'role' => 'super_admin',
            'status' => 'active',
        ];
    }

    public function getTenantByPublicId($tenantId)
    {
        return $tenantId === 'tenant-1'
            ? (object) ['tenant_id' => 'tenant-1', 'status' => $this->tenantStatus]
            : false;
    }
}

class AuthSessionTestRolePermissionService
{
    public function getAssignment($tenantId, $userId, $assignmentId)
    {
        if ($tenantId !== 'tenant-1' || $userId !== 'tenant-user-1' || (int) $assignmentId !== 101) {
            return null;
        }
        return (object) [
            'assignment_id' => 101,
            'role_key' => 'super_admin',
            'scope_type' => 'tenant',
            'scope_id' => '',
            'status' => 'active',
            'permissions' => ['members.create', 'events.create']
        ];
    }
}

class AuthSessionTestPlatformUserModel
{
    public $status = 'active';

    public function getPlatformUserById($platformUserId)
    {
        return $platformUserId === 'platform-user-1'
            ? (object) [
                'platform_user_id' => 'platform-user-1',
                'email' => 'platform@example.invalid',
                'role' => 'platform_admin',
                'status' => $this->status,
            ]
            : false;
    }

    public function getUserPermissions($platformUserId)
    {
        return [];
    }
}

require_once dirname(__DIR__) . '/app/models/AuthSession.php';
require_once dirname(__DIR__) . '/app/libraries/Controller.php';
require_once dirname(__DIR__) . '/app/controllers/Auth.php';

class AuthSessionTestController extends Controller
{
    public function __construct(AuthSessionTestDatabase $db)
    {
        $this->serverKey = 'local-auth-session-test-secret-0123456789';
        $this->authSessionModel = new AuthSession($db);
        $this->userModel = new AuthSessionTestUserModel();
        $this->platformUserModel = new AuthSessionTestPlatformUserModel();
    }

    protected function getRolePermissionService()
    {
        return new AuthSessionTestRolePermissionService();
    }

    public function issueTenantToken($overrides = [])
    {
        return $this->createSessionToken('tenant', array_merge([
            'user_id' => 'tenant-user-1',
            'tenant_id' => 'tenant-1',
            'email' => 'test@example.invalid',
            'role' => 'super_admin',
        ], $overrides), 3600, 101);
    }

    public function issuePlatformToken($overrides = [])
    {
        return $this->createSessionToken('platform', array_merge([
            'platform_user_id' => 'platform-user-1',
            'email' => 'platform@example.invalid',
            'role' => 'platform_admin',
        ], $overrides), 3600, 101);
    }

    public function verifyTenantToken()
    {
        return $this->getAuthenticatedUser();
    }

    public function verifyPlatformToken()
    {
        return $this->getAuthenticatedPlatformUser();
    }

    public function revokeSession($scope, $claims, array $identity)
    {
        return $this->revokeAuthenticatedSession($scope, $claims, $identity);
    }

    public function setTenantStatus($status)
    {
        $this->userModel->status = $status;
    }

    public function setTenantStatusForOrganization($status)
    {
        $this->userModel->tenantStatus = $status;
    }

    public function setPlatformStatus($status)
    {
        $this->platformUserModel->status = $status;
    }
}

class AuthSessionTestRegistrationUserModel
{
    public $existingEmail = false;
    public $registered = false;
    public $registrationCalls = 0;

    public function findUserByEmail($email)
    {
        return $this->existingEmail;
    }

    public function registerTenantAdmin($data)
    {
        $this->registrationCalls++;
        return $this->registered ? ['user_id' => 'user-1', 'tenant_id' => 'tenant-1'] : false;
    }
}

class AuthSessionTestRegistrationController extends Auth
{
    private $registrationData;

    public function __construct(AuthSessionTestRegistrationUserModel $userModel, array $data)
    {
        $this->userModel = $userModel;
        $this->registrationData = $data;
    }

    public function getData()
    {
        return $this->registrationData;
    }
}

function authSessionTestAssert($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
}

function authSessionTestRejects(callable $callback)
{
    try {
        $callback();
    } catch (AuthSessionTestResponseException $exception) {
        return $exception->statusCode === 401;
    }
    return false;
}

function authSessionTestCaptureRegistration(AuthSessionTestRegistrationController $controller)
{
    try {
        $controller->register();
    } catch (AuthSessionTestResponseException $exception) {
        return $exception;
    }
    throw new RuntimeException('Registration did not return a response');
}

$checks = 0;
$key = 'local-auth-session-test-secret-0123456789';
$tenantDb = new AuthSessionTestDatabase();
$tenantController = new AuthSessionTestController($tenantDb);
$tenantToken = $tenantController->issueTenantToken();
$tenantClaims = JWT::decode($tenantToken, $key);
authSessionTestAssert(
    preg_match('/^[a-f0-9]{48}$/', $tenantClaims->sid) === 1
        && preg_match('/^[a-f0-9]{64}$/', $tenantClaims->jti) === 1
        && $tenantClaims->exp - $tenantClaims->iat === 3600
        && $tenantDb->bindings[':jti_hash'] === hash('sha256', $tenantClaims->jti)
        && $tenantDb->bindings[':jti_hash'] !== $tenantClaims->jti,
    'tenant session uses random identifiers, matching expiry, and stores only a JTI hash'
);
$checks++;
$secondTenantController = new AuthSessionTestController(new AuthSessionTestDatabase());
$secondTenantToken = $secondTenantController->issueTenantToken();
$secondTenantClaims = JWT::decode($secondTenantToken, $key);
authSessionTestAssert(
    $secondTenantClaims->sid !== $tenantClaims->sid
        && $secondTenantClaims->jti !== $tenantClaims->jti,
    'separate tenant logins receive distinct session and token identifiers'
);
$checks++;
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tenantToken;
authSessionTestAssert(
    $tenantController->verifyTenantToken()->user_id === 'tenant-user-1',
    'valid tenant session resolves its matching active user and tenant'
);
$checks++;

$platformDb = new AuthSessionTestDatabase();
$platformController = new AuthSessionTestController($platformDb);
$platformToken = $platformController->issuePlatformToken();
$platformClaims = JWT::decode($platformToken, $key);
authSessionTestAssert(
    $platformClaims->aud === 'gatherly:platform'
        && $platformClaims->type === 'platform'
        && $platformClaims->iss === rtrim(URLROOT, '/')
        && $platformDb->bindings[':auth_scope'] === 'platform'
        && $platformDb->bindings[':platform_user_id'] === 'platform-user-1',
    'platform session is audience-, issuer-, and owner-bound'
);
$checks++;
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $platformToken;
authSessionTestAssert(
    $platformController->verifyPlatformToken()->platform_user_id === 'platform-user-1',
    'valid platform session resolves its active platform administrator'
);
$checks++;

$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $platformToken;
$tenantCrossScopeController = new AuthSessionTestController(new AuthSessionTestDatabase());
authSessionTestAssert(
    authSessionTestRejects(function () use ($tenantCrossScopeController) {
        $tenantCrossScopeController->verifyTenantToken();
    }),
    'platform token cannot authenticate as a tenant'
);
$checks++;
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tenantToken;
$platformCrossScopeController = new AuthSessionTestController(new AuthSessionTestDatabase());
authSessionTestAssert(
    authSessionTestRejects(function () use ($platformCrossScopeController) {
        $platformCrossScopeController->verifyPlatformToken();
    }),
    'tenant token cannot authenticate as a platform administrator'
);
$checks++;

$wrongIssuerController = new AuthSessionTestController(new AuthSessionTestDatabase());
$wrongIssuer = JWT::encode([
    'user_id' => 'tenant-user-1',
    'tenant_id' => 'tenant-1',
    'role' => 'super_admin',
    'aud' => 'gatherly:tenant',
    'type' => 'tenant',
    'iss' => 'https://wrong.example.invalid',
    'sid' => $tenantClaims->sid,
    'jti' => $tenantClaims->jti,
    'iat' => time(),
    'exp' => time() + 3600,
], $key);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $wrongIssuer;
authSessionTestAssert(
    authSessionTestRejects(function () use ($wrongIssuerController) {
        $wrongIssuerController->verifyTenantToken();
    }),
    'tenant token with a wrong issuer is rejected'
);
$checks++;

$expiredController = new AuthSessionTestController(new AuthSessionTestDatabase());
$expiredToken = JWT::encode([
    'user_id' => 'tenant-user-1',
    'tenant_id' => 'tenant-1',
    'role' => 'super_admin',
    'aud' => 'gatherly:tenant',
    'type' => 'tenant',
    'iss' => rtrim(URLROOT, '/'),
    'sid' => $tenantClaims->sid,
    'jti' => $tenantClaims->jti,
    'iat' => time() - 7200,
    'exp' => time() - 1,
], $key);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $expiredToken;
authSessionTestAssert(
    authSessionTestRejects(function () use ($expiredController) {
        $expiredController->verifyTenantToken();
    }),
    'expired JWT is rejected'
);
$checks++;

$suspendedTenantController = new AuthSessionTestController(new AuthSessionTestDatabase());
$suspendedTenantToken = $suspendedTenantController->issueTenantToken();
$suspendedTenantController->setTenantStatus('inactive');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $suspendedTenantToken;
authSessionTestAssert(
    authSessionTestRejects(function () use ($suspendedTenantController) {
        $suspendedTenantController->verifyTenantToken();
    }),
    'inactive tenant user is rejected'
);
$checks++;

$suspendedOrganizationController = new AuthSessionTestController(new AuthSessionTestDatabase());
$suspendedOrganizationToken = $suspendedOrganizationController->issueTenantToken();
$suspendedOrganizationController->setTenantStatusForOrganization('suspended');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $suspendedOrganizationToken;
authSessionTestAssert(
    authSessionTestRejects(function () use ($suspendedOrganizationController) {
        $suspendedOrganizationController->verifyTenantToken();
    }),
    'suspended tenant is rejected'
);
$checks++;

$suspendedPlatformController = new AuthSessionTestController(new AuthSessionTestDatabase());
$suspendedPlatformToken = $suspendedPlatformController->issuePlatformToken();
$suspendedPlatformController->setPlatformStatus('suspended');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $suspendedPlatformToken;
authSessionTestAssert(
    authSessionTestRejects(function () use ($suspendedPlatformController) {
        $suspendedPlatformController->verifyPlatformToken();
    }),
    'suspended platform administrator is rejected'
);
$checks++;

$revokedDb = new AuthSessionTestDatabase();
$revokedController = new AuthSessionTestController($revokedDb);
$revokedToken = $revokedController->issueTenantToken();
$revokedDb->activeSession = false;
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $revokedToken;
authSessionTestAssert(
    authSessionTestRejects(function () use ($revokedController) {
        $revokedController->verifyTenantToken();
    }),
    'revoked or missing session row is rejected'
);
$checks++;
authSessionTestAssert(
    strpos($revokedDb->sql, 'revoked_at IS NULL') !== false
        && strpos($revokedDb->sql, 'expires_at > NOW()') !== false,
    'active session query enforces revocation and database expiry'
);
$checks++;

$ownerMismatchDb = new AuthSessionTestDatabase();
$ownerMismatchController = new AuthSessionTestController($ownerMismatchDb);
$ownerMismatchToken = $ownerMismatchController->issueTenantToken();
$ownerMismatchDb->sessionRecord[':user_id'] = 'another-user';
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $ownerMismatchToken;
authSessionTestAssert(
    authSessionTestRejects(function () use ($ownerMismatchController) {
        $ownerMismatchController->verifyTenantToken();
    }),
    'session owned by another tenant user is rejected'
);
$checks++;

$failureDb = new AuthSessionTestDatabase();
$failureController = new AuthSessionTestController($failureDb);
$failureToken = $failureController->issueTenantToken();
$failureDb->failQuery = true;
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $failureToken;
authSessionTestAssert(
    authSessionTestRejects(function () use ($failureController) {
        $failureController->verifyTenantToken();
    }),
    'database lookup failure fails closed'
);
$checks++;

$failedCreateDb = new AuthSessionTestDatabase();
$failedCreateDb->failQuery = true;
$failedCreateController = new AuthSessionTestController($failedCreateDb);
$sessionCreationFailed = false;
try {
    $failedCreateController->issueTenantToken();
} catch (RuntimeException $exception) {
    $sessionCreationFailed = true;
}
authSessionTestAssert($sessionCreationFailed, 'database failure prevents access-token issuance');
$checks++;

$logoutDb = new AuthSessionTestDatabase();
$logoutController = new AuthSessionTestController($logoutDb);
$logoutToken = $logoutController->issueTenantToken();
$logoutClaims = JWT::decode($logoutToken, $key);
authSessionTestAssert(
    $logoutController->revokeSession('tenant', $logoutClaims, [
        'user_id' => 'tenant-user-1',
        'tenant_id' => 'tenant-1',
    ])
        && $logoutDb->bindings[':auth_scope'] === 'tenant'
        && $logoutDb->bindings[':owner_id'] === 'tenant-user-1'
        && $logoutDb->bindings[':tenant_id'] === 'tenant-1'
        && $logoutDb->bindings[':jti_hash'] === hash('sha256', $logoutClaims->jti)
        && strpos($logoutDb->sql, 'revoked_at IS NULL') !== false,
    'logout atomically revokes only the matching tenant session'
);
$checks++;

$failedLogoutDb = new AuthSessionTestDatabase();
$failedLogoutDb->affectedRows = 0;
$failedLogoutController = new AuthSessionTestController($failedLogoutDb);
$failedLogoutToken = $failedLogoutController->issueTenantToken();
$failedLogoutClaims = JWT::decode($failedLogoutToken, $key);
authSessionTestAssert(
    !$failedLogoutController->revokeSession('tenant', $failedLogoutClaims, [
        'user_id' => 'tenant-user-1',
        'tenant_id' => 'tenant-1',
    ]),
    'logout does not report success when the database changes no session'
);
$checks++;

$logoutPlatformDb = new AuthSessionTestDatabase();
$logoutPlatformController = new AuthSessionTestController($logoutPlatformDb);
$logoutPlatformToken = $logoutPlatformController->issuePlatformToken();
$logoutPlatformClaims = JWT::decode($logoutPlatformToken, $key);
authSessionTestAssert(
    $logoutPlatformController->revokeSession('platform', $logoutPlatformClaims, [
        'platform_user_id' => 'platform-user-1',
    ])
        && $logoutPlatformDb->bindings[':auth_scope'] === 'platform'
        && $logoutPlatformDb->bindings[':owner_id'] === 'platform-user-1',
    'platform logout revokes only the matching platform session'
);
$checks++;

authSessionTestAssert(
    $logoutDb->rowCount() === 1,
    'successful revoke reports one affected session'
);
$checks++;

$existingRegistrationModel = new AuthSessionTestRegistrationUserModel();
$existingRegistrationModel->existingEmail = true;
$existingRegistrationResponse = authSessionTestCaptureRegistration(
    new AuthSessionTestRegistrationController($existingRegistrationModel, [
        'email' => 'already-registered@example.invalid',
        'password' => 'NotARealPassword-2026!',
        'organization_name' => 'Example Org',
    ])
);
$newRegistrationModel = new AuthSessionTestRegistrationUserModel();
$newRegistrationModel->registered = true;
$newRegistrationResponse = authSessionTestCaptureRegistration(
    new AuthSessionTestRegistrationController($newRegistrationModel, [
        'email' => 'new-user@example.invalid',
        'password' => 'NotARealPassword-2026!',
        'organization_name' => 'Example Org',
    ])
);
authSessionTestAssert(
    $existingRegistrationResponse->statusCode === 202
        && $existingRegistrationResponse->statusCode === $newRegistrationResponse->statusCode
        && $existingRegistrationResponse->responseBody === $newRegistrationResponse->responseBody
        && $existingRegistrationResponse->responseBody === [
            'status' => true,
            'message' => 'If registration can be completed, sign in with those details.',
            'data' => ['next_step' => 'login'],
        ]
        && $existingRegistrationModel->registrationCalls === 0
        && $newRegistrationModel->registrationCalls === 1,
    'existing and new registration requests receive the same generic acknowledgement without a session'
);
$checks++;

echo $checks . " authentication session checks passed.\n";
