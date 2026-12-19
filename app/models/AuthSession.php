<?php

class AuthSession
{
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db ?? new Database();
    }

    public function create(array $data)
    {
        $scope = (string) ($data['auth_scope'] ?? '');
        $this->assertScopeIdentity($scope, $data);
        if (
            !isset($data['session_id'])
            || !is_string($data['session_id'])
            || $data['session_id'] === ''
            || !isset($data['jti_hash'])
            || !is_string($data['jti_hash'])
            || !preg_match('/^[a-f0-9]{64}$/', $data['jti_hash'])
            || !isset($data['expires_at'])
            || !is_numeric($data['expires_at'])
        ) {
            throw new InvalidArgumentException('Invalid authentication session data');
        }

        $this->db->query("
            INSERT INTO sessions (
                session_id, auth_scope, tenant_id, user_id, platform_user_id,
                active_role_assignment_id, jti_hash, expires_at, created_at
            ) VALUES (
                :session_id, :auth_scope, :tenant_id, :user_id, :platform_user_id,
                :active_role_assignment_id, :jti_hash, FROM_UNIXTIME(:expires_at), NOW()
            )
        ");
        $this->db->bind(':session_id', $data['session_id']);
        $this->db->bind(':auth_scope', $data['auth_scope']);
        $this->db->bind(':tenant_id', $data['tenant_id'] ?? null);
        $this->db->bind(':user_id', $data['user_id'] ?? null);
        $this->db->bind(':platform_user_id', $data['platform_user_id'] ?? null);
        $this->db->bind(':active_role_assignment_id', $scope === 'tenant' ? ($data['active_role_assignment_id'] ?? null) : null);
        $this->db->bind(':jti_hash', $data['jti_hash']);
        $this->db->bind(':expires_at', (int) $data['expires_at']);
        return $this->db->execute();
    }

    public function findActive(string $scope, string $sessionId, string $jtiHash, array $identity)
    {
        $ownerColumn = $this->assertScopeIdentity($scope, $identity);
        $this->db->query("
            SELECT session_id, active_role_assignment_id
            FROM sessions
            WHERE session_id = :session_id
              AND auth_scope = :auth_scope
              AND {$ownerColumn} = :owner_id
              AND jti_hash = :jti_hash
              AND revoked_at IS NULL
              AND expires_at > NOW()
              AND " . ($scope === 'tenant' ? 'tenant_id = :tenant_id' : '1 = 1') . "
            LIMIT 1
        ");
        $this->db->bind(':session_id', $sessionId);
        $this->db->bind(':auth_scope', $scope);
        $this->db->bind(':owner_id', $scope === 'tenant' ? $identity['user_id'] : $identity['platform_user_id']);
        $this->db->bind(':jti_hash', $jtiHash);
        if ($scope === 'tenant') {
            $this->db->bind(':tenant_id', $identity['tenant_id']);
        }
        return $this->db->single();
    }

    public function revoke(string $scope, string $sessionId, string $jtiHash, array $identity): bool
    {
        $ownerColumn = $this->assertScopeIdentity($scope, $identity);
        $sql = "
            UPDATE sessions
            SET revoked_at = NOW(), revocation_reason = 'logout'
            WHERE session_id = :session_id
              AND auth_scope = :auth_scope
              AND {$ownerColumn} = :owner_id
              AND jti_hash = :jti_hash
              AND revoked_at IS NULL
        ";
        if ($scope === 'tenant') {
            $sql .= ' AND tenant_id = :tenant_id';
        }
        $this->db->query($sql);
        $this->db->bind(':session_id', $sessionId);
        $this->db->bind(':auth_scope', $scope);
        $this->db->bind(':owner_id', $scope === 'tenant' ? $identity['user_id'] : $identity['platform_user_id']);
        $this->db->bind(':jti_hash', $jtiHash);
        if ($scope === 'tenant') {
            $this->db->bind(':tenant_id', $identity['tenant_id']);
        }
        return $this->db->execute() && $this->db->rowCount() === 1;
    }

    private function assertScopeIdentity(string $scope, array $identity): string
    {
        if ($scope === 'tenant') {
            if (
                empty($identity['user_id'])
                || empty($identity['tenant_id'])
                || !empty($identity['platform_user_id'])
            ) {
                throw new InvalidArgumentException('Tenant session identity is incomplete or inconsistent');
            }
            return 'user_id';
        }

        if ($scope === 'platform') {
            if (
                empty($identity['platform_user_id'])
                || !empty($identity['tenant_id'])
                || !empty($identity['user_id'])
            ) {
                throw new InvalidArgumentException('Platform session identity is incomplete or inconsistent');
            }
            return 'platform_user_id';
        }

        throw new InvalidArgumentException('Invalid authentication session scope');
    }
}
