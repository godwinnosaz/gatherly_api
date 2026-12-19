# Gatherly API

This reference describes the API routes currently exposed by the PHP controllers in `app/controllers`.
It is a controller-level catalogue, not a generated OpenAPI schema: request fields and response data
vary by action and are summarized where they can be confirmed from the implementation.

## Base URL and routing

The API is served by the PHP front controller at `/public/index.php`. The router reads its route from
the `url` query parameter. A direct front-controller request therefore has this form:

```text
https://<host>/public/index.php?url=api/<controller>/<action>/<path-parameters>
```

The endpoint paths in the tables below are the logical route paths. A deployment can expose them as
clean URLs if its web-server configuration rewrites the path into the `url` query parameter. The
included root `.htaccess` forwards requests into `public/`, but does not itself set that parameter;
the externally reachable base URL consequently depends on deployment configuration. The router also
accepts a route without the initial `api/` segment. Controller names are case-insensitive in practice.
Action names can be written as their PHP camelCase name or hyphenated form; for example,
`networkPreviewTransition` and `network-preview-transition` resolve to the same action. Preserve
underscores in action names such as `chatsunread_count` and `messagesread`.

If the action is omitted, the router uses `index`; for a `POST` to a controller with a public
`create()` action, it uses `create` instead. An action can also accept additional path segments,
which are passed to it in order.

**HTTP verbs are not consistently enforced by the router.** Methods below reflect the intended/useful
verb based on controller documentation and action behavior. Some actions may still execute if called
using another verb. Use the documented verb and do not treat this catalogue as a verb allow-list.

## Authentication and request format

- Tenant endpoints that call the authentication guard require `Authorization: Bearer <access_token>`.
- Obtain a tenant token from `/api/auth/login`, `/api/auth/register`, or `/api/auth/accept-invite`.
  The token is an HS256 JWT with a 24-hour expiry.
- Platform administration uses separate platform credentials from `/api/platform/login`; do not
  substitute a tenant token for a platform token. Platform permissions are checked per action.
- The public routes are marked **Public** below. For other routes, authentication and role/permission
  checks vary by action; a valid token alone does not guarantee authorization.
- Send JSON using `Content-Type: application/json`. The shared request parser accepts a JSON object
  and falls back to form fields for non-JSON requests. Endpoints that accept uploads may use
  `multipart/form-data`.
- CORS allows configured Gatherly origins and localhost development origins when the application is
  in local mode. Preflight `OPTIONS` requests receive `204 No Content`.

## Response format

Most actions return JSON in this envelope:

```json
{
  "status": true,
  "message": "Success",
  "data": {}
}
```

Failures use `status: false`, a human-readable `message`, and an appropriate HTTP status code.
`data` is omitted when there is no response data. If supplied, `X-Request-ID` is echoed in the
response header and included as `request_id` in the JSON body. A request ID is generated when none
is supplied or the supplied value is invalid. Webhook actions may return gateway-specific response
shapes.

## Routes

`{id}`, `{token}`, and similar names denote path parameters. Unless noted otherwise, request fields
and response fields are action-specific.

### General and authentication

| Method | Route | Access | Purpose |
|---|---|---|---|
| GET | `/api/health` | Public | Health status, timestamp, and API version. |
| GET | `/api/home` | — | Renders the home view; this is not a JSON API response. |
| POST | `/api/auth/register` | Public | Create an organization and its primary administrator. Requires `email`, `password`, and `organization_name`; returns a tenant token and organization/subscription data. |
| POST | `/api/auth/login` | Public | Authenticate with `email` and `password`; returns a tenant token and user/organization data. |
| GET | `/api/auth/me` | Tenant token | Current user profile, organization, role, and subscription. |
| GET | `/api/auth/verify-invite/{token}` | Public | Check an invitation token's validity and status. |
| POST | `/api/auth/accept-invite` | Public | Accept an invitation. Requires `token` and `password`; returns a tenant token and user data. |
| POST | `/api/auth/platform-login` | Public | Alias for platform administrator login. |
| GET | `/api/auth/platform-me` | Platform token | Alias for current platform administrator details. |
| POST | `/api/platform/login` | Public | Authenticate a platform administrator. |
| GET | `/api/platform/me` | Platform token | Current platform administrator profile and permissions. |
| GET | `/api/platform/admins` | Platform permission | List platform administrators (`platform.admins.read`). |
| POST | `/api/platform/admins` | Platform permission | Create a platform administrator (`platform.admins.manage`). |
| POST | `/api/platform/assign-permission` | Platform permission | Grant a platform permission (`platform.admins.manage`). |
| POST | `/api/platform/revoke-permission` | Platform permission | Revoke a platform permission (`platform.admins.manage`). |
| GET | `/api/platform/audit-logs` | Platform permission | Read platform audit logs (`platform.audit.read`). |

