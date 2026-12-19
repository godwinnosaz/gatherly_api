<?php

class Roles extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    private function requireChurchSuperAdmin(): array
    {
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->role_key ?? null) !== 'super_admin') {
            ResponseHelper::error('Only this church\'s Super Admin can manage roles and assignments', 403);
        }
        return $context;
    }

    /**
     * GET /roles
     * List this tenant's role templates and custom roles.
     */
    public function index()
    {
        $context = $this->requireChurchSuperAdmin();
        $service = $this->getRolePermissionService();
        ResponseHelper::success('Organization roles retrieved successfully', [
            'roles' => $service->listTenantRoles($context['tenant_id']),
            'permissions' => $service->listAssignablePermissions()
        ]);
    }

    /**
     * GET /roles/assignments
     * List active user-role assignments for the current organization.
     */
    public function assignments()
    {
        $context = $this->requireChurchSuperAdmin();
        ResponseHelper::success('Organization role assignments retrieved successfully', [
            'assignments' => $this->getRolePermissionService()->listTenantAssignments($context['tenant_id'])
        ]);
    }

    /**
     * GET /roles/myRole
     * Return the active role assignment and all assignments for the signed-in user.
     */
    public function myRole()
    {
        $context = $this->getAuthenticatedContext();
        $this->requireActiveSubscription();
        $service = $this->getRolePermissionService();
        ResponseHelper::success('User role assignments retrieved successfully', [
            'active_assignment' => $context['assignment'],
            'available_assignments' => $service->getUserAssignments(
                $context['tenant_id'],
                $context['user_id']
            ),
            'permissions' => $context['permissions'] ?? []
        ]);
    }

    /**
     * POST /roles/create
     * { name, description?, dashboard_key, permissions: string[] }
     */
    public function create()
    {
        $context = $this->requireChurchSuperAdmin();
        $data = $this->getData();
        if (!is_array($data) || !isset($data['name']) || !is_string($data['name'])) {
            ResponseHelper::error('A role name is required', 422);
        }
        $permissions = $data['permissions'] ?? [];
        if (!is_array($permissions)) {
            ResponseHelper::error('permissions must be an array of permission keys', 422);
        }

        try {
            $roleId = $this->getRolePermissionService()->createRole(
                $context['tenant_id'],
                $context['user_id'],
                (int) $context['assignment']->assignment_id,
                $data['name'],
                (string) ($data['description'] ?? ''),
                (string) ($data['dashboard_key'] ?? 'general'),
                $permissions
            );
            ResponseHelper::success('Organization role created successfully', ['role_id' => $roleId], 201);
        } catch (InvalidArgumentException $e) {
            ResponseHelper::error($e->getMessage(), 422);
        } catch (DomainException $e) {
            ResponseHelper::error($e->getMessage(), 403);
        } catch (Throwable $e) {
            error_log('Tenant role creation failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to create organization role', 500);
        }
    }

    /**
     * POST /roles/invite
     * { email, role_id, scope_type?, scope_id?, first_name? }
     */
    public function invite()
    {
        $context = $this->requireChurchSuperAdmin();
        $data = $this->getData();
        $email = Authorization::normalizeEmail($data['email'] ?? '');
        $roleId = filter_var($data['role_id'] ?? null, FILTER_VALIDATE_INT);
        $scopeType = (string) ($data['scope_type'] ?? 'tenant');
        $scopeId = trim((string) ($data['scope_id'] ?? ''));

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$roleId || $roleId < 1) {
            ResponseHelper::error('A valid email address and role_id are required', 422);
        }
        if (!in_array($scopeType, ['tenant', 'branch', 'region'], true)) {
            ResponseHelper::error('Unsupported invitation scope', 422);
        }
        if (($scopeType === 'tenant' && $scopeId !== '') || ($scopeType !== 'tenant' && $scopeId === '')) {
            ResponseHelper::error('scope_id must match the selected scope_type', 422);
        }

        $role = $this->getRolePermissionService()->getTenantRoleById(
            $context['tenant_id'],
            (int) $roleId
        );
        if ($role && (int) $role->is_active !== 1) {
            $role = null;
        }
        if (!$role) {
            ResponseHelper::error('Role not found in this organization', 404);
        }
        if ($role->role_key === 'super_admin' && $scopeType !== 'tenant') {
            ResponseHelper::error('Super Admin invitations must be organization-wide', 422);
        }
        if ($scopeType === 'branch' && !$this->userModel->getBranchById($scopeId, $context['tenant_id'])) {
            ResponseHelper::error('Branch scope is not part of this organization', 404);
        }
        if ($scopeType === 'region' && !$this->userModel->getRegionById($scopeId, $context['tenant_id'])) {
            ResponseHelper::error('Region scope is not part of this organization', 404);
        }

        $existingUsers = $this->userModel->getUsersByEmail($email, $context['tenant_id']);
        if (!empty($existingUsers)) {
            $targetUser = $existingUsers[0];
            try {
                $assignmentId = $this->getRolePermissionService()->assignRole(
                    $context['tenant_id'],
                    $context['user_id'],
                    (int) $context['assignment']->assignment_id,
                    $this->userModel->getPublicUserId($targetUser->user_id ?? $targetUser->id),
                    (int) $role->role_id,
                    $scopeType,
                    $scopeId
                );
                ResponseHelper::success('Existing organization user assigned to the role', [
                    'assignment_id' => $assignmentId,
                    'role' => $role->role_key,
                    'scope_type' => $scopeType,
                    'scope_id' => $scopeId
                ]);
            } catch (InvalidArgumentException $e) {
                ResponseHelper::error($e->getMessage(), 422);
            } catch (DomainException $e) {
                ResponseHelper::error($e->getMessage(), 403);
            }
            return;
        }

        $token = $this->userModel->generateToken();
        $branchId = $scopeType === 'branch' ? $scopeId : null;
        if (!$this->userModel->createInvitation(
            $context['tenant_id'],
            $email,
            $role->role_key,
            $token,
            $branchId,
            (int) $role->role_id,
            $scopeType,
            $scopeId
        )) {
            ResponseHelper::error('Unable to create role invitation', 500);
        }

        $tenant = $this->userModel->getTenantById($context['tenant_id']);
        $organizationName = $tenant->name ?? 'Gatherly';
        $frontendUrl = getenv('FRONTEND_URL') ?: ($_ENV['FRONTEND_URL'] ?? (defined('FRONTEND_URL') ? FRONTEND_URL : null));
        if (!$frontendUrl) {
            $frontendUrl = $_SERVER['HTTP_ORIGIN'] ?? 'http://localhost:5173';
        }
        $inviteLink = rtrim($frontendUrl, '/') . '/accept-invitation?token=' . $token;
        $emailSent = false;
        $templateFile = APPROOT . '/controllers/emails/invite_email.php';
        if (file_exists($templateFile)) {
            $message = file_get_contents($templateFile);
            $replacements = [
                'FIRST_NAME' => trim((string) ($data['first_name'] ?? 'Church Team Member')),
                'ORGANIZATION_NAME' => $organizationName,
                'ROLE_NAME' => $role->name,
                'INVITE_LINK' => $inviteLink,
                'YEAR' => date('Y'),
                'SITE_ADDR' => $frontendUrl,
                'EMAIL' => $email
            ];
            foreach ($replacements as $key => $value) {
                $message = str_replace('{' . $key . '}', $value, $message);
            }
            $emailSent = $this->sendHtmlEmailWithAttachment(
                $email,
                'Invitation to join ' . $organizationName . ' on Gatherly',
                $message
            ) === true;
        }

        ResponseHelper::success('Role invitation created successfully', [
            'email' => $email,
            'role' => $role->role_key,
            'role_name' => $role->name,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'email_sent' => $emailSent
        ], 201);
    }

    /**
     * POST /roles/permissions
     * { role_id, permissions: string[] }
     */
    public function permissions()
    {
        $context = $this->requireChurchSuperAdmin();
        $data = $this->getData();
        $roleId = filter_var($data['role_id'] ?? null, FILTER_VALIDATE_INT);
        $permissions = $data['permissions'] ?? null;
        if (!$roleId || $roleId < 1 || !is_array($permissions)) {
            ResponseHelper::error('A valid role_id and permissions array are required', 422);
        }

        try {
            $this->getRolePermissionService()->updateRolePermissions(
                $context['tenant_id'],
                $context['user_id'],
                (int) $context['assignment']->assignment_id,
                (int) $roleId,
                $permissions
            );
            ResponseHelper::success('Role permissions updated successfully');
        } catch (InvalidArgumentException $e) {
            ResponseHelper::error($e->getMessage(), 422);
        } catch (DomainException $e) {
            ResponseHelper::error($e->getMessage(), 403);
        } catch (Throwable $e) {
            error_log('Tenant role permission update failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to update role permissions', 500);
        }
    }

    /**
     * POST /roles/assign
     * { target_user_id, role_id, scope_type?, scope_id? }
     */
    public function assign()
    {
        $context = $this->requireChurchSuperAdmin();
        $data = $this->getData();
        $targetUserId = trim((string) ($data['target_user_id'] ?? ''));
        $roleId = filter_var($data['role_id'] ?? null, FILTER_VALIDATE_INT);
        $scopeType = (string) ($data['scope_type'] ?? 'tenant');
        $scopeId = trim((string) ($data['scope_id'] ?? ''));

        if ($targetUserId === '' || !$roleId || $roleId < 1) {
            ResponseHelper::error('target_user_id and a valid role_id are required', 422);
        }

        try {
            $assignmentId = $this->getRolePermissionService()->assignRole(
                $context['tenant_id'],
                $context['user_id'],
                (int) $context['assignment']->assignment_id,
                $targetUserId,
                (int) $roleId,
                $scopeType,
                $scopeId
            );
            ResponseHelper::success('Role assigned successfully', [
                'assignment_id' => $assignmentId,
                'assignments' => $this->getRolePermissionService()->getUserAssignments($context['tenant_id'], $targetUserId)
            ], 201);
        } catch (InvalidArgumentException $e) {
            ResponseHelper::error($e->getMessage(), 422);
        } catch (DomainException $e) {
            ResponseHelper::error($e->getMessage(), 403);
        } catch (Throwable $e) {
            error_log('Tenant role assignment failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to assign role', 500);
        }
    }

    /**
     * POST /roles/remove
     * { target_user_id, assignment_id }
     */
    public function remove()
    {
        $context = $this->requireChurchSuperAdmin();
        $data = $this->getData();
        $targetUserId = trim((string) ($data['target_user_id'] ?? ''));
        $assignmentId = filter_var($data['assignment_id'] ?? null, FILTER_VALIDATE_INT);
        if ($targetUserId === '' || !$assignmentId || $assignmentId < 1) {
            ResponseHelper::error('target_user_id and a valid assignment_id are required', 422);
        }

        try {
            $removed = $this->getRolePermissionService()->revokeRole(
                $context['tenant_id'],
                $context['user_id'],
                (int) $context['assignment']->assignment_id,
                $targetUserId,
                (int) $assignmentId
            );
            if (!$removed) {
                ResponseHelper::error('Role assignment not found', 404);
            }
            ResponseHelper::success('Role assignment revoked successfully', [
                'assignments' => $this->getRolePermissionService()->getUserAssignments($context['tenant_id'], $targetUserId)
            ]);
        } catch (DomainException $e) {
            ResponseHelper::error($e->getMessage(), 403);
        } catch (Throwable $e) {
            error_log('Tenant role revocation failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to revoke role assignment', 500);
        }
    }
}
