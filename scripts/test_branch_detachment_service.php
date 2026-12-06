<?php
/**
 * Local, database-free tests for Enterprise branch-to-organization conversion.
 * Run: php scripts/test_branch_detachment_service.php
 */
require_once __DIR__ . '/../app/config/config.php';
require_once __DIR__ . '/../app/services/BillingService.php';

final class BranchDetachmentFakeDatabase
{
    public $parent;
    public $parentSubscription;
    public $branch;
    public $branchSubscription;
    public $branchAdmin;
    public $childCount = 0;
    public $executed = [];
    public $committed = false;
    public $rolledBack = false;
    private $sql = '';
    private $params = [];
    private $rowCount = 0;
    private $transaction = false;

    public function query(string $sql): void
    {
        $this->sql = $sql;
        $this->params = [];
        $this->rowCount = 0;
    }

    public function bind(string $key, $value): void
    {
        $this->params[$key] = $value;
    }

    public function single()
    {
        if (strpos($this->sql, 'SELECT plan_key, status FROM organization_subscriptions') !== false) {
            return $this->parentSubscription;
        }
        if (strpos($this->sql, 'SELECT tenant_id, parent_tenant_id, user_id, owner_user_id') !== false) {
            return $this->branch;
        }
        if (strpos($this->sql, 'SELECT tenant_id, parent_tenant_id, name, slug, branch_billing_mode') !== false) {
            return $this->parent;
        }
        if (strpos($this->sql, 'SELECT COUNT(*) AS child_count') !== false) {
            return (object)['child_count' => $this->childCount];
        }
        if (strpos($this->sql, 'SELECT user_id, name, email, role') !== false) {
            return $this->branchAdmin;
        }
        if (strpos($this->sql, 'SELECT * FROM organization_subscriptions') !== false) {
            return $this->branchSubscription;
        }
        throw new RuntimeException('Unexpected fake-database SELECT: ' . $this->sql);
    }

    public function execute(): bool
    {
        $this->executed[] = ['sql' => $this->sql, 'params' => $this->params];
        if (strpos($this->sql, 'UPDATE tenants') !== false) {
            $this->rowCount = 1;
        }
        return true;
    }

    public function rowCount(): int
    {
        return $this->rowCount;
    }

    public function beginTransaction(): bool
    {
        $this->transaction = true;
        return true;
    }

    public function commit(): bool
    {
        $this->transaction = false;
        $this->committed = true;
        return true;
    }

    public function rollBack(): bool
    {
        $this->transaction = false;
        $this->rolledBack = true;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->transaction;
    }
}

function makeBranchDetachmentDatabase(string $mode = 'parent', $subscription = null, bool $withAdmin = true): BranchDetachmentFakeDatabase
{
    $db = new BranchDetachmentFakeDatabase();
    $db->parent = (object)[
        'tenant_id' => 'parent-tenant',
        'parent_tenant_id' => null,
        'name' => 'Parent Fellowship',
        'slug' => 'parent-fellowship',
        'branch_billing_mode' => null,
        'billing_owner_tenant_id' => null,
    ];
    $db->parentSubscription = (object)['plan_key' => 'network', 'status' => 'active'];
    $db->branch = (object)[
        'tenant_id' => 'branch-tenant',
        'parent_tenant_id' => 'parent-tenant',
        'user_id' => 'branch-admin-user',
        'owner_user_id' => 'branch-admin-user',
        'name' => 'North Fellowship',
        'slug' => 'north-fellowship',
        'status' => 'active',
        'branch_billing_mode' => $mode,
        'billing_owner_tenant_id' => $mode === 'parent' ? 'parent-tenant' : 'branch-tenant',
        'location' => 'North',
        'contact_email' => 'north@example.test',
        'contact_phone' => null,
        'website' => null,
        'ministry_type' => null,
        'denomination' => null,
        'created_at' => '2026-01-01 00:00:00',
    ];
    $db->branchSubscription = $subscription;
    $db->branchAdmin = $withAdmin ? (object)[
        'user_id' => 'branch-admin-user',
        'name' => 'Branch Administrator',
        'email' => 'admin@example.test',
        'role' => 'fellowship_admin',
    ] : null;
    return $db;
}

function assertBranchTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

