<?php

class Intelligence extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * GET /intelligence/command-center
     * Leadership Command Center — high-level org KPIs and growth metrics.
     */
    public function commandCenter()
    {
        $userData = $this->RouteProtecion();
        $metrics = $this->userModel->getLeadershipMetrics($userData->tenant_id);
        ResponseHelper::success('Leadership metrics retrieved', $metrics);
    }

    /**
     * GET /intelligence/finance
     * Financial Intelligence — income/expense trends, categories, payment methods.
     */
    public function finance()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('finance.account.manage');
        $branch = $this->getEffectiveBranchContext(true);
        $branchId = $branch ? $branch->branch_id : null;
        $this->requireFinanceBranchScope($branchId);
        $analytics = $this->userModel->getFinanceIntelligence($userData->tenant_id, $branchId);
        ResponseHelper::success('Financial analytics retrieved', $analytics);
    }

    /**
     * GET /intelligence/attendance
     * Attendance Intelligence — 30-day KPIs, weekly trend, top/at-risk members.
     */
    public function attendance()
    {
        $userData = $this->RouteProtecion();
        $data = $this->userModel->getAttendanceIntelligence($userData->tenant_id);
        ResponseHelper::success('Attendance intelligence retrieved', $data);
    }

    /**
     * GET /intelligence/engagement
     * Member Engagement Report — engagement scores, inactivity alerts, distribution.
     * Optional query param: ?limit=50
     */
    public function engagement()
    {
        $userData = $this->RouteProtecion();
        $limit = isset($_GET['limit']) ? max(1, min(200, (int)$_GET['limit'])) : 50;
        $data = $this->userModel->getMemberEngagementReport($userData->tenant_id, $limit);
        ResponseHelper::success('Member engagement report retrieved', $data);
    }

    /**
     * GET /intelligence/branches
     * Branch Performance Overview — per-branch member counts and attendance rates.
     */
    public function branches()
    {
        $userData = $this->RouteProtecion();
        $data = $this->userModel->getBranchPerformanceMetrics($userData->tenant_id);
        ResponseHelper::success('Branch performance metrics retrieved', $data);
    }
}
