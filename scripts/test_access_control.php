<?php

require_once dirname(__DIR__) . '/app/libraries/Authorization.php';
require_once dirname(__DIR__) . '/app/libraries/Core.php';

class AccessControlRouteBase
{
    public function inheritedHelper()
    {
    }
}

class AccessControlRouteController extends AccessControlRouteBase
{
    public function index()
    {
    }
}

$checks = [
    'tenant resource matches authenticated tenant' => Authorization::tenantOwnsResource('tenant-a', 'tenant-a'),
    'tenant resource rejects another tenant' => !Authorization::tenantOwnsResource('tenant-a', 'tenant-b'),
    'tenant resource rejects empty authenticated tenant' => !Authorization::tenantOwnsResource('', 'tenant-a'),
    'tenant-wide super admin branch access' => Authorization::canAccessBranch('super_admin', 'tenant-a', 'tenant-a', false),
    'tenant-wide pastor branch access' => Authorization::canAccessBranch('pastor', 'tenant-a', 'tenant-a', false),
    'assigned branch access' => Authorization::canAccessBranch('member', 'tenant-a', 'tenant-a', true),
    'unassigned branch denied' => !Authorization::canAccessBranch('member', 'tenant-a', 'tenant-a', false),
    'cross-tenant branch denied even for super admin' => !Authorization::canAccessBranch('super_admin', 'tenant-a', 'tenant-b', true),
    'fellowship admin is branch-assignment scoped' => !Authorization::canAccessAllTenantBranches('fellowship_admin'),
    'department leader is assignment-scoped' => !Authorization::canAccessAllTenantBranches('department_leader'),
];

$coreReflection = new ReflectionClass(Core::class);
$core = $coreReflection->newInstanceWithoutConstructor();
$controllerProperty = $coreReflection->getProperty('currentController');
$controllerProperty->setAccessible(true);
$controllerProperty->setValue($core, new AccessControlRouteController());
$routeMethod = $coreReflection->getMethod('isControllerAction');
$routeMethod->setAccessible(true);

$checks['declared controller action remains routable'] = $routeMethod->invoke($core, 'index');
$checks['inherited controller helper is not routable'] = !$routeMethod->invoke($core, 'inheritedHelper');

$userModelSource = file_get_contents(dirname(__DIR__) . '/app/models/User.php');
$usersControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Users.php');
$rolesControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Roles.php');
$eventsControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Events.php');
$membersControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Members.php');
$smsModelSource = $userModelSource;
$smsProviderSource = file_get_contents(dirname(__DIR__) . '/app/services/HttpSmsProvider.php');
$smsServiceSource = file_get_contents(dirname(__DIR__) . '/app/services/SmsMessageService.php');
$smsMigrationSource = file_get_contents(dirname(__DIR__) . '/app/database/migrations/003_sms_messages.sql');
$smsConfigSource = file_get_contents(dirname(__DIR__) . '/app/config/config.php');
$smsGatewayMigrationSource = file_get_contents(dirname(__DIR__) . '/app/database/migrations/004_tenant_sms_gateways.sql');
$smsFactorySource = file_get_contents(dirname(__DIR__) . '/app/services/SmsProviderFactory.php');
$smsCipherSource = file_get_contents(dirname(__DIR__) . '/app/services/SmsCredentialCipher.php');
$httpSmsProviderSource = file_get_contents(dirname(__DIR__) . '/app/services/HttpSmsProvider.php');
$canonicalSchemaSource = file_get_contents(dirname(__DIR__) . '/app/libraries/CanonicalSchema.php');
$coreSource = file_get_contents(dirname(__DIR__) . '/app/libraries/Core.php');
$bootstrapSource = file_get_contents(dirname(__DIR__) . '/app/bootstrap.php');
$financeControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Finance.php');
$checks['unknown controller action returns 404'] = strpos($coreSource, "ResponseHelper::error('Route not found', 404)") !== false;
$checks['unknown controller name does not fall through to home'] = strpos($coreSource, "if (!file_exists('../app/controllers/'") !== false;
$checks['router execution failures use 500'] = substr_count($coreSource, "ResponseHelper::error('An internal server error occurred. Please try again later.', 500)") === 2;
$checks['uncaught exception response hides internal details'] = strpos($bootstrapSource, "'message' => 'An internal server error occurred. Please try again later.'") !== false
    && strpos($bootstrapSource, "'file' =>") === false
    && strpos($bootstrapSource, "'line' =>") === false
    && strpos($bootstrapSource, '$exception->getMessage()') === false;