### Organization and onboarding

| Method | Route | Access | Purpose |
|---|---|---|---|
| GET | `/api/tenants/branding` | Public | Retrieve organization branding. |
| GET | `/api/tenants/public-profile` | Public | Retrieve the public organization profile. |
| POST | `/api/tenants/create-fellowship` | Tenant token / role checked | Create a fellowship (requires the fellowship coordinator role). |
| GET | `/api/onboarding/status` | Tenant token | Retrieve onboarding status for the current organization. |
| POST | `/api/onboarding/church` | Tenant token | Update organization identity/branding; may accept a `logo` file upload. |
| POST | `/api/onboarding/admin-profile` | Tenant token | Update the current administrator's member profile. |
| POST | `/api/onboarding/departments` | Tenant token | Initialize departments; requires a `departments` array. |
| POST | `/api/onboarding/complete` | Tenant token | Mark onboarding complete. |

### Members, departments, and roles

| Method | Route | Access | Purpose |
|---|---|---|---|
| GET | `/api/members` | Tenant token | List members. |
| POST | `/api/members` | Tenant token / role checked | Create a member. |
| GET | `/api/members/{id}` | Tenant token | Retrieve a member. |
| PUT | `/api/members/{id}` | Tenant token / role checked | Update a member. |
| DELETE | `/api/members/{id}` | Tenant token / role checked | Delete a member. |
| POST | `/api/members/sendEmail` | Tenant token / role checked | Send email to member(s). |
| POST | `/api/members/sendMail` | Tenant token / role checked | Send member mail through the configured mail flow. |
| POST | `/api/members/sendSms` | Tenant token / role checked | Send SMS to member(s). |
| GET | `/api/members/smsGateway` | Tenant token | Retrieve SMS gateway configuration in a safe response form. |
| POST | `/api/members/saveSmsGateway` | Tenant token / role checked | Save SMS gateway configuration. |
| GET | `/api/members/smsHistory` | Tenant token | Retrieve SMS campaign/message history. |
| GET | `/api/members/departments` | Tenant token | List member department assignments. |
| POST | `/api/members/createDepartment` | Tenant token / role checked | Create a department through the member controller. |
| DELETE | `/api/members/deleteDepartment/{id}` | Tenant token / role checked | Delete a department through the member controller. The controller's route comment shows a nested path, but the action-based router uses this method path. |
| GET | `/api/members/publicProfile/{id}` | Public | Retrieve a public member profile. |
| GET | `/api/departments` | Tenant token | List departments. |
| POST | `/api/departments` | Tenant token | Create a department. |
| GET | `/api/departments/show/{id}` | Tenant token | Retrieve a department. |
| POST | `/api/departments/update/{id}` | Tenant token | Update a department. |
| POST | `/api/departments/delete/{id}` | Tenant token | Delete a department. |
| GET | `/api/departments/members/{id}` | Tenant token | List department members. |
| POST | `/api/departments/assignMember/{id}` | Tenant token | Assign a member to a department. |
| POST | `/api/departments/removeMember/{id}` | Tenant token | Remove a member from a department. |
| GET | `/api/roles` | Tenant token | List roles. |
| GET | `/api/roles/myRole` | Tenant token | Retrieve the current user's role. |
| POST | `/api/roles/assign` | Tenant token | Assign a role. |
| POST | `/api/roles/remove` | Tenant token | Remove a role assignment. |

