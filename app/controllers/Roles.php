<?php

class Roles extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * GET /roles
     * Returns available roles in the platform.
     */
    public function index()
    {
        $userData = $this->RouteProtecion();
        $roles = $this->userModel->getAvailableRoles();
        ResponseHelper::success('Available roles retrieved successfully', $roles);
    }

    /**
     * GET /roles/myRole
     * Returns active role and associated permissions of the authenticated user.
     */
    public function myRole()
    {
        $userData = $this->RouteProtecion();
        $tenantId = $userData->tenant_id;
        $userId = $userData->user_id ?? $userData->id;

        $roleDetails = $this->userModel->getUserRolesAndPermissions($userId, $tenantId);
        if ($roleDetails) {
            ResponseHelper::success('User roles and permissions retrieved successfully', $roleDetails);
        } else {
            ResponseHelper::error('User roles details not found', 404);
        }
    }

    /**
     * POST /roles/assign
     * Body:
     * {
     *   "user_id": 5,
     *   "role": "unit_head"
     * }
     */
    public function assign()
    {
        $userData = $this->RouteProtecion();
        $tenantId = $userData->tenant_id;

        // Role authorization check (fellowship_admin, super_admin required)
        $data = $this->getData();
        $userId = isset($data['user_id']) ? trim($data['user_id']) : null;
        $roleName = isset($data['role']) ? trim($data['role']) : null;

        if (empty($userId) || !$roleName) {
            ResponseHelper::error('Missing user_id or role in request body', 400);
        }

        // Validate if selected role is supported
        $validRoles = ['super_admin', 'fellowship_admin', 'pastor', 'president', 'secretary', 'finance_officer', 'unit_head', 'department_leader', 'member'];
        if (!in_array($roleName, $validRoles, true)) {
            ResponseHelper::error("Invalid role '{$roleName}'. Supported: " . implode(', ', $validRoles), 400);
        }

        // Verify target user belongs to the same tenant to enforce multi-tenant isolation
        $targetUser = $this->userModel->getAuthenticatedUser($userId, $tenantId);
        if (!$targetUser) {
            ResponseHelper::error('Target user not found or does not belong to this organization', 404);
        }

        if ($userData->role !== 'super_admin' && $userData->role !== 'fellowship_admin') {
            ResponseHelper::error('Unauthorized', 403);
        }

        // Perform assignment
        if ($this->userModel->assignUserRole($userId, $tenantId, $roleName)) {
            $updatedDetails = $this->userModel->getUserRolesAndPermissions($userId, $tenantId);
            ResponseHelper::success('Role assigned successfully', $updatedDetails);
        } else {
            ResponseHelper::error('Failed to assign user role', 500);
        }
    }

    /**
     * POST /roles/remove
     * Body:
     * {
     *   "user_id": 5,
     *   "role": "unit_head"
     * }
     */
    public function remove()
    {
        $userData = $this->RouteProtecion();
        $tenantId = $userData->tenant_id;

        // Role authorization check (fellowship_admin, super_admin required)
        $data = $this->getData();
        $userId = isset($data['user_id']) ? trim($data['user_id']) : null;
        $roleName = isset($data['role']) ? trim($data['role']) : null;

        if (empty($userId) || !$roleName) {
            ResponseHelper::error('Missing user_id or role in request body', 400);
        }

        $validRoles = ['super_admin', 'fellowship_admin', 'pastor', 'president', 'secretary', 'finance_officer', 'unit_head', 'department_leader', 'member'];
        if (!in_array($roleName, $validRoles, true)) {
            ResponseHelper::error('Invalid role', 400);
        }

        // Verify target user belongs to the same tenant to enforce multi-tenant isolation
        $targetUser = $this->userModel->getAuthenticatedUser($userId, $tenantId);
        if (!$targetUser) {
            ResponseHelper::error('Target user not found or does not belong to this organization', 404);
        }

        if ($userData->role !== 'super_admin' && $userData->role !== 'fellowship_admin') {
            ResponseHelper::error('Unauthorized', 403);
        }

        $tenantAdmins = $this->userModel->getUsersByRole($tenantId, ['super_admin', 'fellowship_admin']);
        if (!Authorization::canRemoveRoleAssignment($tenantAdmins, $userData->user_id ?? $userData->id, $userId, $roleName)) {
            ResponseHelper::error('Cannot remove this role while the tenant would be left without an active admin', 403);
        }

        // Perform revocation
        if ($this->userModel->removeUserRole($userId, $tenantId, $roleName)) {
            $updatedDetails = $this->userModel->getUserRolesAndPermissions($userId, $tenantId);
            ResponseHelper::success('Role revoked/removed successfully', $updatedDetails);
        } else {
            ResponseHelper::error('Failed to remove user role', 500);
        }
    }
}