$checks['finance category response has no stray output'] = strpos($financeControllerSource, "echo 'hello'") === false;
$checks['member read uses public ID and tenant'] = strpos($userModelSource, 'SELECT * FROM members WHERE member_id = :id AND tenant_id = :tid') !== false;
$checks['member update uses dynamic allowlisted fields with public ID and tenant'] = strpos($userModelSource, "UPDATE members SET ' . implode(', ', \$fields) . ' WHERE member_id = :id AND tenant_id = :tid") !== false;
$checks['member delete uses public ID and tenant'] = strpos($userModelSource, 'DELETE FROM members WHERE member_id = :id AND tenant_id = :tid') !== false;
$checks['event read uses public ID and tenant'] = strpos($userModelSource, 'SELECT * FROM events WHERE event_id = :id AND tenant_id = :tid') !== false;
$checks['finance account read uses public ID and tenant'] = strpos($userModelSource, 'SELECT * FROM finance_accounts WHERE account_id = :id AND tenant_id = :tid') !== false;
$checks['finance category read uses public ID and tenant'] = strpos($userModelSource, 'fund_categories WHERE category_id = :id AND tenant_id = :tid') !== false;
$checks['branch assignment query verifies user tenant and active membership'] = strpos($userModelSource, 'u.user_id = :uid AND u.tenant_id = :tid AND u.status = \'active\'') !== false
    && strpos($userModelSource, 'ub.status = \'active\' AND b.status = \'active\'') !== false;
$checks['chat message read checks tenant and participant'] = strpos($userModelSource, 'c.chat_id = :cid AND c.tenant_id = :tid AND (c.user_id_1 = :uid1 OR c.user_id_2 = :uid2)') !== false;
$checks['chat sender identity comes from auth context'] = strpos($usersControllerSource, 'savePersonalMessage($data, $user[\'user_id\'], $user[\'tenant_id\'])') !== false;
$roleServiceSource = file_get_contents(dirname(__DIR__) . '/app/services/RolePermissionService.php');
$authControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Auth.php');
$authSessionSource = file_get_contents(dirname(__DIR__) . '/app/models/AuthSession.php');
$controllerSource = file_get_contents(dirname(__DIR__) . '/app/libraries/Controller.php');
$checks['role target is resolved by tenant-scoped RBAC assignment service'] = strpos($roleServiceSource, "WHERE tenant_id = :tenant_id AND user_id = :user_id AND status = 'active'") !== false
    && strpos($rolesControllerSource, 'assignRole(') !== false;
$checks['only church Super Admin can manage role definitions and assignments'] = strpos($rolesControllerSource, "role_key ?? null) !== 'super_admin'") !== false
    && strpos($roleServiceSource, "Only this church") !== false;
$checks['role permission assignment rejects non-delegable and platform permissions'] = strpos($roleServiceSource, "permission_key <> 'roles.manage'") !== false
    && strpos($roleServiceSource, "permission_key NOT LIKE 'platform.%'") !== false
    && strpos($roleServiceSource, "is_tenant_assignable = 1") !== false;
$checks['tenant authentication resolves authority from active server-side session assignment'] = strpos($authSessionSource, 'active_role_assignment_id') !== false
    && strpos($controllerSource, 'getSessionAssignment') === false
    && strpos($controllerSource, 'activeSession->active_role_assignment_id') !== false
    && strpos($controllerSource, "getAssignment(") !== false
    && strpos($controllerSource, '(string) $user->role !== (string) $claims->role') === false;
$checks['tenant login exposes available role assignments and switch endpoint'] = strpos($authControllerSource, 'requires_role_selection') !== false
    && strpos($authControllerSource, 'function switchRole()') !== false
    && strpos($authControllerSource, 'setActiveAssignment(') !== false;
$checks['role assignment revocation protects the last Super Admin and is audited'] = strpos($roleServiceSource, 'The last active Super Admin cannot be removed') !== false
    && strpos($roleServiceSource, "'role.revoked'") !== false
    && strpos($roleServiceSource, "'role.assigned'") !== false;