### Branches and regions

| Method | Route | Access | Purpose |
|---|---|---|---|
| GET | `/api/branches` | Tenant token | List branches. |
| POST | `/api/branches` | Tenant token / role checked | Create a branch. |
| GET | `/api/branches/show/{id}` | Tenant token | Retrieve a branch. |
| POST | `/api/branches/update/{id}` | Tenant token / role checked | Update a branch. |
| DELETE | `/api/branches/delete/{id}` | Tenant token / role checked | Delete a branch. |
| GET | `/api/branches/users/{id}` | Tenant token | List users assigned to a branch. |
| POST | `/api/branches/assignUser/{id}` | Tenant token / role checked | Assign a user to a branch. |
| POST | `/api/branches/removeUser/{id}` | Tenant token / role checked | Remove a user from a branch. |
| GET | `/api/branches/members/{id}` | Tenant token | List members assigned to a branch. |
| POST | `/api/branches/assignMember/{id}` | Tenant token / role checked | Assign a member to a branch. |
| POST | `/api/branches/removeMember/{id}` | Tenant token / role checked | Remove a member from a branch. |
| GET | `/api/branches/overview` | Tenant token | Retrieve branch overview data. |
| GET | `/api/branches/directory` | Tenant token | Retrieve the branch directory. |
| GET | `/api/branches/coordinators` | Tenant token | List coordinators. |
| POST | `/api/branches/assignCoordinator` | Tenant token / role checked | Assign coordinator access. |
| POST | `/api/branches/revokeCoordinator` | Tenant token / role checked | Revoke coordinator access. |
| POST | `/api/branches/inviteAdmin/{id}` | Tenant token + church Super Admin | Invite a branch administrator; this legacy route cannot delegate role appointments. |
| POST | `/api/branches/inviteCoordinator` | Tenant token / role checked | Invite a coordinator. |
| GET | `/api/branches/entitlements` | Tenant token | Retrieve branch entitlements. |
| GET | `/api/regions` | Tenant token | List regions. |
| GET | `/api/regions/show/{id}` | Tenant token | Retrieve a region. |
| POST | `/api/regions` | Tenant token | Create a region. |
| POST | `/api/regions/update/{id}` | Tenant token | Update a region. |
| POST | `/api/regions/delete/{id}` | Tenant token | Delete a region. |
| POST | `/api/regions/assignBranches/{id}` | Tenant token | Assign branches to a region. |
| POST | `/api/regions/removeBranch/{id}` | Tenant token | Remove a branch from a region. |
| GET | `/api/regions/supervisors/{id}` | Tenant token | List region supervisors. |
| POST | `/api/regions/assignSupervisor/{id}` | Tenant token | Assign a region supervisor. |
| POST | `/api/regions/revokeSupervisor/{id}` | Tenant token | Revoke a region supervisor assignment. |
| GET | `/api/regions/summary/{id}` | Tenant token | Retrieve region summary data. |

### Attendance and events

| Method | Route | Access | Purpose |
|---|---|---|---|
| GET | `/api/attendance` | Tenant token | List attendance sessions. |
| POST | `/api/attendance/createSession` | Tenant token / role checked | Create an attendance session. Requires a title, session date, and type. |
| GET | `/api/attendance/session/{id}` | Tenant token | Retrieve an attendance session. |
| POST | `/api/attendance/mark` | Tenant token / role checked | Record attendance marks. |
| GET | `/api/attendance/member/{memberId}` | Tenant token | Retrieve attendance for a member. |
| GET | `/api/attendance/summary` | Tenant token | Retrieve attendance summary data. |
| GET | `/api/events` | Tenant token | List events. |
| POST | `/api/events` | Tenant token / role checked | Create an event. |
| GET | `/api/events/show/{id}` | Tenant token | Retrieve an event. |
| POST | `/api/events/update/{id}` | Tenant token / role checked | Update an event. |
| GET | `/api/events/publicShow/{id}` | Public | Retrieve a public event. |
| POST | `/api/events/publicRegister` | Public | Register a guest for an event. Requires event and guest details. |
| GET | `/api/events/attendance/{eventId}` | Tenant token | Retrieve event attendance. |
| GET | `/api/events/registrations/{eventId}` | Tenant token | List event registrations. |
| POST | `/api/events/rsvp` | Tenant token | RSVP to an event. |
| POST | `/api/events/checkIn` | Tenant token / role checked | Check in a member to an event. |
| POST | `/api/events/checkInGuest` | Tenant token / role checked | Check in a guest registration. |

