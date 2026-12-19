<?php

require_once dirname(__DIR__) . '/app/libraries/Authorization.php';

$configPath = dirname(__DIR__) . '/app/config/config.php';
putenv('APP_ENV');
putenv('JWT_SECRET');
unset($_ENV['APP_ENV'], $_SERVER['APP_ENV'], $_ENV['JWT_SECRET'], $_SERVER['JWT_SECRET']);
$_SERVER['HTTP_HOST'] = 'localhost';
require_once $configPath;

$reportsSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Reports.php');
$intelligenceSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Intelligence.php');
$financeSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Finance.php');
$financeModelSource = file_get_contents(dirname(__DIR__) . '/app/models/User.php');
$aiSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Ai.php');
$membersSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Members.php');
$communicationSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Communication.php');
$regionsSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Regions.php');
$entitlementSource = file_get_contents(dirname(__DIR__) . '/app/services/EntitlementService.php');
$baseControllerSource = file_get_contents(dirname(__DIR__) . '/app/libraries/Controller.php');
$usersSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Users.php');

$hasMachineLocalConfig = file_exists(dirname(__DIR__) . '/app/config/local.php');

$checks = [
    'tenant-wide administrators can access member branch records' =>
        Authorization::canAccessMemberBranches('super_admin', [], []),
    'scoped users can access members wholly inside assigned branches' =>
        Authorization::canAccessMemberBranches('department_leader', ['branch-a', 'branch-b'], ['branch-a']),
    'scoped users cannot access members with an unassigned branch' =>
        !Authorization::canAccessMemberBranches('department_leader', ['branch-a'], ['branch-a', 'branch-b']),
    'scoped users cannot access members without active branch assignments' =>
        !Authorization::canAccessMemberBranches('department_leader', ['branch-a'], []),
    'members detail and update enforce branch access' =>
        substr_count($membersSource, '$this->requireMemberBranchAccess($id, $userData);') === 2,
    'HTTP_HOST does not override the explicitly configured application environment' =>
        APP_ENV === ($hasMachineLocalConfig ? 'local' : 'production')
        && ($hasMachineLocalConfig ? JWT_SECRET !== '' : JWT_SECRET === ''),
    'existing finance account permission excludes ordinary members' =>
        Authorization::can('finance_officer', 'finance.account.manage')
        && !Authorization::can('member', 'finance.account.manage'),
    'finance report actions require finance-view permission and branch guard' =>
        substr_count($reportsSource, "authorizeAction('finance.view')") >= 3
        && strpos($reportsSource, '$this->requireFinanceBranchScope($branchId, true);') !== false
        && strpos($reportsSource, '$this->requireOrganizationWideReportAccess($userData);') !== false,
    'finance intelligence requires finance permission and branch guard' =>
        strpos($intelligenceSource, "authorizeAction('finance.account.manage')") !== false
        && strpos($intelligenceSource, '$this->requireFinanceBranchScope($branchId);') !== false,
    'finance summary and transactions require finance permission and branch guards' =>
        substr_count($financeSource, "authorizeAction('finance.account.manage')") >= 4
        && strpos($financeSource, '$this->requireFinanceBranchScope($branchId, true);') !== false,
    'branch-scoped transaction writes fail closed and persist the validated branch context' =>
        strpos($financeSource, "authorizeAction('finance.transaction.create')") !== false
        && strpos($financeSource, '$this->requireFinanceBranchScope($branchId, true);') !== false
        && strpos($financeSource, '$data[\'branch_id\'] = $branchId;') !== false
        && strpos($financeSource, 'A branch-owned finance account is required for branch-scoped transactions') !== false
        && strpos($financeSource, '($account->branch_id ?? \'\') !== (string) $branchId') !== false
        && strpos($financeModelSource, "Branch-scoped transaction writes are unavailable without finance and account branch ownership") !== false
        && strpos($financeModelSource, "'branch_id'; \$values[] = ':branch_id'") !== false,
    'AI financial summaries require finance permission' =>
        substr_count($aiSource, "authorizeAction('finance.account.manage')") === 3,
    'unlimited member entitlements are not coerced to a zero-member limit' =>
        strpos($entitlementSource, 'if ($limit !== null && $current >= $limit)') !== false,
    'communication consent verifies the member belongs to the authenticated tenant' =>
        strpos($communicationSource, '$this->userModel->getMemberById($memberId, $userData->tenant_id)') !== false
        && strpos($communicationSource, "ResponseHelper::error('Member not found or access denied', 404);") !== false,
    'region branch removal verifies region and exact branch association before mutation' =>
        strpos($regionsSource, '$this->userModel->getRegionById($id, $userData->tenant_id)') !== false
        && strpos($regionsSource, '($branch->region_id ?? null) !== $region->region_id') !== false
        && strpos($regionsSource, '$this->userModel->assignBranchToRegion($userData->tenant_id, $branchId, null)') !== false,
    'regional supervisor assignment rejects arbitrary roles at controller and model layers' =>
        strpos($regionsSource, 'if ($role !== \'regional_supervisor\')') !== false
        && strpos($financeModelSource, 'if ($role !== \'regional_supervisor\')') !== false,
    'unused legacy credential-bearing payment helper is absent' =>
        strpos($baseControllerSource, 'function vergeAuth_v134') === false,
    'all tenant-authorized non-billing actions enforce active subscription centrally' =>
        strpos($baseControllerSource, 'billingRecoveryActions') !== false
        && strpos($baseControllerSource, 'public function RouteProtecion(bool $allowExpiredSubscription = false)') !== false
        && strpos($baseControllerSource, '$this->requireActiveSubscription();') !== false
        && strpos($baseControllerSource, '$this->requireActiveSubscription();') !== false
        && strpos($baseControllerSource, "['billing.view', 'billing.manage']") !== false,
    'expired subscription states set the authoritative is_expired flag' =>
        strpos(file_get_contents(dirname(__DIR__) . '/app/services/BillingService.php'), "['expired', 'past_due', 'unpaid', 'cancelled', 'canceled']") !== false,
    'abandoned pending checkouts expire after gateway reconciliation' =>
        strpos(file_get_contents(dirname(__DIR__) . '/app/services/BillingService.php'), 'DATE_SUB(NOW(), INTERVAL 30 MINUTE)') !== false
        && strpos(file_get_contents(dirname(__DIR__) . '/app/services/BillingService.php'), '$this->getPaymentHistory($tenantId, 100);') !== false,
    'all authenticated chat operations enforce subscription access' =>
        substr_count($usersSource, '$this->requireActiveSubscription();') >= 6,
];

$failed = [];
foreach ($checks as $name => $passed) {
    if (!$passed) {
        $failed[] = $name;
    }
}

if ($failed) {
    fwrite(STDERR, "Recovery security checks failed:\n- " . implode("\n- ", $failed) . "\n");
    exit(1);
}

echo count($checks) . " recovery security checks passed.\n";