$checks['current Super Admin session cannot revoke its own active role assignment'] = strpos($roleServiceSource, 'A Super Admin cannot revoke the role assignment used by the current session') !== false
    && strpos($roleServiceSource, '$targetUserId === $actorUserId && $assignmentId === $actorAssignmentId') !== false;
$checks['new tenant role templates use fixed application defaults, never another tenant permissions'] = strpos($roleServiceSource, 'seedDefaultRolePermissions(') !== false
    && strpos($roleServiceSource, 'Never copy another tenant\'s role permissions') !== false
    && strpos($roleServiceSource, 'source_role.tenant_id <> :source_tenant') === false;
$branchControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Branches.php');
$legacyBranchInvitationMigrationSource = file_get_contents(dirname(__DIR__) . '/app/database/migrations/032_super_admin_only_branch_admin_invitations.sql');
$inviteAdminStart = strpos($branchControllerSource, 'public function inviteAdmin(');
$inviteCoordinatorStart = strpos($branchControllerSource, 'public function inviteCoordinator(');
$inviteAdminSource = ($inviteAdminStart !== false && $inviteCoordinatorStart !== false)
    ? substr($branchControllerSource, $inviteAdminStart, $inviteCoordinatorStart - $inviteAdminStart)
    : '';
$regionsControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Regions.php');
$branchScopeMigrationSource = file_get_contents(dirname(__DIR__) . '/app/database/migrations/028_preserve_branch_and_region_role_scopes.sql');
$regionalRoleMigrationSource = file_get_contents(dirname(__DIR__) . '/app/database/migrations/029_regional_supervisor_role.sql');
$regionInvitationMigrationSource = file_get_contents(dirname(__DIR__) . '/app/database/migrations/030_region_scoped_invitations.sql');
$checks['branch endpoints use active role assignment scope instead of legacy role strings'] = strpos($branchControllerSource, 'requireBranchAccess(') !== false
    && strpos($branchControllerSource, 'userCanAccessBranch(') === false
    && strpos($branchControllerSource, 'Authorization::canAccessAllTenantBranches(') === false;
$checks['member branch access is constrained by resolved assignment scope'] = strpos($membersControllerSource, "getAuthenticatedContext()") !== false
    && strpos($membersControllerSource, "getAccessibleBranches()") !== false
    && strpos($membersControllerSource, 'Authorization::canAccessMemberBranches(') === false;
$checks['regional access uses active region-scoped role assignments'] = strpos($regionsControllerSource, 'canAccessRegion(') !== false
    && strpos($regionsControllerSource, 'userCanAccessRegion(') === false
    && strpos($regionsControllerSource, 'regional_supervisor') !== false;
$checks['regional supervisor role is seeded with scoped permission bundle'] = strpos($regionalRoleMigrationSource, "'regional_supervisor'") !== false
    && strpos($regionalRoleMigrationSource, "'regions.view'") !== false
    && strpos($regionalRoleMigrationSource, "'network.overview'") !== false;
$checks['legacy branch and region memberships are migrated to limited scopes'] = strpos($branchScopeMigrationSource, "'tenant_restricted'") !== false
    && strpos($branchScopeMigrationSource, "'branch'") !== false
    && strpos($branchScopeMigrationSource, "'region'") !== false
    && strpos($branchScopeMigrationSource, 'user_branches') !== false
    && strpos($branchScopeMigrationSource, 'user_regions') !== false;
$checks['region-scoped invitations are supported by schema'] = strpos($regionInvitationMigrationSource, "'region'") !== false;
$checks['custom role invitations persist role ID and scope and are accepted transactionally'] = strpos($userModelSource, '$this->db->beginTransaction();') !== false
    && strpos($userModelSource, 'UPDATE invitations') !== false
    && strpos($userModelSource, "'scope_type'") !== false
    && strpos($rolesControllerSource, 'function invite()') !== false;
$checks['role manager can list assignments for revocation'] = strpos($rolesControllerSource, 'function assignments()') !== false
    && strpos($roleServiceSource, 'listTenantAssignments(') !== false;
$checks['legacy branch administrator invitations are Super Admin-only and non-delegable'] = strpos($inviteAdminSource, "role_key ?? null) !== 'super_admin'") !== false
    && !Authorization::can('fellowship_coordinator', 'branches.invite_admin')
    && Authorization::can('super_admin', 'branches.invite_admin')
    && strpos($roleServiceSource, "'branches.invite_admin'") === false
    && strpos($legacyBranchInvitationMigrationSource, 'is_tenant_assignable = 0') !== false
    && strpos($legacyBranchInvitationMigrationSource, "tr.role_key <> 'super_admin'") !== false;
