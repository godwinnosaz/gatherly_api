<?php

class Branches extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    public function index()
    {
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            return $this->create();
        }
        $userData = $this->RouteProtecion();
        $this->authorizeAction('branches.view');

        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : null;
        $limit = isset($_GET['limit']) ? min(250, max(1, (int)$_GET['limit'])) : null;
        $search = isset($_GET['search']) ? trim((string)$_GET['search']) : null;
        $regionId = isset($_GET['region_id']) ? trim((string)$_GET['region_id']) : null;
        $status = isset($_GET['status']) ? trim((string)$_GET['status']) : null;

        $authContext = $this->getAuthenticatedContext();
        $includeInactive = in_array($status, ['inactive', 'all'], true)
            && ($authContext['assignment']->scope_type ?? null) === 'tenant'
            && $this->getRolePermissionService()->hasPermission($authContext['assignment'], 'branches.manage');
        $accessibleBranches = $includeInactive
            ? $this->userModel->getBranchesByTenant($userData->tenant_id, true)
            : $this->getAccessibleBranches();

        // Deduplicate accessible branches by branch_id or normalized name
        $dedupedBranches = [];
        $seenKeys = [];
        foreach ($accessibleBranches ?: [] as $b) {
            $bId = is_object($b) ? ($b->branch_id ?? $b->id ?? null) : ($b['branch_id'] ?? $b['id'] ?? null);
            $bName = strtolower(trim(is_object($b) ? ($b->name ?? '') : ($b['name'] ?? '')));
            $bKey = !empty($bId) ? (string)$bId : $bName;
            if (!empty($bName) && isset($seenKeys[$bName])) {
                continue;
            }
            if (!empty($bKey) && isset($seenKeys[$bKey])) {
                continue;
            }
            if (!empty($bKey)) $seenKeys[$bKey] = true;
            if (!empty($bName)) $seenKeys[$bName] = true;
            $dedupedBranches[] = $b;
        }

        $filtered = array_values(array_filter($dedupedBranches, function ($b) use ($regionId, $search, $status) {
            $bRegion = is_object($b) ? ($b->region_id ?? null) : ($b['region_id'] ?? null);
            $bName = is_object($b) ? ($b->name ?? '') : ($b['name'] ?? '');
            $bStatus = is_object($b) ? ($b->status ?? 'active') : ($b['status'] ?? 'active');

            if ($regionId !== null && $regionId !== '') {
                if ($regionId === 'unassigned' && !empty($bRegion)) {
                    return false;
                }
                if ($regionId !== 'unassigned' && $bRegion !== $regionId) {
                    return false;
                }
            }

            if ($status !== null && $status !== '' && $status !== 'all' && $bStatus !== $status) {
                return false;
            }

            if ($search !== null && $search !== '') {
                $needle = strtolower($search);
                $haystack = strtolower($bName);
                if (strpos($haystack, $needle) === false) {
                    return false;
                }
            }

            return true;
        }));

        if ($page !== null || $limit !== null) {
            $effectiveLimit = $limit ?: 20;
            $effectivePage = $page ?: 1;
            $total = count($filtered);
            $offset = ($effectivePage - 1) * $effectiveLimit;
            $paged = array_slice($filtered, $offset, $effectiveLimit);

            ResponseHelper::success('Branches retrieved successfully', $paged, 200, [
                'pagination' => [
                    'total' => $total,
                    'page' => $effectivePage,
                    'limit' => $effectiveLimit,
                    'pages' => ceil($total / $effectiveLimit) ?: 1,
                ]
            ]);
        }

        ResponseHelper::success('Branches retrieved successfully', $filtered);
    }

    public function create()
    {
        $userData = $this->RouteProtecion();
        $authContext = $this->getAuthenticatedContext();
        if (($authContext['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Only an organization-wide role can create branches', 403);
        }
        $this->authorizeAction('branches.manage');

        // Centralized subscription & plan entitlement enforcement
        $this->requireActiveSubscription('branches.create');

        $data = $this->getData();

        $name = trim((string)($data['name'] ?? ''));
        $rawSlug = trim((string)($data['slug'] ?? ''));
        if ($rawSlug === '' && $name !== '') {
            $rawSlug = preg_replace('/[^a-z0-9]+/i', '-', strtolower($name));
        }
        $slug = strtolower(trim($rawSlug, '-'));

        if ($name === '') {
            ResponseHelper::error('Branch name is required', 422);
        }
        if ($slug === '') {
            ResponseHelper::error('Branch slug is required', 422);
        }
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            ResponseHelper::error('Branch slug must contain only lowercase letters, numbers, and hyphens', 422);
        }

        $existingBranch = $this->userModel->getBranchBySlug($userData->tenant_id, $slug);
        if ($existingBranch) {
            ResponseHelper::error('A branch with this slug already exists', 409);
        }

        $regionId = !empty($data['region_id']) ? trim((string)$data['region_id']) : null;
        if ($regionId !== null) {
            $region = $this->userModel->getRegionById($regionId, $userData->tenant_id);
            if (!$region) {
                ResponseHelper::error('Region not found in this organization', 404);
            }
        }

        $branchData = [
            'branch_id' => $this->generateUniqueId(),
            'tenant_id' => $userData->tenant_id,
            'region_id' => $regionId,
            'name' => $name,
            'slug' => $slug,
            'address' => trim((string)($data['address'] ?? '')) ?: null,
            'location' => trim((string)($data['location'] ?? '')) ?: null,
            'status' => 'active'
        ];

        if (!$this->userModel->createBranch($userData->tenant_id, $branchData)) {
            ResponseHelper::error('Failed to create branch', 500);
        }

        // Auto-assign the branch creator as the branch head (manager)
        $creatorUserId = $userData->user_id ?? $userData->id;
        if ($creatorUserId) {
            $this->userModel->assignUserToBranch($creatorUserId, $userData->tenant_id, $branchData['branch_id'], 'manager');
        }

        $branch = $this->userModel->getBranchById($branchData['branch_id'], $userData->tenant_id);
        if (!$branch) {
            $branch = (object) array_merge($branchData, ['tenant_id' => $userData->tenant_id]);
        }

        // Return branch details with creator/head info readily available
        $branchResponse = (object) array_merge((array) $branch, [
            'head' => (object) [
                'user_id' => $creatorUserId,
                'name' => $userData->name ?? null,
                'email' => $userData->email ?? null,
                'role' => $userData->role ?? null,
                'scope' => 'manager'
            ],
            'users' => $this->userModel->getUsersByBranch($branchData['branch_id'], $userData->tenant_id)
        ]);

        ResponseHelper::success('Branch created successfully', $branchResponse, 201);
    }

    public function show($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('branches.view');
        if (!$id) {
            ResponseHelper::error('Branch ID is required', 400);
        }

        $branch = $this->requireBranchAccess((string) $id);
        if (!$branch) {
            ResponseHelper::error('Branch not found or access denied', 404);
        }
        ResponseHelper::success('Branch retrieved successfully', $branch);
    }

    public function update($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        if (!$id) {
            ResponseHelper::error('Branch ID is required', 400);
        }
        $existing = $this->userModel->getBranchById($id, $userData->tenant_id, true);
        if (!$existing) {
            ResponseHelper::error('Branch not found or access denied', 404);
        }
        $authContext = $this->getAuthenticatedContext();
        $hasBranchAccess = ($existing->status ?? 'active') === 'inactive'
            ? (($authContext['assignment']->scope_type ?? null) === 'tenant'
                && $this->getRolePermissionService()->hasPermission($authContext['assignment'], 'branches.manage'))
            : $this->getRolePermissionService()->canAccessBranch($authContext['assignment'], (string) $id);
        if (!$hasBranchAccess) {
            ResponseHelper::error('Branch not found or access denied', 403);
        }
        $this->authorizeAction('branches.manage');

        $data = $this->getData();
        $name = trim((string)($data['name'] ?? $existing->name));
        $rawSlug = trim((string)($data['slug'] ?? $existing->slug));
        if ($rawSlug === '' && $name !== '') {
            $rawSlug = preg_replace('/[^a-z0-9]+/i', '-', strtolower($name));
        }
        $slug = strtolower(trim($rawSlug, '-'));

        if ($name === '') {
            ResponseHelper::error('Branch name is required', 422);
        }
        if ($slug === '') {
            ResponseHelper::error('Branch slug is required', 422);
        }
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            ResponseHelper::error('Branch slug must contain only lowercase letters, numbers, and hyphens', 422);
        }

        if ($slug !== $existing->slug) {
            $duplicate = $this->userModel->getBranchBySlug($userData->tenant_id, $slug);
            if ($duplicate && $duplicate->branch_id !== $id) {
                ResponseHelper::error('A branch with this slug already exists', 409);
            }
        }

        $updatePayload = [
            'name' => $name,
            'slug' => $slug,
            'address' => trim((string)($data['address'] ?? '')) ?: null,
            'location' => trim((string)($data['location'] ?? '')) ?: null,
            'status' => ($data['status'] ?? $existing->status) === 'inactive' ? 'inactive' : 'active'
        ];

        if (array_key_exists('region_id', $data)) {
            $targetRegionId = !empty($data['region_id']) ? trim((string)$data['region_id']) : null;
            if ($targetRegionId !== null) {
                $region = $this->userModel->getRegionById($targetRegionId, $userData->tenant_id);
                if (!$region) {
                    ResponseHelper::error('Region not found in this organization', 404);
                }
            }
            $updatePayload['region_id'] = $targetRegionId;
        }

        if (!$this->userModel->updateBranch($id, $userData->tenant_id, $updatePayload)) {
            ResponseHelper::error('Failed to update branch', 500);
        }

        ResponseHelper::success('Branch updated successfully', $this->userModel->getBranchById($id, $userData->tenant_id, true));
    }

    public function delete($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        if (!$id) {
            ResponseHelper::error('Branch ID is required', 400);
        }
        $authContext = $this->getAuthenticatedContext();
        if (($authContext['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Only an organization-wide role can deactivate or archive branches.', 403);
        }
        if (!$this->userModel->getBranchById($id, $userData->tenant_id, true)) {
            ResponseHelper::error('Branch not found or access denied', 404);
        }
        $this->authorizeAction('branches.manage');
        if (!$this->userModel->deactivateBranch($id, $userData->tenant_id)) {
            ResponseHelper::error('Failed to deactivate branch', 500);
        }
        ResponseHelper::success('Branch deactivated successfully');
    }

    public function users($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Branch ID is required', 400);
        }
        $this->authorizeAction('branches.view');
        $this->requireBranchAccess((string) $id);
        $users = $this->userModel->getUsersByBranch($id, $userData->tenant_id);
        ResponseHelper::success('Branch users retrieved successfully', $users);
    }

    public function assignUser($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Branch ID is required', 400);
        }
        if (!$this->userModel->getBranchById($id, $userData->tenant_id, true)) {
            ResponseHelper::error('Branch not found or access denied', 404);
        }
        $this->requireBranchAccess($id);
        $data = $this->getData();
        $targetUserId = trim((string)($data['user_id'] ?? ''));
        if ($targetUserId === '') {
            ResponseHelper::error('User ID is required', 422);
        }
        if (!$this->userModel->getAuthenticatedUser($targetUserId, $userData->tenant_id)) {
            ResponseHelper::error('User not found or access denied', 404);
        }
        $this->authorizeAction('branches.assign');
        if (!$this->userModel->assignUserToBranch($targetUserId, $userData->tenant_id, $id, $data['scope'] ?? 'assigned')) {
            ResponseHelper::error('Failed to assign user to branch', 400);
        }
        ResponseHelper::success('User assigned to branch successfully');
    }

    public function removeUser($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Branch ID is required', 400);
        }
        if (!$this->userModel->getBranchById($id, $userData->tenant_id, true)) {
            ResponseHelper::error('Branch not found or access denied', 404);
        }
        $this->requireBranchAccess($id);
        $data = $this->getData();
        $targetUserId = trim((string)($data['user_id'] ?? ''));
        if ($targetUserId === '') {
            ResponseHelper::error('User ID is required', 422);
        }
        if (!$this->userModel->getAuthenticatedUser($targetUserId, $userData->tenant_id)) {
            ResponseHelper::error('User not found or access denied', 404);
        }
        $this->authorizeAction('branches.assign');
        if (!$this->userModel->removeUserFromBranch($targetUserId, $userData->tenant_id, $id)) {
            ResponseHelper::error('Failed to remove user from branch', 400);
        }
        ResponseHelper::success('User removed from branch successfully');
    }

    public function members($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Branch ID is required', 400);
        }
        $this->authorizeAction('branches.view');
        $this->requireBranchAccess((string) $id);
        ResponseHelper::success('Branch members retrieved successfully', $this->userModel->getMembersByBranch($id, $userData->tenant_id));
    }

    public function assignMember($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Branch ID is required', 400);
        }
        if (!$this->userModel->getBranchById($id, $userData->tenant_id, true)) {
            ResponseHelper::error('Branch not found or access denied', 404);
        }
        $this->requireBranchAccess($id);
        $data = $this->getData();
        $memberId = trim((string)($data['member_id'] ?? ''));
        if ($memberId === '') {
            ResponseHelper::error('Member ID is required', 422);
        }
        if (!$this->userModel->getMemberById($memberId, $userData->tenant_id)) {
            ResponseHelper::error('Member not found or access denied', 404);
        }
        $this->authorizeAction('branches.assign');
        if (!$this->userModel->assignMemberToBranch($memberId, $userData->tenant_id, $id, !empty($data['is_primary']))) {
            ResponseHelper::error('Failed to assign member to branch', 400);
        }
        ResponseHelper::success('Member assigned to branch successfully');
    }

    public function removeMember($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!$id) {
            ResponseHelper::error('Branch ID is required', 400);
        }
        if (!$this->userModel->getBranchById($id, $userData->tenant_id, true)) {
            ResponseHelper::error('Branch not found or access denied', 404);
        }
        $this->requireBranchAccess($id);
        $data = $this->getData();
        $memberId = trim((string)($data['member_id'] ?? ''));
        if ($memberId === '') {
            ResponseHelper::error('Member ID is required', 422);
        }
        if (!$this->userModel->getMemberById($memberId, $userData->tenant_id)) {
            ResponseHelper::error('Member not found or access denied', 404);
        }
        $this->authorizeAction('branches.assign');
        if (!$this->userModel->removeMemberFromBranch($memberId, $userData->tenant_id, $id)) {
            ResponseHelper::error('Failed to remove member from branch', 400);
        }
        ResponseHelper::success('Member removed from branch successfully');
    }

    public function overview()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction("network.overview");

        $accessibleBranches = $this->getAccessibleBranches();
        $branchIds = array_map(function ($b) {
            return is_object($b) ? $b->branch_id : $b["branch_id"];
        }, $accessibleBranches ?: []);

        $overview = $this->userModel->getNetworkOverview($userData->tenant_id, $branchIds);
        if (!is_array($overview)) {
            $overview = (array)$overview;
        }

        // Add regional distribution breakdown
        $regions = $this->userModel->getRegionsByTenant($userData->tenant_id);
        $branchesByRegion = [];
        $unassignedCount = 0;
        foreach ($accessibleBranches ?: [] as $b) {
            $rId = is_object($b) ? ($b->region_id ?? null) : ($b['region_id'] ?? null);
            if (empty($rId)) {
                $unassignedCount++;
            } else {
                $branchesByRegion[$rId] = ($branchesByRegion[$rId] ?? 0) + 1;
            }
        }
        $regionalBreakdown = [];
        foreach ($regions as $r) {
            $regionalBreakdown[] = [
                'region_id' => $r->region_id,
                'name' => $r->name,
                'code' => $r->code,
                'branch_count' => $branchesByRegion[$r->region_id] ?? 0
            ];
        }
        $overview['regional_breakdown'] = $regionalBreakdown;
        $overview['unassigned_branches_count'] = $unassignedCount;
        $overview['total_regions_count'] = count($regions);

        ResponseHelper::success("Network overview retrieved successfully", $overview);
    }

    public function directory()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('branches.view');
        $accessibleBranches = $this->getAccessibleBranches();
        $branchIds = array_map(function ($b) {
            return is_object($b) ? $b->branch_id : $b["branch_id"];
        }, $accessibleBranches ?: []);

        $branches = $this->userModel->getBranchesWithAdmins($userData->tenant_id, $branchIds);
        ResponseHelper::success("Fellowships directory retrieved successfully", $branches);
    }

    public function coordinators()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction("coordinators.view");

        $coordinators = $this->userModel->getCoordinatorsByTenant($userData->tenant_id);
        ResponseHelper::success("Coordinators retrieved successfully", $coordinators);
    }

    public function assignCoordinator()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction("coordinators.manage");
        $data = $this->getData();

        $targetUserId = trim((string) ($data["user_id"] ?? ""));
        if ($targetUserId === "") {
            ResponseHelper::error("User ID is required", 422);
        }

        $branchIds = $data["branch_ids"] ?? [];
        if (!is_array($branchIds)) {
            ResponseHelper::error("Branch IDs must be an array", 422);
        }

        if (!$this->userModel->getAuthenticatedUser($targetUserId, $userData->tenant_id)) {
            ResponseHelper::error("User not found or access denied", 404);
        }

        foreach ($branchIds as $bId) {
            if (!$this->userModel->getBranchById($bId, $userData->tenant_id, true)) {
                ResponseHelper::error("Branch '{$bId}' does not belong to this organization", 400);
            }
            $this->requireBranchAccess((string) $bId);
        }

        if (!$this->userModel->assignCoordinatorBranches($targetUserId, $userData->tenant_id, $branchIds)) {
            ResponseHelper::error("Failed to assign coordinator branches", 500);
        }

        ResponseHelper::success("Coordinator assigned successfully");
    }

    public function revokeCoordinator()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction("coordinators.manage");
        $data = $this->getData();

        $targetUserId = trim((string) ($data["user_id"] ?? ""));
        if ($targetUserId === "") {
            ResponseHelper::error("User ID is required", 422);
        }

        if (!$this->userModel->getAuthenticatedUser($targetUserId, $userData->tenant_id)) {
            ResponseHelper::error("User not found or access denied", 404);
        }

        if (!$this->userModel->revokeCoordinator($targetUserId, $userData->tenant_id)) {
            ResponseHelper::error("Failed to revoke coordinator", 500);
        }

        ResponseHelper::success("Coordinator access revoked successfully");
    }

    public function inviteAdmin($id = null)
    {
        $userData = $this->RouteProtecion();
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->role_key ?? null) !== 'super_admin') {
            ResponseHelper::error("Only this church's Super Admin can invite branch administrators", 403);
        }
        $this->requireActiveSubscription();
        $this->authorizeAction("branches.invite_admin");
        $data = $this->getData();

        $branchId = $id ?: ($data["branch_id"] ?? null);
        if (!$branchId) {
            ResponseHelper::error("Branch ID is required", 400);
        }

        $branch = $this->userModel->getBranchById($branchId, $userData->tenant_id, true);
        if (!$branch) {
            ResponseHelper::error("Branch not found or access denied", 404);
        }

        $this->requireBranchAccess((string) $branchId);

        $email = Authorization::normalizeEmail($data["email"] ?? "");
        if ($email === "" || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            ResponseHelper::error("A valid email address is required", 422);
        }

        $existingUsers = $this->userModel->getUsersByEmail($email, $userData->tenant_id);
        if (!empty($existingUsers)) {
            $targetUser = $existingUsers[0];
            $targetUid = $targetUser->user_id ?? $targetUser->id;
            $this->userModel->assignUserToBranch($targetUid, $userData->tenant_id, $branchId, "manager");
            ResponseHelper::success("Existing user assigned as fellowship administrator successfully");
            return;
        }

        $token = method_exists($this->userModel, 'generateToken')
            ? $this->userModel->generateToken()
            : bin2hex(random_bytes(32));
        if (!$this->userModel->createInvitation($userData->tenant_id, $email, "fellowship_admin", $token, $branchId)) {
            ResponseHelper::error("Failed to create invitation", 500);
            return;
        }

        $tenant = $this->userModel->getTenantById($userData->tenant_id);
        $orgName = $tenant ? $tenant->name : "Gatherly";
        $frontendUrl = getenv("FRONTEND_URL") ?: ($_ENV["FRONTEND_URL"] ?? (defined("FRONTEND_URL") ? FRONTEND_URL : null));
        if (!$frontendUrl) {
            $frontendUrl = $_SERVER["HTTP_ORIGIN"] ?? "http://localhost:5173";
        }
        $inviteLink = rtrim($frontendUrl, "/") . "/accept-invitation?token=" . $token;

        $emailSent = false;
        $template_file = APPROOT . "/controllers/emails/invite_email.php";
        if (file_exists($template_file)) {
            $message = file_get_contents($template_file);
            $swap_arr = [
                "FIRST_NAME" => trim((string) ($data["first_name"] ?? "Fellowship Admin")),
                "ORGANIZATION_NAME" => $orgName . " (" . $branch->name . ")",
                "ROLE_NAME" => "Fellowship Administrator",
                "INVITE_LINK" => $inviteLink,
                "YEAR" => date("Y"),
                "SITE_ADDR" => $frontendUrl,
                "EMAIL" => $email
            ];
            foreach ($swap_arr as $key => $value) {
                $message = str_replace("{" . $key . "}", $value, $message);
            }
            $subject = "Invitation to manage " . $branch->name . " - " . $orgName;
            $emailResult = $this->sendHtmlEmailWithAttachment($email, $subject, $message);
            $emailSent = ($emailResult === true);
        }

        ResponseHelper::success("Fellowship administrator invited successfully", [
            "email" => $email,
            "branch_id" => $branchId,
            "role" => "fellowship_admin",
            "email_sent" => $emailSent
        ], 201);
    }

    public function inviteCoordinator()
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        $this->authorizeAction("coordinators.manage");
        $data = $this->getData();

        $email = Authorization::normalizeEmail($data["email"] ?? "");
        if ($email === "" || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            ResponseHelper::error("A valid email address is required", 422);
            return;
        }

        $branchIds = $data["branch_ids"] ?? [];
        if (!is_array($branchIds)) {
            ResponseHelper::error("Branch IDs must be an array", 422);
            return;
        }

        foreach ($branchIds as $bId) {
            if (!$this->userModel->getBranchById($bId, $userData->tenant_id, true)) {
                ResponseHelper::error("Branch '{$bId}' does not belong to this organization", 400);
                return;
            }
            $this->requireBranchAccess((string) $bId);
        }

        // If user already exists in this tenant, promote and assign branches
        $existingUsers = $this->userModel->getUsersByEmail($email, $userData->tenant_id);
        if (!empty($existingUsers)) {
            $targetUser = $existingUsers[0];
            $targetUid = $targetUser->user_id ?? $targetUser->id;
            $this->userModel->saveUserRole($userData->tenant_id, $targetUid, "fellowship_coordinator");
            if (!empty($branchIds)) {
                $this->userModel->assignCoordinatorBranches($targetUid, $userData->tenant_id, $branchIds);
            }
            ResponseHelper::success("Existing user appointed as fellowship coordinator successfully", [
                "user_id" => $targetUid,
                "email" => $email,
                "branch_ids" => $branchIds,
                "role" => "fellowship_coordinator"
            ]);
            return;
        }

        $token = method_exists($this->userModel, 'generateToken')
            ? $this->userModel->generateToken()
            : bin2hex(random_bytes(32));
        if (!$this->userModel->createInvitation($userData->tenant_id, $email, "fellowship_coordinator", $token, null)) {
            ResponseHelper::error("Failed to create invitation", 500);
            return;
        }

        $tenant = $this->userModel->getTenantById($userData->tenant_id);
        $orgName = $tenant ? $tenant->name : "Gatherly";
        $frontendUrl = getenv("FRONTEND_URL") ?: ($_ENV["FRONTEND_URL"] ?? (defined("FRONTEND_URL") ? FRONTEND_URL : null));
        if (!$frontendUrl) {
            $frontendUrl = $_SERVER["HTTP_ORIGIN"] ?? "http://localhost:5173";
        }
        $inviteLink = rtrim($frontendUrl, "/") . "/accept-invitation?token=" . $token;

        $emailSent = false;
        $template_file = APPROOT . "/controllers/emails/invite_email.php";
        if (file_exists($template_file)) {
            $message = file_get_contents($template_file);
            $swap_arr = [
                "FIRST_NAME" => trim((string) ($data["first_name"] ?? "Fellowship Coordinator")),
                "ORGANIZATION_NAME" => $orgName,
                "ROLE_NAME" => "Fellowship Coordinator",
                "INVITE_LINK" => $inviteLink,
                "YEAR" => date("Y"),
                "SITE_ADDR" => $frontendUrl,
                "EMAIL" => $email
            ];
            foreach ($swap_arr as $key => $value) {
                $message = str_replace("{" . $key . "}", $value, $message);
            }
            $subject = "Invitation to coordinate fellowships - " . $orgName;
            $emailResult = $this->sendHtmlEmailWithAttachment($email, $subject, $message);
            $emailSent = ($emailResult === true);
        }

        ResponseHelper::success("Fellowship coordinator invited successfully", [
            "email" => $email,
            "branch_ids" => $branchIds,
            "role" => "fellowship_coordinator",
            "email_sent" => $emailSent
        ], 201);
    }

    public function entitlements()
    {
        $userData = $this->RouteProtecion();
        require_once APPROOT . '/services/EntitlementService.php';
        $entitlementService = new EntitlementService($this->userModel->db ?? null);
        try {
            $entitlements = $entitlementService->getEntitlements($userData->tenant_id);
            ResponseHelper::success('Branch entitlements retrieved successfully', $entitlements);
        } catch (Exception $e) {
            ResponseHelper::error($e->getMessage(), 500);
        }
    }
}