### Finance, approvals, and reports

| Method | Route | Access | Purpose |
|---|---|---|---|
| GET | `/api/finance/transactions` | Tenant token | List finance transactions. |
| POST | `/api/finance/transactions` | Tenant token / role checked | Create a transaction; receipt upload support is available through the controller. |
| GET | `/api/finance/receipt/{transactionId}` | Tenant token | Retrieve a transaction receipt. |
| GET | `/api/finance/summary` | Tenant token | Retrieve a finance summary. |
| GET/POST | `/api/finance/categories/{action}/{id?}` | Tenant token | List, create, update, or delete finance categories. Supported actions are `list`, `create`, `update`, and `delete`. |
| GET/POST | `/api/finance/accounts/{action}/{id?}` | Tenant token | List/show, create, update, or delete finance accounts. Supported actions are `list`, `show`, `create`, `update`, `delete`, and `tree`. |
| GET/POST | `/api/finance/budgetRequests/{action}/{id?}` | Tenant token / role checked | Manage budget requests. Actions include `list`, `create`, `show`, `submit`, `review`, `approve`, and `decline`. |
| GET | `/api/approvals` | Tenant token | List items awaiting approval by the current user's role. |
| GET | `/api/approvals/history/{entityType}/{entityId}` | Tenant token | Retrieve approval history for a supported entity. |
| POST | `/api/approvals/return/{entityType}/{entityId}` | Tenant token / role checked | Return an approval request to draft. |
| GET | `/api/reports/summary` | Tenant token | General report summary. |
| GET | `/api/reports/finance` | Tenant token | Finance report. |
| GET | `/api/reports/attendance` | Tenant token | Attendance report. |
| GET | `/api/reports/events` | Tenant token | Events report. |
| GET | `/api/reports/departments` | Tenant token | Departments report. |
| GET | `/api/reports/members` | Tenant token | Members report. |
| GET | `/api/reports/export` | Tenant token | Export report data. |

Report and list actions may accept date/filter parameters; consult their implementation for exact
supported query keys. Date ranges are validated by the report controller.

### Billing and communication