$checks['event RSVP validates user-to-member relationship'] = strpos($userModelSource, 'getMemberForUser($userId, $tenantId)') !== false;
$checks['event check-in validates both entities before authorization'] = strpos($eventsControllerSource, 'getEventById($data[\'event_id\'], $userData->tenant_id)') !== false
    && strpos($eventsControllerSource, 'getMemberById($data[\'member_id\'], $userData->tenant_id)') !== false;
$checks['SMS sending is limited to designated leadership roles'] = Authorization::can('super_admin', 'members.sms.send')
    && Authorization::can('pastor', 'members.sms.send')
    && Authorization::can('fellowship_admin', 'members.sms.send')
    && Authorization::can('department_leader', 'members.sms.send')
    && !Authorization::can('member', 'members.sms.send')
    && strpos($membersControllerSource, "authorizeAction('members.sms.send')") !== false;
$checks['SMS controller validates authenticated branch and tenant member IDs'] = strpos($membersControllerSource, 'getAuthenticatedBranch(false)') !== false
    && strpos($membersControllerSource, 'getSmsRecipientsByIds($memberIds, $userData->tenant_id, $branchId)') !== false
    && strpos($smsModelSource, 'm.tenant_id = :tenant_id') !== false
    && strpos($smsModelSource, 'mb.branch_id = :branch_id') !== false;
$checks['SMS controller rejects unknown variables and derives church name from authenticated tenant'] = strpos($membersControllerSource, "['first_name', 'last_name', 'full_name', 'phone', 'church_name']") !== false
    && strpos($membersControllerSource, '(string) ($tenant->name ?? \'\')') !== false
    && strpos($membersControllerSource, 'Unsupported message variables:') !== false;
$checks['SMS credentials are tenant-scoped and not loaded from global httpSMS variables'] = strpos($smsConfigSource, 'HTTPSMS_API_KEY') === false
    && strpos($smsConfigSource, 'HTTPSMS_FROM') === false
    && strpos($membersControllerSource, 'getTenantSmsGateway((string) $tenant->tenant_id)') !== false
    && strpos($smsModelSource, 'FROM tenant_sms_gateways WHERE tenant_id = :tenant_id') !== false
    && strpos($smsGatewayMigrationSource, 'UNIQUE KEY `uniq_tenant_sms_gateways_tenant` (`tenant_id`)') !== false;
$checks['tenant SMS gateway credential storage is encrypted and tenant-owned'] = strpos($smsGatewayMigrationSource, 'FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`tenant_id`)') !== false
    && strpos($smsGatewayMigrationSource, 'credential_ciphertext') !== false
    && strpos($smsGatewayMigrationSource, 'credential_iv') !== false
    && strpos($smsGatewayMigrationSource, 'credential_tag') !== false
    && strpos($smsCipherSource, "'aes-256-gcm'") !== false
    && strpos($smsCipherSource, '$tenantId);') !== false;
$safeGatewayMethodStart = strpos($membersControllerSource, 'private function safeSmsGateway(');
$safeGatewayMethodEnd = strpos($membersControllerSource, 'public function smsHistory(', $safeGatewayMethodStart);
$safeGatewayMethodSource = substr($membersControllerSource, $safeGatewayMethodStart, $safeGatewayMethodEnd - $safeGatewayMethodStart);
$checks['gateway API never returns credential fields'] = strpos($safeGatewayMethodSource, "'credential_ciphertext' =>") === false
    && strpos($safeGatewayMethodSource, "'credential_iv' =>") === false
    && strpos($safeGatewayMethodSource, "'credential_tag' =>") === false
    && strpos($safeGatewayMethodSource, "'configured' => !empty(\$gateway->credential_ciphertext)") !== false;
$checks['provider factory selects provider configuration from tenant gateway row'] = strpos($smsFactorySource, "\$gateway['provider']") !== false
    && strpos($smsFactorySource, "\$gateway['credential_ciphertext']") !== false
    && strpos($smsFactorySource, "\$gateway['sender_identity']") !== false;