$serviceDb = makeBranchDetachmentDatabase('parent', null, true);
$result = (new BillingService($serviceDb))->detachBranchAsOrganization(
    'parent-tenant',
    'branch-tenant',
    'parent-admin-user',
    'growth',
    'Approved conversion'
);
assertBranchTest($serviceDb->committed && !$serviceDb->rolledBack, 'successful conversion commits once');
assertBranchTest($result['plan_key'] === 'growth' && $result['monthly_price'] === 3000, 'selected Growth plan is used');
assertBranchTest($result['requires_checkout'] === true && $result['subscription_status'] === 'expired', 'parent-funded branch requires its own checkout');
assertBranchTest($result['administrator_user_id'] === 'branch-admin-user', 'branch-owned administrator is returned');
assertBranchTest($result['preserved']['tenant_id_unchanged'] === true, 'tenant-scoped records retain their original tenant ID');
$tenantUpdate = array_values(array_filter($serviceDb->executed, static function ($entry) {
    return strpos($entry['sql'], 'UPDATE tenants') !== false;
}));
assertBranchTest(count($tenantUpdate) === 1, 'tenant relationship is detached exactly once');
assertBranchTest(($tenantUpdate[0]['params'][':admin_user_id'] ?? null) === 'branch-admin-user', 'branch administrator becomes tenant owner');
$subscriptionInsert = array_values(array_filter($serviceDb->executed, static function ($entry) {
    return strpos($entry['sql'], 'INSERT INTO organization_subscriptions') !== false;
}));
assertBranchTest(count($subscriptionInsert) === 1, 'missing standalone subscription is created in expired state');

$noAdminDb = makeBranchDetachmentDatabase('parent', null, false);
try {
    (new BillingService($noAdminDb))->detachBranchAsOrganization(
        'parent-tenant',
        'branch-tenant',
        'parent-admin-user',
        'starter'
    );
    throw new RuntimeException('A branch without its own administrator must not be detached.');
} catch (RuntimeException $e) {
    assertBranchTest(strpos($e->getMessage(), 'no active administrator') !== false, 'conversion blocks when branch has no active administrator');
}
assertBranchTest($noAdminDb->rolledBack && !$noAdminDb->committed, 'missing-administrator failure rolls back');
assertBranchTest(count(array_filter($noAdminDb->executed, static function ($entry) {
    return strpos($entry['sql'], 'UPDATE tenants') !== false;
})) === 0, 'missing-administrator failure makes no tenant changes');

$activeSubscription = (object)[
    'plan_key' => 'branch_starter',
    'status' => 'active',
    'current_period_ends_at' => date('Y-m-d H:i:s', time() + 86400),
    'trial_ends_at' => null,
];
$planChangeDb = makeBranchDetachmentDatabase('independent', $activeSubscription, true);
try {
    (new BillingService($planChangeDb))->detachBranchAsOrganization(
        'parent-tenant',
        'branch-tenant',
        'parent-admin-user',
        'growth'
    );
    throw new RuntimeException('An active independent subscription must not silently change plans.');
} catch (RuntimeException $e) {
    assertBranchTest(strpos($e->getMessage(), 'active independent subscription') !== false, 'active paid plan cannot be silently changed during conversion');
}
assertBranchTest($planChangeDb->rolledBack && !$planChangeDb->committed, 'active-plan mismatch rolls back');
assertBranchTest(count(array_filter($planChangeDb->executed, static function ($entry) {
    return strpos($entry['sql'], 'UPDATE tenants') !== false;
})) === 0, 'active-plan mismatch leaves parent relationship intact');

$unknownPeriodDb = makeBranchDetachmentDatabase('independent', (object)[
    'plan_key' => 'branch_starter',
    'status' => 'active',
    'current_period_ends_at' => null,
    'trial_ends_at' => null,
], true);
try {
    (new BillingService($unknownPeriodDb))->detachBranchAsOrganization(
        'parent-tenant',
        'branch-tenant',
        'parent-admin-user',
        'starter'
    );
    throw new RuntimeException('An active subscription without a paid-through date must not be detached.');
} catch (RuntimeException $e) {
    assertBranchTest(strpos($e->getMessage(), 'without a verifiable paid-through date') !== false, 'unknown active billing period blocks conversion');
}
assertBranchTest($unknownPeriodDb->rolledBack && !$unknownPeriodDb->committed, 'unknown billing period rolls back safely');

$preserveDb = makeBranchDetachmentDatabase('independent', (object)[
    'plan_key' => 'branch_growth',
    'status' => 'active',
    'current_period_ends_at' => date('Y-m-d H:i:s', time() + 86400),
    'trial_ends_at' => null,
], true);
$preservedResult = (new BillingService($preserveDb))->detachBranchAsOrganization(
    'parent-tenant',
    'branch-tenant',
    'parent-admin-user',
    'growth'
);
assertBranchTest($preservedResult['requires_checkout'] === false, 'matching active independent subscription retains paid access');
assertBranchTest($preservedResult['subscription_status'] === 'active', 'matching active subscription state is preserved');
$subscriptionUpdate = array_values(array_filter($preserveDb->executed, static function ($entry) {
    return strpos($entry['sql'], 'UPDATE organization_subscriptions') !== false;
}));
assertBranchTest(count($subscriptionUpdate) === 1 && strpos($subscriptionUpdate[0]['sql'], "status = 'expired'") === false, 'matching paid subscription is not expired');

echo 'RESULT: branch detachment service tests passed.' . PHP_EOL;
