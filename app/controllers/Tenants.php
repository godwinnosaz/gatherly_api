<?php

class Tenants extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * GET /api/tenants/branding
     * Public endpoint to fetch organization-specific branding.
     */
    public function branding()
    {
        $tenantId = $_GET['tenant_id'] ?? null;
        if (!$tenantId) ResponseHelper::error('Tenant ID required', 400);

        $branding = $this->userModel->getTenantBranding($tenantId);
        if ($branding) {
            ResponseHelper::success('Branding retrieved', $branding);
        } else {
            ResponseHelper::error('Tenant not found', 404);
        }
    }

    /**
     * GET /api/tenants/public-profile
     * Unauthenticated public organization profile details and branding.
     */
    public function publicProfile()
    {
        $slug = $_GET['slug'] ?? null;
        $id = $_GET['tenant_id'] ?? $_GET['id'] ?? null;

        if (!$slug && !$id) {
            ResponseHelper::error('Tenant slug or ID is required', 400);
        }

        if ($slug) {
            $profile = $this->userModel->getTenantBySlug($slug);
        } else {
            $profile = $this->userModel->getTenantPublicById($id);
        }

        if ($profile) {
            ResponseHelper::success('Public organization profile retrieved', $profile);
        } else {
            ResponseHelper::error('Organization not found', 404);
        }
    }

    public function createFellowship()
    {
        $coordinator = $this->RouteProtecion();
        $this->authorizeAction('tenants.create_fellowship');
        $data = $this->getData();
        if (!is_array($data)) {
            ResponseHelper::error('A JSON object is required', 422);
        }

        $organizationName = trim((string)($data['organization_name'] ?? ''));
        $adminEmail = strtolower(trim((string)($data['admin_email'] ?? '')));
        if ($organizationName === '' || $adminEmail === '') {
            ResponseHelper::error('Organization name and admin email are required', 422);
        }
        if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            ResponseHelper::error('A valid admin email is required', 422);
        }

        try {
            $created = $this->userModel->createFellowshipForCoordinator($coordinator->user_id ?? $coordinator->id, [
                'organization_name' => $organizationName,
                'admin_email' => $adminEmail,
                'contact_email' => trim((string)($data['contact_email'] ?? '')) ?: $adminEmail
            ]);
        } catch (Throwable $e) {
            error_log('Fellowship coordinator request failed: ' . $e->getMessage());
            ResponseHelper::error('Fellowship could not be created. Please try again later.', 500);
        }

        if (!$created) {
            ResponseHelper::error('Fellowship could not be created. Check the request and try again.', 409);
        }

        $tenant = $this->userModel->getTenantById($created['tenant_id']);
        $frontendUrl = rtrim(FRONTEND_URL ?: ($_SERVER['HTTP_ORIGIN'] ?? URLROOT), '/');
        $inviteLink = $frontendUrl . '/accept-invitation?token=' . rawurlencode($created['invitation_token']);
        $adminName = trim((string)($data['admin_first_name'] ?? ''));
        if ($adminName === '') {
            $adminName = explode('@', $adminEmail)[0];
        }

        $templatePath = APPROOT . '/controllers/emails/invite_email.php';
        $emailSent = false;
        if (is_file($templatePath)) {
            try {
                $message = file_get_contents($templatePath);
                $replacements = [
                    'FIRST_NAME' => htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8'),
                    'ORGANIZATION_NAME' => htmlspecialchars($organizationName, ENT_QUOTES, 'UTF-8'),
                    'ROLE_NAME' => 'Fellowship Admin',
                    'INVITE_LINK' => htmlspecialchars($inviteLink, ENT_QUOTES, 'UTF-8'),
                    'EMAIL' => htmlspecialchars($adminEmail, ENT_QUOTES, 'UTF-8')
                ];
                foreach ($replacements as $key => $value) {
                    $message = str_replace('{' . $key . '}', $value, $message);
                }
                $emailSent = $this->sendHtmlEmailWithAttachment($adminEmail, 'Invitation to administer ' . $organizationName . ' on Gatherly', $message) === true;
            } catch (Throwable $e) {
                error_log('Fellowship administrator invitation delivery failed: ' . $e->getMessage());
            }
        }

        $responseData = [
            'tenant' => $tenant,
            'admin_email' => $adminEmail,
            'admin_role' => 'fellowship_admin',
            'invitation_sent' => $emailSent,
            'invitation_expires_at' => $created['expires_at']
        ];
        if (APP_ENV === 'local' || APP_ENV === 'testing') {
            $responseData['invitation_token'] = $created['invitation_token'];
            $responseData['invitation_link'] = $inviteLink;
        }

        ResponseHelper::success('Fellowship created and administrator invited', $responseData, 201);
    }
}