$checks['SMS request ID replay returns existing campaign before sending'] = strpos($membersControllerSource, 'getSmsCampaignMessages($userData->tenant_id, $requestId') !== false
    && strpos($membersControllerSource, 'Duplicate request; existing campaign returned') !== false;
$checks['SMS records retain public member IDs, tenant, branch, provider status and idempotency'] = strpos($smsMigrationSource, '`sms_message_id` VARCHAR(64)') !== false
    && strpos($smsMigrationSource, '`member_id` VARCHAR(64) NOT NULL') !== false
    && strpos($smsMigrationSource, '`tenant_id` VARCHAR(64) NOT NULL') !== false
    && strpos($smsMigrationSource, '`branch_id` VARCHAR(64) NULL') !== false
    && strpos($smsMigrationSource, "ENUM('sending','queued','failed')") !== false
    && strpos($smsMigrationSource, 'UNIQUE KEY `uniq_sms_messages_request_member` (`tenant_id`, `request_id`, `member_id`)') !== false;
$checks['SMS history query is tenant constrained and branch filtered when active'] = strpos($smsModelSource, 'FROM sms_messages sms LEFT JOIN members member') !== false
    && strpos($smsModelSource, 'WHERE sms.tenant_id = :tenant_id') !== false
    && strpos($smsModelSource, 'AND sms.branch_id = :branch_id') !== false;
$checks['SMS provider is abstracted and receives resolved tenant configuration'] = strpos($smsProviderSource, 'implements SmsProviderInterface') !== false
    && strpos($httpSmsProviderSource, "\$this->configuration['api_key']") !== false
    && strpos($httpSmsProviderSource, '\'x-api-key: \' . $apiKey') !== false
    && strpos($smsConfigSource, "'SMS_CREDENTIAL_ENCRYPTION_KEY'") !== false;
$checks['SMS gateway configuration actions are admin-only and credential-safe'] = strpos($membersControllerSource, "authorizeAction('members.sms.configure')") !== false
    && strpos($membersControllerSource, 'private function safeSmsGateway') !== false
    && strpos($membersControllerSource, "'api_key' =>") === false;
$checks['SMS batch submissions are sequential and stop after provider rate limiting'] = strpos($smsServiceSource, 'foreach ($recipients as $recipient)') !== false
    && strpos($smsServiceSource, '$rateLimited = true') !== false
    && strpos($smsServiceSource, 'Not submitted because httpSMS rate-limited an earlier recipient.') !== false;
$checks['SMS canonical schema registers public ID and tenant scope'] = strpos($canonicalSchemaSource, "'sms_message' => self::SMS_MESSAGE_ID_COLUMN") !== false
    && strpos($canonicalSchemaSource, "'sms_messages'") !== false
    && strpos($canonicalSchemaSource, "'tenant_sms_gateways'") !== false
    && strpos($canonicalSchemaSource, "'sms_gateway' => self::SMS_GATEWAY_ID_COLUMN") !== false;
$checks['event attendance read is limited to check-in roles'] = Authorization::can('super_admin', 'events.checkin')
    && Authorization::can('fellowship_admin', 'events.checkin')
    && Authorization::can('department_leader', 'events.checkin')
    && !Authorization::can('pastor', 'events.checkin')
    && !Authorization::can('member', 'events.checkin');
$attendanceMethodStart = strpos($eventsControllerSource, 'public function attendance(');
$attendanceMethodEnd = strpos($eventsControllerSource, 'public function rsvp(', $attendanceMethodStart);
$attendanceMethodSource = substr($eventsControllerSource, $attendanceMethodStart, $attendanceMethodEnd - $attendanceMethodStart);
$checks['event attendance read checks tenant ownership before authorization'] = strpos($attendanceMethodSource, 'getEventById($eventId, $userData->tenant_id)') < strpos($attendanceMethodSource, "authorizeAction('events.checkin')")
    && strpos($attendanceMethodSource, 'getEventAttendance($eventId, $userData->tenant_id)') !== false;
$checks['event attendance response uses public IDs and tenant-owned member join'] = strpos($userModelSource, "'NULL AS attendance_id'") !== false
    && strpos($userModelSource, '$attendanceIdColumn, a.event_id, a.member_id') !== false
    && strpos($userModelSource, 'm.member_id = a.member_id AND m.tenant_id = a.tenant_id') !== false
    && strpos($userModelSource, 'a.event_id = :event_id AND a.tenant_id = :tenant_id') !== false;