| Method | Route | Access | Purpose |
|---|---|---|---|
| GET | `/api/billing/plans` | Public | Available plans, currency, gateway, and trial/discount information. |
| GET | `/api/billing/status` | Tenant token / role checked | Current organization subscription status. |
| POST | `/api/billing/initializeCheckout` | Tenant token / role checked | Start checkout. Optional fields include `plan_key`, `billing_frequency`, `branch_id`, `email`, and `gateway`; amount is calculated server-side. |
| GET | `/api/billing/verifyPayment/{ref}` | Tenant token / role checked | Verify a payment reference for the current organization. |
| POST | `/api/billing/cancel` | Tenant token / role checked | Request subscription cancellation; optional `reason`. |
| GET | `/api/billing/history` | Tenant token / role checked | Retrieve billing history. |
| GET | `/api/billing/network` | Tenant token / role checked | Retrieve network billing details. |
| POST | `/api/billing/networkPreviewTransition` | Tenant token / role checked | Preview a network billing transition. |
| POST | `/api/billing/networkConfirmTransition` | Tenant token / role checked | Confirm a network billing transition. |
| POST | `/api/billing/inviteBranchAdministrator` | Tenant token + `billing.network.manage` | Create a `fellowship_admin` invitation directly in the selected child tenant. Body: `branch_tenant_id`, `email`, optional `first_name`. The invited user is not granted access until they accept the invitation; the resulting account belongs to the child tenant and can own it after conversion. Local/testing responses include the invitation link and token. |
| POST | `/api/billing/detachBranch` | Tenant token + `billing.network.manage` | Convert an attached Enterprise child branch into a standalone organization. Body: `branch_tenant_id`, `standalone_plan_key` (`starter` or `growth`), `confirm: true`, optional `notes`. Requires an active administrator already belonging to the child tenant. Sets that administrator as the new tenant owner, preserves tenant-scoped data, and writes detachment and billing audit history. Parent-funded branches require their own checkout; valid independently paid periods are preserved only when the selected plan matches. |
| GET | `/api/billing/entitlements` | Tenant token | Retrieve organization entitlements. |
| POST | `/api/billing/setEnterpriseEntitlement` | Platform permission | Grant enterprise entitlement (`platform.entitlements.manage`). |
| GET | `/api/communication/usage` | Tenant token | Retrieve communication usage. |
| POST | `/api/communication/estimate` | Tenant token | Estimate communication cost for a recipient count/channel. |
| GET | `/api/communication/channels` | Tenant token | Retrieve configured communication channels. |
| POST | `/api/communication/saveWhatsapp` | Tenant token | Save WhatsApp Business configuration. Requires WABA ID, phone number ID, and phone number. The controller's route comment says `/channels/whatsapp`, but the action-based router exposes the method at this path. |
| POST | `/api/communication/consent` | Tenant token | Update a member's channel consent. Requires a member ID and valid channel. |

### Follow-ups, flows, and notifications

| Method | Route | Access | Purpose |
|---|---|---|---|
| GET | `/api/members/followUps` | Tenant token / role checked | List follow-up workflows. |
| GET | `/api/members/followUp/{id}` | Tenant token | Retrieve follow-up details. |
| POST | `/api/members/followUp` | Tenant token / role checked | Create a draft follow-up workflow with a persisted `channel` (`email` or `sms`), audience, trigger, and steps. SMS dispatch requires an enabled gateway and explicit per-member opt-in; recipients without opt-in are skipped. |
| POST | `/api/members/followUp/{id}` | Tenant token / role checked | Update a follow-up workflow through the `followUp` dispatcher. |
| GET | `/api/members/getFollowUp/{id}` | Tenant token | Retrieve follow-up details through the direct `getFollowUp` action. |
| POST | `/api/members/createFollowUp` | Tenant token / role checked | Create a follow-up workflow through the direct `createFollowUp` action. |
| POST | `/api/members/updateFollowUp/{id}` | Tenant token / role checked | Update a follow-up workflow. |
| POST | `/api/members/activateFollowUp/{id}` | Tenant token / role checked | Activate a follow-up workflow. |
| POST | `/api/members/pauseFollowUp/{id}` | Tenant token / role checked | Pause a follow-up workflow. |
| POST | `/api/members/resumeFollowUp/{id}` | Tenant token / role checked | Resume a follow-up workflow. |
| POST | `/api/members/archiveFollowUp/{id}` | Tenant token / role checked | Archive a follow-up workflow. |
| DELETE | `/api/members/deleteFollowUp/{id}` | Tenant token / role checked | Delete a follow-up workflow. |
| POST | `/api/members/executeFollowUp/{id}` | Tenant token / role checked | Execute a follow-up workflow. |
| GET | `/api/members/followUpExecutions/{id}` | Tenant token | Retrieve workflow execution history. |
| GET | `/api/members/followUpAnalytics/{id}` | Tenant token | Retrieve workflow analytics. |
| GET | `/api/members/memberFollowUpHistory/{memberId}` | Tenant token | Retrieve a member's follow-up history. |
| GET | `/api/flows` | Tenant token | List flows. |
| POST | `/api/flows/save` | Tenant token | Create or save a flow. |
| GET | `/api/flows/show/{id}` | Tenant token | Retrieve a flow. |
| GET | `/api/flows/byKey/{flowKey}` | Tenant token | Retrieve a flow by key. |
| POST | `/api/flows/publish/{id}` | Action-level access check | Publish a flow. |
| POST | `/api/flows/archive/{id}` | Action-level access check | Archive a flow. |
| DELETE | `/api/flows/delete/{id}` | Tenant token / role checked | Delete a flow. |
| GET | `/api/notifications` | Tenant token | List notifications. |
| POST | `/api/notifications/read/{id}` | Tenant token | Mark a notification as read. |
| POST | `/api/notifications/readAll` | Tenant token | Mark all notifications as read. |
| GET | `/api/notifications/announcements` | Tenant token | Retrieve announcements. |

