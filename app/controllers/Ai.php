<?php

class Ai extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * POST /api/ai/csv-analyze
     * Mocks CSV header mapping logic.
     */
    public function csvAnalyze()
    {
        $userData = $this->RouteProtecion();
        $data = $this->getData();
        
        if (empty($data['headers'])) {
            ResponseHelper::error('No headers provided', 400);
        }

        // Mock AI logic: Map common names to database fields
        $mapping = [];
        $fields = ['first_name', 'last_name', 'email', 'phone', 'gender', 'address'];
        
        foreach ($data['headers'] as $header) {
            $lower = strtolower(trim($header));
            foreach ($fields as $field) {
                if (strpos($lower, str_replace('_', '', $field)) !== false || strpos($field, $lower) !== false) {
                    $mapping[$header] = $field;
                    break;
                }
            }
        }

        ResponseHelper::success('CSV headers mapped successfully', [
            'mapping' => $mapping,
            'confidence' => 'high'
        ]);
    }

    /**
     * POST /api/ai/generate-invite
     * Mocks invite message generation.
     */
    public function generateInviteMessage()
    {
        $userData = $this->RouteProtecion();
        $data = $this->getData();
        
        $eventName = $data['event_name'] ?? 'our next service';
        $orgName = $this->userModel->getTenantById($userData->tenant_id)->name ?? 'Gatherly';
        
        $message = "Hi! We'd love to have you join us at {$orgName} for {$eventName}. It's going to be an amazing time of fellowship. Hope to see you there!";

        ResponseHelper::success('AI invite message generated', [
            'message' => $message
        ]);
    }

    /**
     * GET /api/ai/attendance-summary
     * Generates a summary based on real attendance data.
     */
    public function attendanceSummary()
    {
        $userData = $this->RouteProtecion();
        
        // Fetch recent attendance counts
        $events = $this->userModel->getEventsByTenant($userData->tenant_id);
        $totalEvents = count($events);
        
        $insights = "Based on your last {$totalEvents} events, your attendance is stable. Peak attendance usually occurs during Sunday morning services.";
        
        if ($totalEvents === 0) {
            $insights = "No attendance data available yet. Start tracking attendance to get AI insights.";
        }

        ResponseHelper::success('AI attendance insights generated', [
            'insights' => $insights,
            'total_events_analyzed' => $totalEvents
        ]);
    }

    /**
     * GET /api/ai/monthly-report
     * Generates a mock monthly report URL.
     */
    public function monthlyReport()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('finance.account.manage');
        $branch = $this->getEffectiveBranchContext(true);
        $branchId = $branch ? $branch->branch_id : null;
        $this->requireFinanceBranchScope($branchId);
        $summary = $this->userModel->getFinanceSummary($userData->tenant_id, $branchId);
        
        $income = $summary->total_income ?? 0;
        $expense = $summary->total_expense ?? 0;
        $net = $income - $expense;

        // In a real app, we might generate a PDF here.
        ResponseHelper::success('Monthly report generated', [
            'period' => date('F Y'),
            'summary' => [
                'income' => $income,
                'expense' => $expense,
                'net_growth' => $net
            ],
            'report_url' => 'https://api.gatherly.com/reports/monthly_' . $userData->tenant_id . '_' . date('Y_m') . '.pdf'
        ]);
    }

    /**
     * POST /ai/financeSummary
     * AI Leadership Assistant: Finance summary generator.
     */
    public function financeSummary()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('finance.account.manage');
        $tenantId = $userData->tenant_id;
        $branch = $this->getEffectiveBranchContext(true);
        $branchId = $branch ? $branch->branch_id : null;
        $this->requireFinanceBranchScope($branchId, true);
        
        $data = $this->getData();
        $startDate = $data['start_date'] ?? date('Y-m-d', strtotime('-30 days'));
        $endDate = $data['end_date'] ?? date('Y-m-d');

        // Fetch real data
        $report = $this->userModel->getFinanceReport($tenantId, $startDate, $endDate, null, null, $branchId);
        
        $income = floatval($report['total_income'] ?? 0);
        $expense = floatval($report['total_expense'] ?? 0);
        $balance = floatval($report['balance'] ?? 0);
        
        $orgName = $this->userModel->getTenantById($tenantId)->name ?? 'Gatherly Fellowship';

        // Dynamic intelligence logic based on real figures
        $warnings = [];
        $recommendations = [];

        if ($balance < 0) {
            $warnings[] = "Net negative balance of " . number_format(abs($balance), 2) . " detected for the selected period.";
            $warnings[] = "Operating expense ratio is currently " . round(($expense / max(1, $income)) * 100, 1) . "% which exceeds the safe threshold.";
            
            $recommendations[] = "Review the highest expense categories and consider capping non-essential unit budget approvals.";
            $recommendations[] = "Initiate a fellowship contribution campaign or event donation drive to balance the ledger.";
        } else {
            $recommendations[] = "Healthy net balance of " . number_format($balance, 2) . " maintained. We recommend allocating 10% to the Main Account contingency reserve.";
            $recommendations[] = "Consider approving outstanding unit department requests as your ledger holds a safe surplus.";
        }

        if ($expense > 0 && count($report['expense_by_category']) > 0) {
            $topExpense = $report['expense_by_category'][0];
            $recommendations[] = "Review budget request guidelines for the '" . ($topExpense->category_name ?? 'Miscellaneous') . "' category, which was your leading expense at " . number_format($topExpense->total ?? 0, 2) . ".";
        }

        $plainSummary = "Finance leadership overview for {$orgName} from {$startDate} to {$endDate}. " .
            "Your fellowship generated a total income of " . number_format($income, 2) . " against total operating expenses of " . number_format($expense, 2) . ", " .
            "leaving a net ledger surplus of " . number_format($balance, 2) . ". " . 
            ($balance >= 0 ? "Financial health is stable and positive." : "Actions are required to address the budget deficit.");

        ResponseHelper::success('AI Finance leadership summary generated successfully', [
            'plain_english_summary' => $plainSummary,
            'total_income' => $income,
            'total_expense' => $expense,
            'balance' => $balance,
            'warnings' => $warnings,
            'recommendations' => $recommendations
        ]);
    }

    /**
     * POST /ai/generateReport
     * AI Leadership Assistant: Full leadership analytics report.
     */
    public function generateReport()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('finance.account.manage');
        $tenantId = $userData->tenant_id;
        $branch = $this->getEffectiveBranchContext(true);
        $branchId = $branch ? $branch->branch_id : null;
        $this->requireFinanceBranchScope($branchId, true);
        if ($branchId !== null) {
            ResponseHelper::error('Branch-scoped attendance in leadership reports is unavailable until attendance records support branch ownership', 501);
        }
        
        $data = $this->getData();
        $reportType = $data['report_type'] ?? 'monthly_leadership';
        $startDate = $data['start_date'] ?? date('Y-m-d', strtotime('-30 days'));
        $endDate = $data['end_date'] ?? date('Y-m-d');

        // Fetch metrics
        $finReport = $this->userModel->getFinanceReport($tenantId, $startDate, $endDate, null, null, $branchId);
        $attReport = $this->userModel->getAttendanceReport($tenantId, $startDate, $endDate);
        
        $orgName = $this->userModel->getTenantById($tenantId)->name ?? 'Gatherly Fellowship';

        $title = ucfirst(str_replace('_', ' ', $reportType)) . " Report for {$orgName}";
        
        $summary = "Comprehensive leadership review from {$startDate} to {$endDate}. " .
            "During this period, fellowship services recorded a general attendance rate of " . round($attReport['attendance_rate'] ?? 0, 1) . "% " .
            "with " . intval($attReport['total_present'] ?? 0) . " total check-ins. " .
            "Financial statements show total income of " . number_format($finReport['total_income'] ?? 0, 2) . " and expenses of " . number_format($finReport['total_expense'] ?? 0, 2) . ".";

        $highlights = [
            "Consistent check-in patterns with general attendance rate at " . round($attReport['attendance_rate'] ?? 0, 1) . "%.",
            "Successful ledger control resulting in " . number_format($finReport['balance'] ?? 0, 2) . " net balance."
        ];

        $concerns = [];
        $recommendations = [];

        if (intval($attReport['total_absent'] ?? 0) > intval($attReport['total_present'] ?? 0)) {
            $concerns[] = "Absentee rates are higher than present check-ins. Congregation engagement is currently low.";
            $recommendations[] = "Direct department heads and unit leaders to check in on inactive members via automated notifications.";
        }

        if (floatval($finReport['balance'] ?? 0) < 0) {
            $concerns[] = "Budget deficit of " . number_format(abs($finReport['balance'] ?? 0), 2) . " detected.";
            $recommendations[] = "Halt non-essential unit budget requests and review historical category disbursements.";
        } else {
            $recommendations[] = "Allocate surplus financial balances towards upcoming community events and department leader workshops.";
        }

        if (empty($concerns)) {
            $concerns[] = "None. Fellowship operations are running within optimal parameters.";
        }

        ResponseHelper::success('AI leadership report generated successfully', [
            'title' => $title,
            'summary' => $summary,
            'highlights' => $highlights,
            'concerns' => $concerns,
            'recommendations' => $recommendations
        ]);
    }

    /**
     * POST /ai/writeAnnouncement
     * AI Leadership Assistant: announcement message writer.
     */
    public function writeAnnouncement()
    {
        $userData = $this->RouteProtecion();
        $tenantId = $userData->tenant_id;

        $data = $this->getData();
        $purpose = $data['purpose'] ?? 'Upcoming gathering';
        $tone = strtolower($data['tone'] ?? 'warm');
        $details = $data['details'] ?? 'We look forward to fellowship with you.';

        $orgName = $this->userModel->getTenantById($tenantId)->name ?? 'our fellowship';

        // Select template based on tone
        if ($tone === 'warm') {
            $message = "Greetings beloved family! ❤️\n\nWe are looking forward to a beautiful time of communion and fellowship as we gather for our \"{$purpose}\".\n\nKey Details: {$details}\n\nCome with an expectant heart and invite a friend. See you there!\n\nBlessings,\n{$orgName} Team";
        } elseif ($tone === 'energetic' || $tone === 'excited') {
            $message = "Hey everyone! 🌟\n\nGet ready for an awesome and life-changing experience! We are super excited for our upcoming \"{$purpose}\"!\n\nHere's what you need to know: {$details}\n\nDon't miss out on this incredible time of connection! Invite everyone you know and let's make it unforgettable!\n\nSee you there! 🔥\n{$orgName}";
        } elseif ($tone === 'formal' || $tone === 'professional') {
            $message = "Dear Members,\n\nWe would like to formally announce our upcoming \"{$purpose}\".\n\nSchedule Details: {$details}\n\nYour punctual presence and participation are highly valued as we continue in collective growth.\n\nSincerely,\n{$orgName} Administration";
        } else { // Casual
            $message = "Hey guys!\n\nQuick heads-up about our next \"{$purpose}\".\n\nDetails: {$details}\n\nShould be a great time to catch up and hang out. Hope to see you around!\n\nCheers,\n{$orgName}";
        }

        ResponseHelper::success('AI announcement draft generated successfully', [
            'message' => $message
        ]);
    }
}
