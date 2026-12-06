const { execSync } = require('child_process');

const BASE_URL = process.env.GATHERLY_BASE_URL || 'http://127.0.0.1:8113/index.php?url=api';
const MYSQL = process.env.GATHERLY_MYSQL || 'C:\\xampp\\mysql\\bin\\mysql.exe';
const DB_NAME = process.env.DB_NAME || 'gatherly_db';
const DB_USER = process.env.DB_USER || 'root';
const DB_PASS = process.env.DB_PASS || '';
const PASSWORD = process.env.GATHERLY_TEST_PASSWORD || 'Password123!';
const CLEANUP = process.env.GATHERLY_TEST_CLEANUP === '1';

const stamp = Date.now();
const emails = {
  admin: `pilot_admin_${stamp}@example.com`,
  president: `pilot_president_${stamp}@example.com`,
  secretary: `pilot_secretary_${stamp}@example.com`,
  finance: `pilot_finance_${stamp}@example.com`,
  pastor: `pilot_pastor_${stamp}@example.com`,
  unitHead: `pilot_unit_${stamp}@example.com`,
  member: `pilot_member_${stamp}@example.com`,
};

const state = {
  tenantId: null,
  tenantSlug: null,
  users: {},
  tokens: {},
  ids: {},
  results: [],
};

const log = {
  header: (title) => console.log(`\n=== ${title} ===`),
  info: (...args) => console.log('[INFO]', ...args),
  pass: (...args) => console.log('[PASS]', ...args),
  fail: (...args) => console.log('[FAIL]', ...args),
};

function mysqlArgs(sql) {
  const pass = DB_PASS ? ` -p${DB_PASS}` : '';
  return `-u ${DB_USER}${pass} -D ${DB_NAME} -e "${sql.replace(/"/g, '\\"').replace(/\n/g, ' ')}"`;
}

function runSQL(sql) {
  try {
    return execSync(`"${MYSQL}" ${mysqlArgs(sql)}`, { encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] }).trim();
  } catch (error) {
    log.info('SQL helper failed:', error.message);
    return '';
  }
}

function firstDataLine(output) {
  const lines = output.split('\n').map((line) => line.trim()).filter(Boolean);
  return lines.length > 1 ? lines[1] : '';
}

async function request(endpoint, method = 'GET', body = null, token = null) {
  const headers = { Accept: 'application/json' };
  const options = { method, headers };
  if (body !== null) {
    headers['Content-Type'] = 'application/json';
    options.body = JSON.stringify(body);
  }
  if (token) headers.Authorization = `Bearer ${token}`;

  let url = `${BASE_URL}${endpoint}`;
  if (BASE_URL.includes('?') && endpoint.includes('?')) {
    const [path, query] = endpoint.split('?');
    url = `${BASE_URL}${path}&${query}`;
  }
  const response = await fetch(url, options);
  const contentType = response.headers.get('content-type') || '';
  const text = await response.text();
  let data;
  try {
    data = text ? JSON.parse(text) : {};
  } catch {
    data = { status: false, message: `Non-JSON response: ${text.slice(0, 160)}` };
  }
  return { status: response.status, contentType, data };
}

function assertResult(name, condition, details = {}) {
  state.results.push({ name, ok: Boolean(condition), details });
  if (condition) {
    log.pass(name);
  } else {
    log.fail(name, details);
  }
}

function tokenFrom(res) {
  return res.data?.data?.access_token || res.data?.data?.token || res.data?.access_token || res.data?.token;
}

async function registerAndLogin() {
  log.header('Auth');
  const register = await request('/auth/register', 'POST', {
    email: emails.admin,
    password: PASSWORD,
    organization_name: `Pilot Fellowship ${stamp}`,
  });
  const payload = register.data?.data || {};
  state.tenantId = payload.tenant?.tenant_id || payload.tenant_id;
  state.tenantSlug = payload.tenant?.slug || payload.tenant_slug;
  state.users.admin = payload.user;
  state.tokens.admin = tokenFrom(register);

  assertResult('register returns token, user, tenant, role, roles', register.status < 300 && Boolean(state.tokens.admin && state.tenantId && payload.role && payload.roles), register.data);

  const login = await request('/auth/login', 'POST', { email: emails.admin, password: PASSWORD });
  state.tokens.admin = tokenFrom(login);
  assertResult('login returns access token', login.status === 200 && Boolean(state.tokens.admin), login.data);

  const me = await request('/auth/me', 'GET', null, state.tokens.admin);
  assertResult('/auth/me returns JSON and no password', me.status === 200 && me.contentType.includes('application/json') && !me.data?.data?.user?.password, me.data);
}

