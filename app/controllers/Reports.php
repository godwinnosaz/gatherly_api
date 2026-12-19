<?php

class Reports extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * GET /reports/summary
     * Returns general dashboard and organization summary metrics.
     */
    public function summary()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('reports.view');
        $this->authorizeAction('finance.view');
        $tenantId = $userData->tenant_id;

        $branch = $this->getEffectiveBranchContext(true);
        $branchId = $branch ? $branch->branch_id : null;
        $this->requireFinanceBranchScope($branchId, true);

        $totalMembers = $this->userModel->getMemberCount($tenantId, $branchId);
        $totalEvents = $this->userModel->getEventCount($tenantId, $branchId);
        $finStats = $this->userModel->getFinanceSummaryStats($tenantId, $branchId);
        $pendingBudget = $this->userModel->getPendingBudgetRequestsCount($tenantId, $branchId);
        $attendanceRate = $this->userModel->getGeneralAttendanceRate($tenantId, $branchId);

        ResponseHelper::success('General organization summary retrieved successfully', [
            'total_members' => $totalMembers,
            'total_events' => $totalEvents,
            'total_income' => $finStats['total_income'],
            'total_expense' => $finStats['total_expense'],
            'current_balance' => $finStats['current_balance'],
            'pending_budget_requests' => $pendingBudget,
            'attendance_rate' => $attendanceRate,
            'branch_id' => $branchId
        ]);
    }

    /**
     * GET /reports/finance
     * Returns date-bounded income, expenses, category breakdown, and transaction ledgers.
     */
    public function finance()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('finance.view');
        $tenantId = $userData->tenant_id;
        $branch = $this->getEffectiveBranchContext(true);
        $branchId = $branch ? $branch->branch_id : null;
        $this->requireFinanceBranchScope($branchId, true);

        // Parse date query parameters or default to trailing 30 days
        $startDate = $_GET['start_date'] ?? date('Y-m-d', strtotime('-30 days'));
        $endDate = $_GET['end_date'] ?? date('Y-m-d');
        $this->validateDateRange($startDate, $endDate);
        $accountId = isset($_GET['account_id']) && $_GET['account_id'] !== '' ? trim((string) $_GET['account_id']) : null;
        $categoryId = isset($_GET['category_id']) && $_GET['category_id'] !== '' ? trim((string) $_GET['category_id']) : null;

        if ($accountId !== null && !$this->userModel->getFinanceAccountById($accountId, $tenantId)) {
            ResponseHelper::error('Account not found', 404);
        }
        if ($categoryId !== null && !$this->userModel->getFinanceCategoryById($categoryId, $tenantId)) {
            ResponseHelper::error('Category not found', 404);
        }

        $report = $this->userModel->getFinanceReport($tenantId, $startDate, $endDate, $accountId, $categoryId, $branchId);
        
        ResponseHelper::success('Financial reports details retrieved successfully', array_merge([
            'start_date' => $startDate,
            'end_date' => $endDate
        ], $report));
    }

    /**
     * GET /reports/attendance
     * Returns date-bounded general and member-level attendance statistics.
     */
    public function attendance()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('reports.view');
        $this->requireOrganizationWideReportAccess($userData);
        $tenantId = $userData->tenant_id;

        // Parse date query parameters or default to trailing 30 days
        $startDate = $_GET['start_date'] ?? date('Y-m-d', strtotime('-30 days'));
        $endDate = $_GET['end_date'] ?? date('Y-m-d');
        $this->validateDateRange($startDate, $endDate);
        $deptId = isset($_GET['department_id']) && $_GET['department_id'] !== '' ? trim((string) $_GET['department_id']) : null;

        if ($deptId !== null && !$this->userModel->getDepartmentById($deptId, $tenantId)) {
            ResponseHelper::error('Department not found', 404);
        }

        $report = $this->userModel->getAttendanceReport($tenantId, $startDate, $endDate, $deptId);

        ResponseHelper::success('Attendance reports details retrieved successfully', array_merge([
            'start_date' => $startDate,
            'end_date' => $endDate
        ], $report));
    }

    /**
     * GET /reports/events
     * Returns upcoming vs. past events list and event attendance rate summaries.
     */
    public function events()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('reports.view');
        $this->requireOrganizationWideReportAccess($userData);
        $tenantId = $userData->tenant_id;

        $report = $this->userModel->getEventsReport($tenantId);

        ResponseHelper::success('Events reports details retrieved successfully', $report);
    }

    /**
     * GET /reports/departments
     * Returns count of departments, list of member tallies per department,
     * and department ledger account links.
     */
    public function departments()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('reports.view');
        $this->requireOrganizationWideReportAccess($userData);
        $tenantId = $userData->tenant_id;

        $report = $this->userModel->getDepartmentsReport($tenantId);

        ResponseHelper::success('Departments reports details retrieved successfully', $report);
    }

    /**
     * GET /reports/members
     * Returns member growth trends, status distribution, and top departments.
     * Optional: ?start_date=YYYY-MM-DD&end_date=YYYY-MM-DD
     */
    public function members()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('reports.view');
        $this->requireOrganizationWideReportAccess($userData);
        $tenantId = $userData->tenant_id;

        $startDate = $_GET['start_date'] ?? date('Y-m-d', strtotime('-365 days'));
        $endDate   = $_GET['end_date']   ?? date('Y-m-d');
        $this->validateDateRange($startDate, $endDate);

        $report = $this->userModel->getMemberGrowthReport($tenantId, $startDate, $endDate);

        ResponseHelper::success('Member growth report retrieved successfully', array_merge([
            'start_date' => $startDate,
            'end_date'   => $endDate
        ], $report));
    }

    /**
     * GET /reports/export
     * Query params:
     *   ?type=members|attendance|finance (default: members)
     *   ?start_date=YYYY-MM-DD
     *   ?end_date=YYYY-MM-DD
     *
     * Outputs CSV stream with tenant isolation.
     */
    public function export()
    {
        $userData = $this->RouteProtecion();
        $tenantId = $userData->tenant_id;
        $type = $_GET['type'] ?? 'members';
        if (!in_array($type, ['members', 'attendance', 'finance'], true)) {
            ResponseHelper::error('Unsupported export type', 422);
        }
        $branchId = null;
        if ($type === 'finance') {
            $this->authorizeAction('finance.view');
            $branch = $this->getEffectiveBranchContext(true);
            $branchId = $branch ? $branch->branch_id : null;
            $this->requireFinanceBranchScope($branchId, true);
        } elseif ($type === 'attendance') {
            $this->authorizeAction('reports.view');
            $this->requireOrganizationWideReportAccess($userData);
        } else {
            $this->requireOrganizationWideReportAccess($userData);
        }

        $startDate = $_GET['start_date'] ?? date('Y-m-d', strtotime('-365 days'));
        $endDate   = $_GET['end_date']   ?? date('Y-m-d');
        $this->validateDateRange($startDate, $endDate);

        $filename = "report_{$type}_" . date('Ymd_His') . ".csv";

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');

        if ($type === 'members') {
            fputcsv($out, ['Member ID', 'First Name', 'Last Name', 'Email', 'Phone', 'Status', 'Joined Date']);
            $members = $this->userModel->getMembersByTenant($tenantId);
            foreach ($members as $m) {
                fputcsv($out, [
                    $m->member_id,
                    $m->first_name,
                    $m->last_name,
                    $m->email,
                    $m->phone,
                    $m->status,
                    $m->created_at,
                ]);
            }
        } elseif ($type === 'attendance') {
            fputcsv($out, ['Session ID', 'Session Name', 'Session Date', 'Present Count', 'Absent Count', 'Attendance Rate']);
            $report = $this->userModel->getAttendanceReport($tenantId, $startDate, $endDate);
            $sessions = $report['sessions'] ?? $report['summary'] ?? [];
            if (is_array($sessions)) {
                foreach ($sessions as $s) {
                    $s = (object) $s;
                    fputcsv($out, [
                        $s->session_id ?? '',
                        $s->session_name ?? $s->name ?? '',
                        $s->session_date ?? '',
                        $s->present_count ?? 0,
                        $s->absent_count ?? 0,
                        $s->attendance_rate ?? '',
                    ]);
                }
            }
        } elseif ($type === 'finance') {
            fputcsv($out, ['Transaction ID', 'Type', 'Amount', 'Description', 'Date', 'Category']);
            $report = $this->userModel->getFinanceReport($tenantId, $startDate, $endDate, null, null, $branchId);
            $txns = $report['transactions'] ?? [];
            if (is_array($txns)) {
                foreach ($txns as $t) {
                    $t = (object) $t;
                    fputcsv($out, [
                        $t->transaction_id ?? $t->id ?? '',
                        $t->type ?? '',
                        $t->amount ?? 0,
                        $t->description ?? '',
                        $t->transaction_date ?? $t->created_at ?? '',
                        $t->category_name ?? '',
                    ]);
                }
            }
        }

        fclose($out);
        exit;
    }

    private function validateDateRange($startDate, $endDate)
    {
        foreach ([$startDate, $endDate] as $date) {
            if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                ResponseHelper::error('Dates must use YYYY-MM-DD format', 422);
            }
            $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            $dateErrors = DateTimeImmutable::getLastErrors();
            if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                ResponseHelper::error('A valid calendar date is required', 422);
            }
        }

        if ($startDate > $endDate) {
            ResponseHelper::error('start_date must be on or before end_date', 422);
        }
    }

    private function requireOrganizationWideReportAccess($userData)
    {
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Organization-wide report access denied', 403);
        }
    }
}