### Analytics and AI

| Method | Route | Access | Purpose |
|---|---|---|---|
| GET | `/api/intelligence/commandCenter` | Tenant token | Command-center analytics. |
| GET | `/api/intelligence/finance` | Tenant token | Finance analytics. |
| GET | `/api/intelligence/attendance` | Tenant token | Attendance analytics. |
| GET | `/api/intelligence/engagement` | Tenant token | Engagement analytics. |
| GET | `/api/intelligence/branches` | Tenant token | Branch analytics. |
| POST | `/api/ai/csvAnalyze` | Tenant token | Analyze CSV data. |
| POST | `/api/ai/generateInviteMessage` | Tenant token | Generate invitation message text. |
| GET | `/api/ai/attendanceSummary` | Tenant token | Generate an attendance summary. |
| GET | `/api/ai/monthlyReport` | Tenant token | Generate a monthly report. |
| GET | `/api/ai/financeSummary` | Tenant token | Generate a finance summary. |
| POST | `/api/ai/generateReport` | Tenant token | Generate a report. |
| POST | `/api/ai/writeAnnouncement` | Tenant token | Draft an announcement. |

### User messaging and webhooks

| Method | Route | Access | Purpose |
|---|---|---|---|
| GET | `/api/users/chats` | Controller-specific | Retrieve chat list. |
| GET | `/api/users/chatsunread_count` | Controller-specific | Retrieve unread chat count. |
| POST | `/api/users/messagesread` | Controller-specific | Mark messages as read. |
| GET | `/api/users/chatsuser` | Controller-specific | Retrieve chat users. |
| POST | `/api/users/messages` | Controller-specific | Send a message. |
| GET | `/api/users/messagesget` | Controller-specific | Retrieve messages. |
| GET | `/api/users/imageProxy` | Controller-specific | Proxy an image. |
| POST | `/api/webhooks/bachs` | Public callback; signature verified | Process a Bachs payment webhook. Send the original provider body and signature/timestamp headers. |
| POST | `/api/webhooks/vpay` | Public callback | Process a legacy VPay webhook. |
| POST | `/api/webhooks/sms/{tenantId?}` | Provider callback | Process an SMS delivery webhook. |
| POST | `/api/webhooks/delivery/{tenantId?}` | Provider callback | Alias for SMS delivery webhook processing. |
| POST | `/api/webhooks/{tenantId?}` | Provider callback | Default SMS webhook action. |

## Errors and implementation notes

- Common HTTP errors include `400` for invalid/missing input, `401` for missing or invalid
  credentials, `403` for insufficient access, `404` for missing or inaccessible resources,
  `409` for conflicts, `422` for validation failures, and `500` for server errors. Individual actions
  may use additional status codes.
- Most resource access is tenant-scoped. Branch, region, and member access may also depend on
  assignments and role.
- The `Authorization` header accepts the Bearer token scheme. Do not send secrets, payment
  credentials, or SMS provider credentials from a client.
- For exact request schemas, accepted filters, and action-specific status codes, use the relevant
  controller under `app/controllers` and its associated service/model implementation as the source
  of truth.


## Member contact uniqueness and cross-tenant matching

Member email and phone uniqueness is scoped to the owning tenant. The same contact details may be used by separate member records in different tenants; duplicate email or phone values inside one tenant are rejected with HTTP 409. Empty email/phone values are normalized to NULL.

