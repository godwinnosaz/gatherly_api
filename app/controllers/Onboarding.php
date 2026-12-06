<?php

class Onboarding extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    public function status()
    {
        $userData = $this->RouteProtecion();
        try {
            $status = $this->userModel->getOnboardingStatus($userData->tenant_id);
            if ($status === false || $status === null) {
                ResponseHelper::error('Organization not found', 404);
            }
            ResponseHelper::success('Onboarding status retrieved', $status);
        } catch (Throwable $e) {
            $this->databaseFailure('status lookup', $e);
        }
    }

    public function church()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('organization.onboarding.manage');
        $data = $this->getData();
        if (!is_array($data)) {
            ResponseHelper::error('A JSON object is required', 422);
        }
        unset($data['logo'], $data['logo_url']);
        $storedLogo = null;
        try {
            $this->assertTenantExists($userData->tenant_id);
            if (isset($_FILES['logo']) && ($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $storedLogo = ImageAssetStorage::storeLogo($_FILES['logo']);
                $data['logo_url'] = $storedLogo['url'];
            }
            if ($this->userModel->updateTenantBranding($userData->tenant_id, $data)) {
                $responseData = $storedLogo ? ['logo_url' => $storedLogo['url']] : null;
                ResponseHelper::success('Organization identity updated', $responseData);
            }
            if ($storedLogo && is_file($storedLogo['path'])) {
                unlink($storedLogo['path']);
            }
            ResponseHelper::error('Organization profile update failed', 500);
        } catch (InvalidArgumentException $e) {
            if ($storedLogo && is_file($storedLogo['path'])) {
                unlink($storedLogo['path']);
            }
            ResponseHelper::error($e->getMessage(), 422);
        } catch (Throwable $e) {
            if ($storedLogo && is_file($storedLogo['path'])) {
                unlink($storedLogo['path']);
            }
            $this->databaseFailure('organization profile update', $e);
        }
    }

    public function adminProfile()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('organization.onboarding.manage');
        $data = $this->getData();
        if (!is_array($data)) {
            ResponseHelper::error('A JSON object is required', 422);
        }
        try {
            $this->assertTenantExists($userData->tenant_id);
            $member = $this->userModel->getMemberForUser($userData->user_id ?? '', $userData->tenant_id);
            if (!$member) {
                ResponseHelper::error('Admin member profile not found', 404);
            }
            if ($this->userModel->updateMember($member->member_id, $userData->tenant_id, $data)) {
                ResponseHelper::success('Admin profile completed');
            }
            ResponseHelper::error('Admin profile update failed', 500);
        } catch (Throwable $e) {
            $this->databaseFailure('admin profile update', $e);
        }
    }

    public function departments()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('organization.onboarding.manage');
        $data = $this->getData();
        if (!is_array($data) || !isset($data['departments']) || !is_array($data['departments'])) {
            ResponseHelper::error('Departments must be provided as an array', 422);
        }
        try {
            $this->assertTenantExists($userData->tenant_id);
            if ($this->userModel->initializeDepartments($userData->tenant_id, $data['departments'])) {
                ResponseHelper::success('Departments initialized');
            }
            ResponseHelper::error('Department initialization failed', 500);
        } catch (Throwable $e) {
            $this->databaseFailure('department initialization', $e);
        }
    }

    public function complete()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('organization.onboarding.manage');
        try {
            $this->assertTenantExists($userData->tenant_id);
            if ($this->userModel->completeOnboarding($userData->tenant_id)) {
                ResponseHelper::success('Onboarding finished');
            }
            ResponseHelper::error('Failed to complete onboarding', 500);
        } catch (Throwable $e) {
            $this->databaseFailure('onboarding completion', $e);
        }
    }

    private function assertTenantExists($tenantId)
    {
        $status = $this->userModel->getOnboardingStatus($tenantId);
        if ($status === false || $status === null) {
            ResponseHelper::error('Organization not found', 404);
        }
    }

    private function databaseFailure($operation, Throwable $error)
    {
        error_log('Onboarding ' . $operation . ' failed: ' . $error->getMessage());
        ResponseHelper::error('Onboarding operation failed. Please try again later.', 500);
    }
}
