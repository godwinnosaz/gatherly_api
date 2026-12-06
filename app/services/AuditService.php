<?php

/**
 * Platform Audit Service
 * Provides structured, immutable security event logging for internal platform operations.
 * Enforces data redaction and prevents alteration or deletion through application APIs.
 */
class AuditService
{
    private $db;

    private static $sensitiveKeys = [
        'password',
        'token',
        'secret',
        'api_key',
        'access_token',
        'auth_token',
        'bearer',
        'credential',
        'credential_ciphertext',
        'credential_tag',
        'credential_iv',
        'authorization',
        'private_key',
        'jwt_secret',
        'credit_card',
        'card_number',
        'cvv',
        'pin',
    ];

    public function __construct($db = null)
    {
        $this->db = $db ?? (class_exists('Database') ? new Database() : null);
    }

    /**
     * Records a platform administrative audit event.
     *
     * @param string      $actorId        Public identifier of the platform user or 'system'/'cli'
     * @param string      $actorRole      Role of the actor ('platform_owner', 'platform_admin', 'system')
     * @param string      $action         Canonical action name (e.g. 'platform.entitlements.update')
     * @param string      $resourceType   Type of resource affected (e.g. 'tenant', 'platform_user')
     * @param string|null $resourceId     Identifier of the target resource
     * @param string|null $targetTenantId Organization/tenant ID affected (if applicable)
     * @param string      $outcome        'success', 'denied', or 'failed'
     * @param array|null  $details        Additional safe context, before/after values, or change summary
     * @param string|null $ipAddress      Client IP address (auto-detected if omitted)
     * @param string|null $userAgent      Client User-Agent (auto-detected if omitted)
     * @return string Unique audit_id
     * @throws RuntimeException If insertion fails and transaction integrity requires aborting
     */
    public function logEvent(
        $actorId,
        $actorRole,
        $action,
        $resourceType,
        $resourceId = null,
        $targetTenantId = null,
        $outcome = 'success',
        array $details = [],
        $ipAddress = null,
        $userAgent = null
    ) {
        $actorId = trim((string) $actorId);
        $actorRole = trim((string) $actorRole);
        $action = trim((string) $action);
        $resourceType = trim((string) $resourceType);
        $outcome = strtolower(trim((string) $outcome));

        if ($actorId === '' || $action === '' || $resourceType === '') {
            throw new InvalidArgumentException('Actor ID, action, and resource type are required for audit logging');
        }

        if (!in_array($outcome, ['success', 'denied', 'failed'], true)) {
            $outcome = 'success';
        }

        $auditId = 'pau_' . bin2hex(random_bytes(16));
        $resolvedIp = $ipAddress ?: ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $resolvedUa = $userAgent ?: ($_SERVER['HTTP_USER_AGENT'] ?? 'CLI/Internal');

        // Sanitize and redact sensitive fields
        $sanitizedDetails = $this->redactSensitiveData($details);
        $detailsJson = json_encode($sanitizedDetails, JSON_UNESCAPED_SLASHES);

        if ($this->db) {
            try {
                $this->db->query("
                    INSERT INTO platform_audit_logs (
                        audit_id, actor_id, actor_role, action, resource_type,
                        resource_id, target_tenant_id, ip_address, user_agent,
                        outcome, details, created_at
                    ) VALUES (
                        :audit_id, :actor_id, :actor_role, :action, :resource_type,
                        :resource_id, :target_tenant_id, :ip_address, :user_agent,
                        :outcome, :details, NOW()
                    )
                ");
                $this->db->bind(':audit_id', $auditId);
                $this->db->bind(':actor_id', $actorId);
                $this->db->bind(':actor_role', $actorRole);
                $this->db->bind(':action', $action);
                $this->db->bind(':resource_type', $resourceType);
                $this->db->bind(':resource_id', $resourceId);
                $this->db->bind(':target_tenant_id', $targetTenantId);
                $this->db->bind(':ip_address', $resolvedIp);
                $this->db->bind(':user_agent', substr($resolvedUa, 0, 255));
                $this->db->bind(':outcome', $outcome);
                $this->db->bind(':details', $detailsJson);
                $this->db->execute();
            } catch (Throwable $e) {
                error_log('Platform audit log insertion failed: ' . $e->getMessage());
                throw new RuntimeException('Failed to commit mandatory platform audit record: ' . $e->getMessage(), 500, $e);
            }
        }

        return $auditId;
    }

    /**
     * Recursively traverses and redacts sensitive keys from logged context.
     */
    public function redactSensitiveData($data)
    {
        if (!is_array($data) && !is_object($data)) {
            return $data;
        }

        $sanitized = [];
        foreach ($data as $key => $val) {
            $lowerKey = strtolower((string) $key);
            $isSensitive = false;
            foreach (self::$sensitiveKeys as $pattern) {
                if ($lowerKey === $pattern || strpos($lowerKey, $pattern) !== false) {
                    $isSensitive = true;
                    break;
                }
            }

            if ($isSensitive) {
                $sanitized[$key] = '[REDACTED]';
            } elseif (is_array($val) || is_object($val)) {
                $sanitized[$key] = $this->redactSensitiveData((array) $val);
            } else {
                $sanitized[$key] = $val;
            }
        }

        return $sanitized;
    }

    /**
     * Read-only retrieval of audit logs with optional filters.
     */
    public function getLogs(array $filters = [], $limit = 50, $offset = 0)
    {
        if (!$this->db) {
            return [];
        }

        $limit = max(1, min(100, (int) $limit));
        $offset = max(0, (int) $offset);

        $whereClauses = ['1=1'];
        $params = [];

        if (!empty($filters['actor_id'])) {
            $whereClauses[] = 'actor_id = :actor_id';
            $params[':actor_id'] = trim($filters['actor_id']);
        }
        if (!empty($filters['action'])) {
            $whereClauses[] = 'action = :action';
            $params[':action'] = trim($filters['action']);
        }
        if (!empty($filters['target_tenant_id'])) {
            $whereClauses[] = 'target_tenant_id = :target_tenant_id';
            $params[':target_tenant_id'] = trim($filters['target_tenant_id']);
        }
        if (!empty($filters['outcome'])) {
            $whereClauses[] = 'outcome = :outcome';
            $params[':outcome'] = trim($filters['outcome']);
        }

        $sql = "SELECT * FROM platform_audit_logs WHERE " . implode(' AND ', $whereClauses) . " ORDER BY created_at DESC LIMIT {$limit} OFFSET {$offset}";
        $this->db->query($sql);
        foreach ($params as $p => $v) {
            $this->db->bind($p, $v);
        }

        $rows = $this->db->resultSet();
        if (!is_array($rows)) {
            return [];
        }

        return array_map(function ($row) {
            if (is_object($row) && isset($row->details) && is_string($row->details)) {
                $row->details = json_decode($row->details, true);
            }
            return $row;
        }, $rows);
    }
}