async function inviteAndAcceptUsers() {
  log.header('Invites');
  const invitees = [
    ['president', emails.president, 'President User'],
    ['secretary', emails.secretary, 'Secretary User'],
    ['finance_officer', emails.finance, 'Finance User'],
    ['pastor', emails.pastor, 'Pastor User'],
    ['unit_head', emails.unitHead, 'Unit Head'],
    ['member', emails.member, 'Member User'],
  ];

  for (const [role, email, name] of invitees) {
    const [first_name, last_name] = name.split(' ');
    const invite = await request('/members/create', 'POST', { email, first_name, last_name, role, status: 'pending' }, state.tokens.admin);
    const inviteToken = invite.data?.data?.invite_token || firstDataLine(runSQL(`SELECT token FROM invitations WHERE tenant_id='${state.tenantId}' AND email='${email}' ORDER BY id DESC LIMIT 1;`));
    assertResult(`invite created for ${role}`, invite.status === 200 && invite.data?.data?.invite_created === true && Boolean(inviteToken), invite.data);

    const verify = await request(`/auth/verifyInvite/${inviteToken}`);
    assertResult(`verify invite preserves ${role}`, verify.status === 200 && verify.data?.data?.role === role, verify.data);

    const accept = await request('/auth/acceptInvite', 'POST', { token: inviteToken, password: PASSWORD });
    assertResult(`accept invite for ${role}`, accept.status === 200 && Boolean(tokenFrom(accept)) && accept.data?.data?.role === role, accept.data);

    const login = await request('/auth/login', 'POST', { email, password: PASSWORD });
    state.tokens[role] = tokenFrom(login);
    state.users[role] = login.data?.data?.user;
    assertResult(`login as ${role}`, login.status === 200 && Boolean(state.tokens[role]), login.data);
  }

  const members = await request('/members', 'GET', null, state.tokens.admin);
  const memberRows = members.data?.data || [];
  const publicMember = memberRows.find((member) => member.email === emails.finance) || memberRows[0];
  state.ids.memberId = publicMember?.member_id || publicMember?.id;
  assertResult('members list includes invited users', members.status === 200 && memberRows.length >= invitees.length, { count: memberRows.length });
}

async function financeWorkflow() {
  log.header('Finance');
  const category = await request('/finance/categories/create', 'POST', {
    name: `Pilot Income ${stamp}`,
    type: 'income',
  }, state.tokens.finance_officer);
  state.ids.categoryId = category.data?.data?.category_id || category.data?.data?.id;
  assertResult('finance officer creates category', category.status === 201 && Boolean(state.ids.categoryId), category.data);

  const account = await request('/finance/accounts/create', 'POST', {
    account_name: `Pilot Main ${stamp}`,
    account_type: 'main',
    opening_balance: 0,
  }, state.tokens.finance_officer);
  state.ids.accountId = account.data?.data?.account_id || account.data?.data?.id;
  assertResult('finance officer creates account', account.status === 201 && Boolean(state.ids.accountId), account.data);

  const transaction = await request('/finance/createTransaction', 'POST', {
    amount: 5000,
    type: 'income',
    category_id: state.ids.categoryId,
    account_id: state.ids.accountId,
    description: 'Pilot Sunday Tithe',
    date: '2026-05-04',
    strict_mode: false,
    reference_number: `pilot-ref-${stamp}`,
  }, state.tokens.finance_officer);
  assertResult('finance officer creates transaction with reference_number', transaction.status === 200 && transaction.data?.data?.reference_number === `pilot-ref-${stamp}`, transaction.data);
}

async function budgetWorkflow() {
  log.header('Budget Approval');
  const budget = await request('/finance/budgetRequests/create', 'POST', {
    title: `Pilot Budget ${stamp}`,
    amount: 15000,
    purpose: 'Pilot workflow test',
    items: [{ item_name: 'Chairs', quantity: 3, unit_cost: 5000 }],
  }, state.tokens.unit_head);
  state.ids.requestId = budget.data?.data?.request_id || budget.data?.data?.id;
  assertResult('unit head creates budget request', budget.status === 201 && Boolean(state.ids.requestId), budget.data);

  const submit = await request(`/finance/budgetRequests/submit/${state.ids.requestId}`, 'POST', {}, state.tokens.unit_head);
  assertResult('unit head submits budget request', submit.status === 200 && submit.data?.data?.status === 'submitted', submit.data);

  const review = await request(`/finance/budgetRequests/review/${state.ids.requestId}`, 'POST', { comment: 'Secretary reviewed' }, state.tokens.secretary);
  assertResult('secretary reviews request', review.status === 200 && review.data?.data?.status === 'under_review', review.data);

  const approve = await request(`/finance/budgetRequests/approve/${state.ids.requestId}`, 'POST', { comment: 'President approved' }, state.tokens.president);
  assertResult('president approves request', approve.status === 200 && approve.data?.data?.status === 'approved', approve.data);

  const history = await request(`/approvals/history/budget_request/${state.ids.requestId}`, 'GET', null, state.tokens.president);
  const actions = (history.data?.data || []).map((item) => item.action);
  assertResult('approval history includes created -> submitted -> reviewed -> approved', ['created', 'submitted', 'reviewed', 'approved'].every((action) => actions.includes(action)), actions);
}