When a new member's email or phone matches a member in another tenant, `POST /members` still proceeds. Its response data includes `member` and boolean `cross_tenant_contact_match`. The API does not disclose the other tenant's name or ID, the matched member, or any history. The frontend may display only a neutral matching-contact notice. This is a membership-record match, not a shared authentication account.

Migration `022_tenant_scoped_member_contact_uniqueness.sql` adds unique indexes on `members(tenant_id, email)` and `members(tenant_id, phone)`. Before applying it to a populated database, resolve duplicate contact values within each tenant. The migration runner performs this preflight before writing the migration's dirty-run marker. Cross-tenant duplicates are allowed.


## First Platform Owner initialization (one-time)

| Method | Route | Access | Purpose |
|---|---|---|---|
| POST | `/api/platform/initialSetup` | Public route + one-time setup key; HTTPS and approved Origin required | Creates the first `platform_owner` account for the configured initial owner. Requires `setup_key`, `password`, and `password_confirm`. Password must be at least 14 characters with no spaces. |

This route is deliberately separate from normal platform-admin provisioning. It is enabled only when `APP_ENV=production`, `DB_NAME` matches the approved production database, and the server config supplies `PLATFORM_OWNER_SETUP_KEY_SHA256` (the 64-character SHA-256 hash of the one-time key). For the cPanel deployment, add this hash to the `$productionEnvironment` array in the host-only `app/config/local.php`; that file exports entries to PHP's environment before `config.php` reads them. Do not add a second `define()` for this constant. The API takes a database advisory lock, verifies the platform identity schema, confirms that no Platform Owner or prior bootstrap audit record exists, and creates the account and audit record in one transaction. After success, further bootstrap attempts are rejected because the owner/audit record already exists. Never commit the raw setup key or its verifier. Remove the temporary verifier from the host-only `local.php` after the first owner has successfully signed in.


## Platform Owner Console — extended operations

The dedicated platform token is required for all `/api/platform/*` endpoints below. Tenant tokens are rejected.

| Method | Endpoint | Permission | Purpose |
|---|---|---|---|
| POST | `/api/platform/suspend-organization/{tenantId}` | `platform.organizations.suspend` | Suspend an organisation after explicit confirmation and a reason (10+ characters). |
| POST | `/api/platform/reactivate-organization/{tenantId}` | `platform.organizations.reactivate` | Restore the organisation's previous active/trial state after confirmation and a reason. |
| GET | `/api/platform/billing-analytics` | `platform.billing.read` | Payment transaction totals, trailing 12-month revenue, monthly collected revenue and plan breakdown. |
| GET | `/api/platform/diagnostics` | `platform.diagnostics.read` | Safe API, database, schema and runtime health checks; does not return credentials or infrastructure paths. |
| GET | `/api/platform/support-tickets` | `platform.support.read` | Filterable support queue. |
| GET | `/api/platform/support-ticket/{ticketId}` | `platform.support.read` | Ticket and conversation including internal notes. |
| POST | `/api/platform/update-support-ticket/{ticketId}` | `platform.support.manage` | Update status, priority, assignment, and add a public reply or private note. |

Suspension changes the tenant status to `suspended`; the existing tenant authentication guard denies sign-in and authenticated tenant API access. Suspension does not delete tenant data. The prior status is captured in the platform audit record and restored on reactivation.

### Tenant support endpoints

Authenticated tenant users can submit and follow support requests:

- `POST /api/support/create` — create a ticket with subject, category and message.
- `GET /api/support/my-tickets` — list tickets belonging to the authenticated tenant.
- `GET /api/support/ticket/{ticketId}` — view the ticket's public conversation (private platform notes are excluded).
- `POST /api/support/reply/{ticketId}` — add a public reply to an open ticket.

Support ticket schema is introduced by migration `033_platform_support_tickets.sql`. Platform replies marked internal are never returned by tenant support endpoints.

Revenue analytics are based on recorded successful payment transactions. Estimated monthly recurring revenue uses active monthly plan price or one-twelfth of the active annual plan price; reconcile against payment provider settlements and accounting records before using as official finance figures.