$checks['event check-in serializes per event and returns duplicate conflict'] = strpos($userModelSource, 'FOR UPDATE') !== false
    && strpos($userModelSource, "return 'already_checked_in'") !== false
    && strpos($eventsControllerSource, "ResponseHelper::error('Member is already checked in for this event', 409)") !== false;
$checks['event attendance schema already provides public event and member IDs'] = strpos(file_get_contents(dirname(__DIR__) . '/app/database/migrations/001_canonical_foundation.sql'), '`event_id` VARCHAR(64) NOT NULL') !== false
    && strpos(file_get_contents(dirname(__DIR__) . '/app/database/migrations/001_canonical_foundation.sql'), '`member_id` VARCHAR(64) NOT NULL') !== false;


$followUpMigration = file_get_contents(dirname(__DIR__) . '/app/database/migrations/005_follow_up_campaigns.sql');
$followUpServiceSource = file_get_contents(dirname(__DIR__) . '/app/services/FollowUpService.php');
$checks['follow-up migration enforces tenant ownership, public IDs, and idempotency key'] = strpos($followUpMigration, ' VARCHAR(64) NOT NULL') !== false
    && strpos($followUpMigration, ' VARCHAR(64) NOT NULL') !== false
    && strpos($followUpMigration, ' VARCHAR(64) NOT NULL') !== false
    && strpos($followUpMigration, ' VARCHAR(128) NOT NULL') !== false
    && strpos($followUpMigration, 'fk_follow_up_campaigns_tenant') !== false;
$checks['follow-up controller actions require dedicated RBAC permissions'] = strpos($membersControllerSource, "authorizeAction('members.followups.view')") !== false
    && strpos($membersControllerSource, "authorizeAction('members.followups.create')") !== false
    && strpos($membersControllerSource, "authorizeAction('members.followups.execute')") !== false;
$checks['follow-up immediate execution resolves audience and dispatches via SmsMessageService'] = strpos($followUpServiceSource, 'resolveAudienceMemberIds') !== false
    && strpos($followUpServiceSource, '$this->smsService->send') !== false
    && strpos($followUpServiceSource, 'idempotency_key') !== false;

$eventsControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Events.php');
$attendanceControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Attendance.php');
$financeControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Finance.php');
$reportsControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Reports.php');
$departmentsControllerSource = file_get_contents(dirname(__DIR__) . '/app/controllers/Departments.php');
$readPermissionsMigrationSource = file_get_contents(dirname(__DIR__) . '/app/database/migrations/031_dynamic_role_read_permissions.sql');
$checks['member, event, attendance, finance and report reads require explicit permissions'] = strpos($membersControllerSource, "authorizeAction('members.view')") !== false
    && strpos($eventsControllerSource, "authorizeAction('events.view')") !== false
    && strpos($attendanceControllerSource, "authorizeAction('attendance.view')") !== false
    && strpos($financeControllerSource, "authorizeAction('finance.view')") !== false
    && strpos($reportsControllerSource, "authorizeAction('reports.view')") !== false;
$checks['unscoped event operations reject branch and region assignments'] = strpos($eventsControllerSource, 'requireTenantEventScope()') !== false;
$checks['department operations require explicit manage permission and tenant scope'] = strpos($departmentsControllerSource, "authorizeAction('departments.manage')") !== false
    && strpos($departmentsControllerSource, 'requireTenantDepartmentManager()') !== false;
$checks['read permission catalogue is seeded for tenant role templates'] = strpos($readPermissionsMigrationSource, "'members.view'") !== false
    && strpos($readPermissionsMigrationSource, "'events.view'") !== false
    && strpos($readPermissionsMigrationSource, "'attendance.view'") !== false
    && strpos($readPermissionsMigrationSource, "'finance.view'") !== false
    && strpos($readPermissionsMigrationSource, "'reports.view'") !== false;

$failed = [];
foreach ($checks as $name => $passed) {
    if (!$passed) {
        $failed[] = $name;
    }
}

if ($failed) {
    fwrite(STDERR, "Access-control checks failed:\n- " . implode("\n- ", $failed) . "\n");
    exit(1);
}

echo count($checks) . " access-control checks passed.\n";