async function rbacDenials() {
  log.header('RBAC Denials');
  const memberFinance = await request('/finance/accounts', 'GET', null, state.tokens.member);
  assertResult('member cannot access finance accounts', memberFinance.status === 403, memberFinance.data);

  const unitApprove = await request(`/finance/budgetRequests/approve/${state.ids.requestId}`, 'POST', { comment: 'bad' }, state.tokens.unit_head);
  assertResult('unit_head cannot approve own request', unitApprove.status === 403, unitApprove.data);

  const secretaryApprove = await request(`/finance/budgetRequests/approve/${state.ids.requestId}`, 'POST', { comment: 'bad' }, state.tokens.secretary);
  assertResult('secretary cannot final approve', secretaryApprove.status === 403, secretaryApprove.data);

  const financeAssign = await request('/roles/assign', 'POST', { user_id: state.users.member?.user_id, role: 'pastor' }, state.tokens.finance_officer);
  assertResult('finance_officer cannot assign roles', financeAssign.status === 403, financeAssign.data);

  const pastorApprove = await request(`/finance/budgetRequests/approve/${state.ids.requestId}`, 'POST', { comment: 'bad' }, state.tokens.pastor);
  assertResult('pastor cannot final approve', pastorApprove.status === 403, pastorApprove.data);

  const presidentAssign = await request('/roles/assign', 'POST', { user_id: state.users.member?.user_id, role: 'secretary' }, state.tokens.president);
  assertResult('president cannot assign roles', presidentAssign.status === 403, presidentAssign.data);

  const superAssign = await request('/roles/assign', 'POST', { user_id: state.users.member?.user_id, role: 'member' }, state.tokens.admin);
  assertResult('super_admin can manage roles', superAssign.status === 200, superAssign.data);
}

async function notificationsAndPublicProfiles() {
  log.header('Notifications And Public Profiles');
  const notifications = await request('/notifications', 'GET', null, state.tokens.finance_officer);
  assertResult('notifications list returns tenant-scoped JSON', notifications.status === 200 && Array.isArray(notifications.data?.data), notifications.data);

  const readAll = await request('/notifications/readAll', 'POST', {}, state.tokens.finance_officer);
  assertResult('notifications readAll works', readAll.status === 200, readAll.data);

  const tenantProfile = await request(`/tenants/public-profile?tenant_id=${state.tenantId}`);
  assertResult('tenant public profile works without auth', tenantProfile.status === 200 && !JSON.stringify(tenantProfile.data).includes('password'), tenantProfile.data);

  if (state.ids.memberId) {
    const memberProfile = await request(`/members/public-profile/${state.ids.memberId}`);
    const text = JSON.stringify(memberProfile.data);
    assertResult('member public profile works without private fields', memberProfile.status === 200 && !text.includes('password') && !text.includes('access_token') && !text.includes(emails.finance), memberProfile.data);
  } else {
    assertResult('member public profile skipped because member_id was unavailable', false);
  }
}

function cleanupTenant() {
  if (!CLEANUP || !state.tenantId) return;
  log.header('Scoped Cleanup');
  const tables = [
    'notifications', 'approval_logs', 'budget_request_items', 'budget_requests', 'finances',
    'finance_accounts', 'fund_categories', 'user_roles', 'invitations', 'members',
    'departments', 'branding', 'flows', 'users', 'tenants',
  ];
  runSQL('SET FOREIGN_KEY_CHECKS = 0;');
  for (const table of tables) {
    runSQL(`DELETE FROM ${table} WHERE tenant_id='${state.tenantId}';`);
  }
  runSQL('SET FOREIGN_KEY_CHECKS = 1;');
  log.pass(`cleanup completed for tenant_id=${state.tenantId}`);
}

async function run() {
  try {
    log.info('Base URL:', BASE_URL);
    await registerAndLogin();
    await inviteAndAcceptUsers();
    await financeWorkflow();
    await budgetWorkflow();
    await rbacDenials();
    await notificationsAndPublicProfiles();
  } finally {
    cleanupTenant();
  }

  const failures = state.results.filter((result) => !result.ok);
  log.header('Summary');
  log.info(`${state.results.length - failures.length}/${state.results.length} checks passed`);
  if (failures.length) {
    console.error(JSON.stringify(failures, null, 2));
    process.exit(1);
  }
}

run().catch((error) => {
  console.error('[FATAL]', error);
  process.exit(1);
});
