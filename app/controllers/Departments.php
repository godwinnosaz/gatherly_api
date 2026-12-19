<?php

class Departments extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    private function requireTenantDepartmentManager(): void
    {
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Department management requires an organization-wide role assignment', 403);
        }
    }

    /**
     * GET /departments
     * Returns all departments for the authenticated user’s organization.
     */
    public function index()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('departments.view');
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Department listings currently require an organization-wide role assignment', 403);
        }
        $departments = $this->userModel->getDepartmentsByTenant($userData->tenant_id);
        ResponseHelper::success('Departments retrieved successfully', $departments);
    }

    /**
     * POST /departments/create
     * Body:
     * {
     *   "name": "Choir",
     *   "description": "Music and worship team",
     *   "leader_id": 1,
     *   "status": "active"
     * }
     */
    public function create()
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        $this->authorizeAction('departments.manage');
        $this->requireTenantDepartmentManager();
        $data = $this->getData();

        $data['name'] = trim((string)($data['name'] ?? ''));
        if ($data['name'] === '') {
            ResponseHelper::error('Department name is required', 400);
        }
        if ($this->userModel->getDepartmentByName($userData->tenant_id, $data['name'])) {
            ResponseHelper::error('A department with this name already exists', 409);
        }

        if (!empty($data['leader_id']) && !$this->userModel->getMemberById($data['leader_id'], $userData->tenant_id)) {
            ResponseHelper::error('Department leader not found', 404);
        }
        if (isset($data['status']) && !in_array($data['status'], ['active', 'inactive'], true)) {
            ResponseHelper::error('Department status must be active or inactive', 422);
        }
        $data['user_id'] = $userData->user_id ?? $userData->id;

        $departmentId = $this->userModel->createDepartmentRecord($userData->tenant_id, $data);
        if ($departmentId) {
            $newDepartment = $this->userModel->getDepartmentById($departmentId, $userData->tenant_id);
            ResponseHelper::success('Department created successfully', $newDepartment, 201);
        } else {
            ResponseHelper::error('Failed to create department', 500);
        }
    }

    /**
     * GET /departments/show/{id}
     * Returns one department.
     */
    public function show($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('departments.view');
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Department details currently require an organization-wide role assignment', 403);
        }
        if (!$id) {
            ResponseHelper::error('Department ID is required', 400);
        }

        $department = $this->userModel->getDepartmentById($id, $userData->tenant_id);
        if ($department) {
            ResponseHelper::success('Department retrieved successfully', $department);
        } else {
            ResponseHelper::error('Department not found or access denied', 404);
        }
    }

    /**
     * POST /departments/update/{id}
     * Body:
     * {
     *   "name": "Media",
     *   "description": "Media and technical unit",
     *   "leader_id": 2,
     *   "status": "active"
     * }
     */
    public function update($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        $this->authorizeAction('departments.manage');
        $this->requireTenantDepartmentManager();
        $this->requireTenantDepartmentManager();
        if (!$id) {
            ResponseHelper::error('Department ID is required', 400);
        }

        $data = $this->getData();
        $data['name'] = trim((string)($data['name'] ?? ''));
        if ($data['name'] === '') {
            ResponseHelper::error('Department name is required', 400);
        }
        if (isset($data['status']) && !in_array($data['status'], ['active', 'inactive'], true)) {
            ResponseHelper::error('Department status must be active or inactive', 422);
        }

        if (!empty($data['leader_id']) && !$this->userModel->getMemberById($data['leader_id'], $userData->tenant_id)) {
            ResponseHelper::error('Department leader not found', 404);
        }

        // Verify it belongs to active tenant first
        $existing = $this->userModel->getDepartmentById($id, $userData->tenant_id);
        //  print(json_encode($existing)); exit;
        if (!$existing) {
            ResponseHelper::error('Department not found or access denied', 404);
        }
        if ($this->userModel->getDepartmentByName($userData->tenant_id, $data['name'], $id)) {
            ResponseHelper::error('A department with this name already exists', 409);
        }

        if ($this->userModel->updateDepartmentRecord($id, $userData->tenant_id, $data)) {
            $updated = $this->userModel->getDepartmentById($id, $userData->tenant_id);
            ResponseHelper::success('Department updated successfully', $updated);
        } else {
            ResponseHelper::error('Failed to update department', 500);
        }
    }

    /**
     * POST /departments/delete/{id}
     * Soft delete or set status to inactive.
     */
    public function delete($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        $this->authorizeAction('departments.manage');
        $this->requireTenantDepartmentManager();
        if (!$id) {
            ResponseHelper::error('Department ID is required', 400);
        }

        // Verify it belongs to active tenant first
        $existing = $this->userModel->getDepartmentById($id, $userData->tenant_id);
        if (!$existing) {
            ResponseHelper::error('Department not found or access denied', 404);
        }

        if ($this->userModel->deleteDepartmentRecord($id, $userData->tenant_id)) {
            ResponseHelper::success('Department marked as inactive successfully');
        } else {
            ResponseHelper::error('Failed to delete department', 500);
        }
    }

    /**
     * GET /departments/members/{id}
     * Returns all members assigned to the department.
     */
    public function members($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('departments.view');
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Department member listings currently require an organization-wide role assignment', 403);
        }
        if (!$id) {
            ResponseHelper::error('Department ID is required', 400);
        }
        $dept = $this->userModel->getDepartmentById($id, $userData->tenant_id);
        if (!$dept) {
            ResponseHelper::error('Department not found or access denied', 404);
        }
        ResponseHelper::success('Department members retrieved successfully', $this->userModel->getMembersByDepartment($id, $userData->tenant_id));
    }

    /**
     * POST /departments/assign-member/{id} or POST /departments/assignMember/{id}
     */
    public function assignMember($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        if (!$id) {
            ResponseHelper::error('Department ID is required', 400);
        }
        if (!$this->userModel->getDepartmentById($id, $userData->tenant_id)) {
            ResponseHelper::error('Department not found or access denied', 404);
        }
        $data = $this->getData();
        $memberId = trim((string)($data['member_id'] ?? ''));
        if ($memberId === '') {
            ResponseHelper::error('Member ID is required', 422);
        }
        if (!$this->userModel->getMemberById($memberId, $userData->tenant_id)) {
            ResponseHelper::error('Member not found or access denied', 404);
        }
        $this->authorizeAction('departments.manage');
        $this->requireTenantDepartmentManager();
        $this->requireTenantDepartmentManager();
        $role = trim((string)($data['role'] ?? 'member')) ?: 'member';
        if (!$this->userModel->assignMemberToDepartment($memberId, $userData->tenant_id, $id, $role)) {
            ResponseHelper::error('Failed to assign member to department', 400);
        }
        ResponseHelper::success('Member assigned to department successfully');
    }

    /**
     * POST /departments/remove-member/{id} or POST /departments/removeMember/{id}
     */
    public function removeMember($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        if (!$id) {
            ResponseHelper::error('Department ID is required', 400);
        }
        if (!$this->userModel->getDepartmentById($id, $userData->tenant_id)) {
            ResponseHelper::error('Department not found or access denied', 404);
        }
        $data = $this->getData();
        $memberId = trim((string)($data['member_id'] ?? ''));
        if ($memberId === '') {
            ResponseHelper::error('Member ID is required', 422);
        }
        if (!$this->userModel->getMemberById($memberId, $userData->tenant_id)) {
            ResponseHelper::error('Member not found or access denied', 404);
        }
        $this->authorizeAction('departments.manage');
        $this->requireTenantDepartmentManager();
        $this->requireTenantDepartmentManager();
        if (!$this->userModel->removeMemberFromDepartment($memberId, $userData->tenant_id, $id)) {
            ResponseHelper::error('Failed to remove member from department', 400);
        }
        ResponseHelper::success('Member removed from department successfully');
    }
}
