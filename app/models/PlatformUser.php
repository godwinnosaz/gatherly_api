<?php

/**
 * PlatformUser Model
 * Encapsulates persistent operations for internal platform operators and platform owners.
 * Strictly separated from customer tenant data models.
 */
class PlatformUser
{
    private $db;

    public function __construct($db = null)
    {
        $this->db = $db ?? (class_exists('Database') ? new Database() : null);
    }

    public function getPlatformUserById($platformUserId)
    {
        if (!$this->db) return null;
        $this->db->query("SELECT * FROM platform_users WHERE platform_user_id = :id LIMIT 1");
        $this->db->bind(':id', trim((string) $platformUserId));
        return $this->db->single();
    }

    public function getPlatformUserByEmail($email)
    {
        if (!$this->db) return null;
        $this->db->query("SELECT * FROM platform_users WHERE email = :email LIMIT 1");
        $this->db->bind(':email', Authorization::normalizeEmail($email));
        return $this->db->single();
    }

    public function createPlatformUser(array $data)
    {
        if (!$this->db) return false;

        $email = Authorization::normalizeEmail($data['email'] ?? '');
        $password = (string) ($data['password'] ?? '');
        $firstName = trim((string) ($data['first_name'] ?? ''));
        $lastName = trim((string) ($data['last_name'] ?? ''));
        $role = trim((string) ($data['role'] ?? 'platform_admin'));
        $status = trim((string) ($data['status'] ?? 'active'));

        if ($email === '' || $password === '' || $firstName === '' || $lastName === '') {
            throw new InvalidArgumentException('Email, password, first name, and last name are required');
        }

        if (!in_array($role, Authorization::PLATFORM_ROLES, true)) {
            throw new InvalidArgumentException("Invalid platform role '{$role}'");
        }

        $platformUserId = 'plt_usr_' . bin2hex(random_bytes(12));
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

        $this->db->query("
            INSERT INTO platform_users (
                platform_user_id, email, password, first_name, last_name, role, status, created_at, updated_at
            ) VALUES (
                :uid, :email, :password, :fn, :ln, :role, :status, NOW(), NOW()
            )
        ");
        $this->db->bind(':uid', $platformUserId);
        $this->db->bind(':email', $email);
        $this->db->bind(':password', $hashedPassword);
        $this->db->bind(':fn', $firstName);
        $this->db->bind(':ln', $lastName);
        $this->db->bind(':role', $role);
        $this->db->bind(':status', $status);

        if ($this->db->execute()) {
            return $this->getPlatformUserById($platformUserId);
        }

        return false;
    }

    public function getUserPermissions($platformUserId)
    {
        if (!$this->db) return [];
        $this->db->query("SELECT permission FROM platform_user_permissions WHERE platform_user_id = :uid");
        $this->db->bind(':uid', trim((string) $platformUserId));
        $rows = $this->db->resultSet();
        if (!is_array($rows)) return [];

        $permissions = [];
        foreach ($rows as $row) {
            $permissions[] = is_object($row) ? $row->permission : $row['permission'];
        }
        return $permissions;
    }

    public function grantPermission($platformUserId, $permission, $grantedBy)
    {
        if (!$this->db) return false;
        if (!Authorization::isPlatformPermission($permission)) {
            throw new InvalidArgumentException("Unknown platform permission '{$permission}'");
        }

        $this->db->query("
            INSERT INTO platform_user_permissions (platform_user_id, permission, granted_by, created_at)
            VALUES (:uid, :perm, :by, NOW())
            ON DUPLICATE KEY UPDATE granted_by = VALUES(granted_by)
        ");
        $this->db->bind(':uid', trim((string) $platformUserId));
        $this->db->bind(':perm', trim((string) $permission));
        $this->db->bind(':by', trim((string) $grantedBy));
        return $this->db->execute();
    }

    public function revokePermission($platformUserId, $permission)
    {
        if (!$this->db) return false;
        $this->db->query("DELETE FROM platform_user_permissions WHERE platform_user_id = :uid AND permission = :perm");
        $this->db->bind(':uid', trim((string) $platformUserId));
        $this->db->bind(':perm', trim((string) $permission));
        return $this->db->execute();
    }

    public function hasOwner()
    {
        if (!$this->db) return false;
        $this->db->query("SELECT COUNT(*) as cnt FROM platform_users WHERE role = 'platform_owner' AND status = 'active'");
        $row = $this->db->single();
        return ((int) ($row->cnt ?? 0)) > 0;
    }

    public function listPlatformUsers($limit = 50, $offset = 0)
    {
        if (!$this->db) return [];
        $limit = max(1, min(100, (int) $limit));
        $offset = max(0, (int) $offset);

        $this->db->query("
            SELECT id, platform_user_id, email, first_name, last_name, role, status, created_at, updated_at
            FROM platform_users
            ORDER BY created_at DESC
            LIMIT {$limit} OFFSET {$offset}
        ");
        $rows = $this->db->resultSet();
        if (!is_array($rows)) return [];

        return array_map(function ($user) {
            $user->permissions = $this->getUserPermissions($user->platform_user_id);
            return $user;
        }, $rows);
    }
}
