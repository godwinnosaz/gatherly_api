<?php

class Regions extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * GET /api/regions/
     * List all regions authorized for the caller.
     */
    public function index()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('regions.view');

        if (Authorization::canAccessAllTenantBranches($userData->role)) {
            // Headquarters administrators see all active regions in tenant
            $regions = $this->userModel->getRegionsByTenant($userData->tenant_id);
        } else {
            // Regional supervisors see only their assigned regions
            $userId = $userData->user_id ?? $userData->id;
            $regions = $this->userModel->getUserAssignedRegions($userId, $userData->tenant_id);
        }

        ResponseHelper::success('Regions retrieved successfully', $regions);
    }

    /**
     * GET /api/regions/show/{regionId}
     * Get details, branches, and supervisors for a specific region.
     */
    public function show($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Region ID is required', 400);
        }

        $userId = $userData->user_id ?? $userData->id;
        if (!$this->userModel->userCanAccessRegion($userId, $userData->tenant_id, $userData->role, $id)) {
            ResponseHelper::error('Region not found or access denied', 404);
        }

        $region = $this->userModel->getRegionById($id, $userData->tenant_id);
        if (!$region) {
            ResponseHelper::error('Region not found or access denied', 404);
        }

        $branches = $this->userModel->getBranchesByRegion($id, $userData->tenant_id);
        $supervisors = $this->userModel->getRegionalSupervisors($id, $userData->tenant_id);

        $payload = (array)$region;
        $payload['branches'] = $branches;
        $payload['supervisors'] = $supervisors;

        ResponseHelper::success('Region details retrieved successfully', $payload);
    }

    /**
     * POST /api/regions/
     * Create a new region under the parent organization.
     */
    public function create()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('regions.manage');
        $data = $this->getData();

        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            ResponseHelper::error('Region name is required', 422);
        }

        $existing = $this->userModel->getRegionByName($userData->tenant_id, $name);
        if ($existing) {
            ResponseHelper::error('A region with this name already exists in your organization', 409);
        }

        $regionData = [
            'region_id' => 'reg_' . bin2hex(random_bytes(10)),
            'name' => $name,
            'code' => trim((string)($data['code'] ?? '')) ?: null,
            'description' => trim((string)($data['description'] ?? '')) ?: null,
        ];

        $created = $this->userModel->createRegion($userData->tenant_id, $regionData);
        if (!$created) {
            ResponseHelper::error('Failed to create region', 500);
        }

        // If branches were passed, assign them to the newly created region
        if (!empty($data['branch_ids']) && is_array($data['branch_ids'])) {
            foreach ($data['branch_ids'] as $bId) {
                if ($this->userModel->getBranchById($bId, $userData->tenant_id, true)) {
                    $this->userModel->assignBranchToRegion($userData->tenant_id, $bId, $regionData['region_id']);
                }
            }
        }

        ResponseHelper::success('Region created successfully', $this->userModel->getRegionById($regionData['region_id'], $userData->tenant_id), 201);
    }

    /**
     * POST /api/regions/update/{regionId}
     * Update region metadata.
     */
    public function update($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Region ID is required', 400);
        }
        $this->authorizeAction('regions.manage');

        $existing = $this->userModel->getRegionById($id, $userData->tenant_id, true);
        if (!$existing) {
            ResponseHelper::error('Region not found or access denied', 404);
        }

        $data = $this->getData();
        $name = trim((string)($data['name'] ?? $existing->name));
        if ($name === '') {
            ResponseHelper::error('Region name is required', 422);
        }

        if (strtolower($name) !== strtolower($existing->name)) {
            $duplicate = $this->userModel->getRegionByName($userData->tenant_id, $name);
            if ($duplicate && $duplicate->region_id !== $id) {
                ResponseHelper::error('A region with this name already exists in your organization', 409);
            }
        }

        $status = $data['status'] ?? $existing->status;
        if (!in_array($status, ['active', 'archived'], true)) {
            $status = 'active';
        }

        $updateData = [
            'name' => $name,
            'code' => trim((string)($data['code'] ?? $existing->code)) ?: null,
            'description' => trim((string)($data['description'] ?? $existing->description)) ?: null,
            'status' => $status
        ];

        if (!$this->userModel->updateRegion($id, $userData->tenant_id, $updateData)) {
            ResponseHelper::error('Failed to update region', 500);
        }

        ResponseHelper::success('Region updated successfully', $this->userModel->getRegionById($id, $userData->tenant_id, true));
    }

    /**
     * POST /api/regions/delete/{regionId}
     * Safe archival: decouples branches (SET region_id = NULL) and archives region record.
     */
    public function delete($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Region ID is required', 400);
        }
        $this->authorizeAction('regions.manage');

        $existing = $this->userModel->getRegionById($id, $userData->tenant_id, true);
        if (!$existing) {
            ResponseHelper::error('Region not found or access denied', 404);
        }

        if (!$this->userModel->archiveRegion($id, $userData->tenant_id)) {
            ResponseHelper::error('Failed to archive region', 500);
        }

        ResponseHelper::success('Region archived successfully. All assigned branches have been safely moved to unassigned status without data loss.');
    }

    /**
     * POST /api/regions/assign-branches/{regionId}
     * Assign or move branches to this region.
     */
    public function assignBranches($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Region ID is required', 400);
        }
        $this->authorizeAction('regions.manage');

        $region = $this->userModel->getRegionById($id, $userData->tenant_id);
        if (!$region) {
            ResponseHelper::error('Region not found or access denied', 404);
        }

        $data = $this->getData();
        $branchIds = $data['branch_ids'] ?? [];
        if (!is_array($branchIds) || empty($branchIds)) {
            ResponseHelper::error('Branch IDs array is required', 422);
        }

        // Strictly verify that every branch belongs to this organization
        foreach ($branchIds as $bId) {
            $branch = $this->userModel->getBranchById($bId, $userData->tenant_id, true);
            if (!$branch) {
                ResponseHelper::error("Branch '{$bId}' not found or access denied", 400);
            }
        }

        foreach ($branchIds as $bId) {
            $this->userModel->assignBranchToRegion($userData->tenant_id, $bId, $region->region_id);
        }

        ResponseHelper::success('Branches assigned to region successfully');
    }

    /**
     * POST /api/regions/remove-branch/{regionId}
     * Remove branch from region (sets region_id = NULL; does NOT delete branch).
     */
    public function removeBranch($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Region ID is required', 400);
        }
        $this->authorizeAction('regions.manage');

        $region = $this->userModel->getRegionById($id, $userData->tenant_id);
        if (!$region) {
            ResponseHelper::error('Region not found or access denied', 404);
        }

        $data = $this->getData();
        $branchId = trim((string)($data['branch_id'] ?? ''));
        if ($branchId === '') {
            ResponseHelper::error('Branch ID is required', 422);
        }

        $branch = $this->userModel->getBranchById($branchId, $userData->tenant_id, true);
        if (!$branch) {
            ResponseHelper::error('Branch not found or access denied', 404);
        }
        if (($branch->region_id ?? null) !== $region->region_id) {
            ResponseHelper::error('Branch is not assigned to this region', 409);
        }

        if (!$this->userModel->assignBranchToRegion($userData->tenant_id, $branchId, null)) {
            ResponseHelper::error('Failed to remove branch from region', 500);
        }
        ResponseHelper::success('Branch removed from region successfully and moved to unassigned status.');
    }

    /**
     * GET /api/regions/supervisors/{regionId}
     */
    public function supervisors($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Region ID is required', 400);
        }
        $userId = $userData->user_id ?? $userData->id;
        if (!$this->userModel->userCanAccessRegion($userId, $userData->tenant_id, $userData->role, $id)) {
            ResponseHelper::error('Region not found or access denied', 404);
        }

        $supervisors = $this->userModel->getRegionalSupervisors($id, $userData->tenant_id);
        ResponseHelper::success('Regional supervisors retrieved successfully', $supervisors);
    }

    /**
     * POST /api/regions/assign-supervisor/{regionId}
     */
    public function assignSupervisor($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Region ID is required', 400);
        }
        $this->authorizeAction('regions.assign_supervisor');

        $region = $this->userModel->getRegionById($id, $userData->tenant_id);
        if (!$region) {
            ResponseHelper::error('Region not found or access denied', 404);
        }

        $data = $this->getData();
        $targetUserId = trim((string)($data['user_id'] ?? ''));
        if ($targetUserId === '') {
            ResponseHelper::error('User ID is required', 422);
        }

        $targetUser = $this->userModel->findOrResolveUserInTenant($targetUserId, $userData->tenant_id);
        if (!$targetUser) {
            ResponseHelper::error('User or member not found in this organization', 404);
        }

        $role = trim((string)($data['role'] ?? 'regional_supervisor'));
        if ($role !== 'regional_supervisor') {
            ResponseHelper::error('Invalid regional supervisor role', 422);
        }
        if (!$this->userModel->assignUserToRegion($targetUser->user_id, $userData->tenant_id, $region->region_id, $role)) {
            ResponseHelper::error('Failed to assign regional supervisor', 500);
        }

        ResponseHelper::success('Regional supervisor assigned successfully');
    }

    /**
     * POST /api/regions/revoke-supervisor/{regionId}
     */
    public function revokeSupervisor($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Region ID is required', 400);
        }
        $this->authorizeAction('regions.assign_supervisor');

        $data = $this->getData();
        $targetUserId = trim((string)($data['user_id'] ?? ''));
        if ($targetUserId === '') {
            ResponseHelper::error('User ID is required', 422);
        }

        if (!$this->userModel->revokeUserFromRegion($targetUserId, $userData->tenant_id, $id)) {
            ResponseHelper::error('Failed to revoke regional supervisor', 500);
        }

        ResponseHelper::success('Regional supervisor revoked successfully');
    }

    /**
     * GET /api/regions/summary/{regionId}
     * Regional report: aggregates branches and member metrics for permitted regions.
     */
    public function summary($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Region ID is required', 400);
        }
        $userId = $userData->user_id ?? $userData->id;
        if (!$this->userModel->userCanAccessRegion($userId, $userData->tenant_id, $userData->role, $id)) {
            ResponseHelper::error('Region not found or access denied', 404);
        }

        $region = $this->userModel->getRegionById($id, $userData->tenant_id);
        if (!$region) {
            ResponseHelper::error('Region not found or access denied', 404);
        }

        $branches = $this->userModel->getBranchesByRegion($id, $userData->tenant_id);
        $branchSummaries = [];
        $totalMembers = 0;

        foreach ($branches as $branch) {
            $bId = $branch->branch_id;
            $memberCount = count($this->userModel->getMembersByBranch($bId, $userData->tenant_id));
            $totalMembers += $memberCount;
            $branchSummaries[] = [
                'branch_id' => $bId,
                'name' => $branch->name,
                'slug' => $branch->slug,
                'location' => $branch->location,
                'member_count' => $memberCount,
                'status' => $branch->status
            ];
        }

        ResponseHelper::success('Regional summary report retrieved successfully', [
            'region_id' => $region->region_id,
            'name' => $region->name,
            'code' => $region->code,
            'total_branches' => count($branches),
            'total_members' => $totalMembers,
            'branches' => $branchSummaries
        ]);
    }
}
