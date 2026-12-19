<?php

class Finance extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    private function requireTenantFinanceManagement(): void
    {
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Finance structure management requires an organization-wide role assignment', 403);
        }
    }

    /**
     * GET /api/finance/transactions
     * Retrieve a list of financial transactions (income and expenses).
     */
    public function transactions()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('finance.view');
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : null;
        $limit = isset($_GET['limit']) ? min(200, max(1, (int)$_GET['limit'])) : null;
        $type = isset($_GET['type']) ? trim((string)$_GET['type']) : null;
        $accountId = isset($_GET['account_id']) ? trim((string)$_GET['account_id']) : null;

        $branch = $this->getEffectiveBranchContext(false);
        $branchId = $branch ? $branch->branch_id : null;
        $this->requireFinanceBranchScope($branchId);

        if ($page !== null || $limit !== null || $type !== null || $accountId !== null || $branchId !== null) {
            $effectiveLimit = $limit ?: 50;
            $effectivePage = $page ?: 1;
            $offset = ($effectivePage - 1) * $effectiveLimit;

            $total = $this->userModel->getTransactionsCount($userData->tenant_id, $type, $accountId, $branchId);
            $transactions = $this->userModel->getTransactionsByTenantPaginated($userData->tenant_id, $effectiveLimit, $offset, $type, $accountId, $branchId);

            ResponseHelper::success('Transactions retrieved', $transactions, 200, [
                'pagination' => [
                    'total' => $total,
                    'page' => $effectivePage,
                    'limit' => $effectiveLimit,
                    'pages' => ceil($total / $effectiveLimit) ?: 1,
                ]
            ]);
        }

        $transactions = $this->userModel->getTransactionsByTenant($userData->tenant_id);
        ResponseHelper::success('Transactions retrieved', $transactions);
    }

    /**
     * POST /api/finance/transactions
     * Record a new financial transaction.
     */
    public function createTransaction()
    {
        $userData = $this->RouteProtecion();
        $this->requireActiveSubscription();
        $actorUserId = $userData->user_id ?? $userData->id;
        $data = $this->getData();
        $receiptUpload = $_FILES['receipt_file'] ?? null;
        if ($receiptUpload && (int) ($receiptUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
            && (int) ($receiptUpload['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            ResponseHelper::error('Receipt upload failed: ' . $this->receiptUploadError((int) $receiptUpload['error']), 422);
        }
        $hasReceipt = $receiptUpload && (int) ($receiptUpload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;
        if ($hasReceipt && !$this->userModel->supportsFinanceReceiptProofs()) {
            ResponseHelper::error('Receipt storage is not enabled yet. Apply the finance receipt migration first.', 503);
        }

        // Support category_id or legacy category field
        $categoryId = $data['category_id'] ?? $data['category'] ?? null;
        if (!isset($data['amount']) || !is_numeric($data['amount']) || (float) $data['amount'] <= 0 || empty($data['type']) || empty($categoryId)) {
            ResponseHelper::error('Missing required fields (amount, type, category_id)', 400);
        }

        if (!in_array($data['type'], ['income', 'expense'])) {
            ResponseHelper::error('Transaction type must be income or expense', 400);
        }

        if (!$this->userModel->getFinanceCategoryById($categoryId, $userData->tenant_id)) {
            ResponseHelper::error('Requested category not found or access denied', 404);
        }
        if (!empty($data['member_id']) && !$this->userModel->getMemberById($data['member_id'], $userData->tenant_id)) {
            ResponseHelper::error('Member not found or access denied', 404);
        }

        $this->authorizeAction('finance.transaction.create');
        $branch = $this->getEffectiveBranchContext(false);
        $branchId = $branch ? $branch->branch_id : null;
        $this->requireFinanceBranchScope($branchId, true);

        // Resolve account_id
        $accountId = $data['account_id'] ?? null;
        if (empty($accountId)) {
            if ($branchId !== null) {
                ResponseHelper::error('A branch-owned finance account is required for branch-scoped transactions', 422);
            }
            $accountId = $this->userModel->getOrCreateMainAccount($userData->tenant_id, $actorUserId);
            if (!$accountId) {
                ResponseHelper::error('Failed to resolve organization main account', 500);
            }
        } else {
            $account = $this->userModel->getFinanceAccountById($accountId, $userData->tenant_id);
            if (!$account || ($branchId !== null && (string) ($account->branch_id ?? '') !== (string) $branchId)) {
                ResponseHelper::error('Requested account not found or access denied', 404);
            }
        }

        // Strict Mode Check & Warning
        $warningMessage = null;
        if ($data['type'] === 'expense') {
            $account = $this->userModel->getFinanceAccountById($accountId, $userData->tenant_id);
            if ($account) {
                $newBalance = $account->current_balance - $data['amount'];
                if ($newBalance < 0) {
                    if (!empty($data['strict_mode'])) {
                        ResponseHelper::error('Transaction rejected: Strict mode is enabled and this transaction would result in a negative balance.', 400);
                    }
                    $warningMessage = 'Warning: This transaction has resulted in a negative balance for the account.';
                }
            }
        }

        $data['tenant_id'] = $userData->tenant_id;
        $data['branch_id'] = $branchId;
        $data['category_id'] = $categoryId;
        $data['account_id'] = $accountId;
        $data['recorded_by'] = $actorUserId;
        $data['date'] = $data['date'] ?? date('Y-m-d H:i:s');
        $data['reference_number'] = $this->generateTransactionReference($data['date']);

        $storedReceipt = null;
        if ($hasReceipt) {
            try {
                $storedReceipt = FinanceReceiptStorage::store($receiptUpload, (string) $userData->tenant_id);
                $data['receipt_path'] = $storedReceipt['filename'];
                $data['receipt_mime_type'] = $storedReceipt['mime_type'];
            } catch (InvalidArgumentException $e) {
                ResponseHelper::error($e->getMessage(), 422);
            } catch (Throwable $e) {
                error_log('Finance receipt storage failed: ' . $e->getMessage());
                ResponseHelper::error('Receipt could not be saved. The transaction was not recorded.', 500);
            }
        }

        if ($this->userModel->recordTransactionAtomically($data)) {
            $responsePayload = [
                'account_id' => $accountId,
                'reference_number' => $data['reference_number']
            ];
            if ($warningMessage) {
                $responsePayload['warning'] = $warningMessage;
            }
            if ($storedReceipt) {
                $responsePayload['receipt_attached'] = true;
            }

            ResponseHelper::success('Transaction recorded successfully', $responsePayload);
        } else {
            if ($storedReceipt) {
                try {
                    FinanceReceiptStorage::delete((string) $userData->tenant_id, $storedReceipt['filename']);
                } catch (Throwable $cleanupError) {
                    error_log('Orphan finance receipt cleanup failed: ' . $cleanupError->getMessage());
                }
            }
            ResponseHelper::error('Failed to record transaction', 500);
        }
    }

    public function receipt($transactionId = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('finance.view');
        $branch = $this->getEffectiveBranchContext(false);
        $branchId = $branch ? $branch->branch_id : null;
        $this->requireFinanceBranchScope($branchId);
        if (!$transactionId) {
            ResponseHelper::error('Transaction ID is required', 400);
        }

        $receipt = $this->userModel->getFinanceReceipt((string) $transactionId, (string) $userData->tenant_id, $branchId);
        if (!$receipt || empty($receipt->receipt_path)) {
            ResponseHelper::error('Receipt not found for this transaction', 404);
        }

        try {
            $path = FinanceReceiptStorage::pathFor((string) $userData->tenant_id, (string) $receipt->receipt_path);
        } catch (InvalidArgumentException $e) {
            ResponseHelper::error('Receipt reference is invalid', 404);
        }
        if (!is_file($path) || !is_readable($path)) {
            ResponseHelper::error('Receipt file is unavailable', 404);
        }

        $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
        $mimeType = (string) ($receipt->receipt_mime_type ?? '');
        if (!in_array($mimeType, $allowedMimeTypes, true)) {
            ResponseHelper::error('Receipt file type is invalid', 415);
        }

        if (ob_get_level() > 0) {
            ob_clean();
        }
        header('Content-Type: ' . $mimeType);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: inline; filename="transaction-receipt.' . ($mimeType === 'application/pdf' ? 'pdf' : substr($mimeType, 6)) . '"');
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    private function receiptUploadError(int $errorCode): string
    {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'file exceeds the server upload size limit',
            UPLOAD_ERR_FORM_SIZE => 'file exceeds the allowed size',
            UPLOAD_ERR_PARTIAL => 'file upload was incomplete',
            UPLOAD_ERR_NO_TMP_DIR => 'server upload storage is unavailable',
            UPLOAD_ERR_CANT_WRITE => 'server could not receive the file',
            UPLOAD_ERR_EXTENSION => 'server rejected the file',
        ];
        return $messages[$errorCode] ?? 'invalid file upload';
    }

    private function generateTransactionReference(string $transactionDate): string
    {
        $timestamp = strtotime($transactionDate);
        $datePart = date('Ymd', $timestamp === false ? time() : $timestamp);
        return 'GTH-' . $datePart . '-' . strtoupper(bin2hex(random_bytes(6)));
    }

    /**
     * GET /api/finance/summary
     * Get a high-level financial overview (Total Income, Expenses, and Balance).
     */
    public function summary()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('finance.view');
        $branch = $this->getEffectiveBranchContext(true);
        $branchId = $branch ? $branch->branch_id : null;
        $this->requireFinanceBranchScope($branchId, true);

        $summaryData = $this->userModel->getFinanceSummary($userData->tenant_id, $branchId);
        
        $totalIncome = (float)($summaryData->total_income ?? 0.00);
        $totalExpense = (float)($summaryData->total_expense ?? 0.00);
        $balance = $totalIncome - $totalExpense;

        $recentTransactions = $this->userModel->getRecentTransactions($userData->tenant_id, 5, $branchId);
        $accounts = $this->userModel->getFinanceAccounts($userData->tenant_id, $branchId);

        ResponseHelper::success('Finance summary retrieved successfully', [
            'total_income' => $totalIncome,
            'total_expense' => $totalExpense,
            'balance' => $balance,
            'recent_transactions' => $recentTransactions,
            'account_summary' => $accounts,
            'branch_id' => $branchId
        ]);
    }

    /**
     * Entrypoint orchestrator for /finance/categories sub-routing
     */
    public function categories($action = null, $id = null)
    {
        $userData = $this->RouteProtecion();

        if ($action === null) {
            $this->listCategories($userData);
        } elseif ($action === 'create') {
            $this->createCategory($userData);
        } elseif ($action === 'update') {
            $this->updateCategory($id, $userData);
        } elseif ($action === 'delete') {
            $this->deleteCategory($id, $userData);
        } else {
            ResponseHelper::error('Invalid action', 400);
        }
    }

    private function listCategories($userData)
    {
        $this->authorizeAction('finance.view');
        $categories = $this->userModel->getFinanceCategories($userData->tenant_id);
        
        $grouped = [
            'income' => [],
            'expense' => []
        ];

        foreach ($categories as $cat) {
            if ($cat->type === 'income') {
                $grouped['income'][] = $cat;
            } elseif ($cat->type === 'expense') {
                $grouped['expense'][] = $cat;
            }
        }

        ResponseHelper::success('Finance categories retrieved successfully', $grouped);
    }

    private function createCategory($userData)
    {
        $this->authorizeAction('finance.account.manage');
        $this->requireTenantFinanceManagement();
        $data = $this->getData();
        if (empty($data['name']) || empty($data['type'])) {
            ResponseHelper::error('Category name and type are required', 400);
        }

        if (!in_array($data['type'], ['income', 'expense'])) {
            ResponseHelper::error('Category type must be income or expense', 400);
        }

        $categoryId = $this->userModel->createFinanceCategory($userData->tenant_id, $data);
        if ($categoryId) {
            $newCategory = $this->userModel->getFinanceCategoryById($categoryId, $userData->tenant_id);
            ResponseHelper::success('Finance category created successfully', $newCategory, 201);
        } else {
            ResponseHelper::error('Failed to create finance category', 500);
        }
    }

    private function updateCategory($id, $userData)
    {
        $this->authorizeAction('finance.account.manage');
        $this->requireTenantFinanceManagement();
        if (!$id) {
            ResponseHelper::error('Category ID is required', 400);
        }

        $existing = $this->userModel->getFinanceCategoryById($id, $userData->tenant_id);
        if (!$existing) {
            ResponseHelper::error('Finance category not found or access denied', 404);
        }

        if ($existing->is_default == 1) {
            ResponseHelper::error('Global default categories cannot be modified', 403);
        }

        $data = $this->getData();
        if (empty($data['name']) || empty($data['type'])) {
            ResponseHelper::error('Category name and type are required', 400);
        }

        if (!in_array($data['type'], ['income', 'expense'])) {
            ResponseHelper::error('Category type must be income or expense', 400);
        }

        if ($this->userModel->updateFinanceCategory($id, $userData->tenant_id, $data)) {
            $updated = $this->userModel->getFinanceCategoryById($id, $userData->tenant_id);
            ResponseHelper::success('Finance category updated successfully', $updated);
        } else {
            ResponseHelper::error('Failed to update finance category', 500);
        }
    }

    private function deleteCategory($id, $userData)
    {
        $this->authorizeAction('finance.account.manage');
        $this->requireTenantFinanceManagement();
        if (!$id) {
            ResponseHelper::error('Category ID is required', 400);
        }

        $existing = $this->userModel->getFinanceCategoryById($id, $userData->tenant_id);
        if (!$existing) {
            ResponseHelper::error('Finance category not found or access denied', 404);
        }

        if ($existing->is_default == 1) {
            ResponseHelper::error('Global default categories cannot be deleted', 403);
        }

        if ($this->userModel->deleteFinanceCategory($id, $userData->tenant_id)) {
            ResponseHelper::success('Finance category deleted successfully');
        } else {
            ResponseHelper::error('Failed to delete finance category', 500);
        }
    }

    /**
     * Entrypoint orchestrator for /finance/accounts sub-routing
     */
    public function accounts($action = null, $id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('finance.account.manage');
        $branch = $this->getEffectiveBranchContext(true);
        if ($branch) {
            ResponseHelper::error('Branch-scoped finance account access is unavailable until account ownership is supported', 501);
        }

        $data['user_id'] = $userData->user_id ?? $userData->id;

        if ($action === null) {
            $this->listAccounts($userData);
        } elseif ($action === 'create') {
            $this->createAccount($userData);
        } elseif ($action === 'show') {
            $this->showAccount($id, $userData);
        } elseif ($action === 'update') {
            $this->updateAccount($id, $userData);
        } elseif ($action === 'delete') {
            $this->deleteAccount($id, $userData);
        } elseif ($action === 'tree') {
            $this->getAccountsTree($userData);
        } else {
            ResponseHelper::error('Invalid action', 400);
        }
    }

    private function listAccounts($userData)
    {
        $accounts = $this->userModel->getFinanceAccounts($userData->tenant_id);
        ResponseHelper::success('Finance accounts retrieved successfully', $accounts);
    }

    private function createAccount($userData)
    {
        $this->authorizeAction('finance.account.manage');
        $data = $this->getData();
        if (empty($data['account_name']) || empty($data['account_type'])) {
            ResponseHelper::error('Account name and account type are required', 400);
        }

        if (!in_array($data['account_type'], ['main', 'unit', 'sub_account'])) {
            ResponseHelper::error('Account type must be main, unit, or sub_account', 400);
        }

        if (!empty($data['parent_id'])) {
            $parent = $this->userModel->getFinanceAccountById($data['parent_id'], $userData->tenant_id);
            if (!$parent) {
                ResponseHelper::error('Parent account not found or does not belong to your organization', 400);
            }
        }

        if (!empty($data['department_id'])) {
            $dept = $this->userModel->getDepartmentById($data['department_id'], $userData->tenant_id);
            if (!$dept) {
                ResponseHelper::error('Department not found or does not belong to your organization', 400);
            }
        }

        $actorUserId = $userData->user_id ?? $userData->id;
        $accountId = $this->userModel->createFinanceAccount($userData->tenant_id, $actorUserId, $data);
        if ($accountId) {
            $newAccount = $this->userModel->getFinanceAccountById($accountId, $userData->tenant_id);
            ResponseHelper::success('Finance account created successfully', $newAccount, 201);
        } else {
            ResponseHelper::error('Failed to create finance account', 500);
        }
    }

    private function showAccount($id, $userData)
    {
        if (!$id) {
            ResponseHelper::error('Account ID is required', 400);
        }

        $account = $this->userModel->getFinanceAccountById($id, $userData->tenant_id);
        if (!$account) {
            ResponseHelper::error('Finance account not found or access denied', 404);
        }

        $recentTransactions = [];
        if (!empty($account->department_id)) {
            $recentTransactions = $this->userModel->getTransactionsByDepartment($account->department_id, $userData->tenant_id);
        } else {
            $recentTransactions = $this->userModel->getRecentTransactions($userData->tenant_id, 5);
        }

        ResponseHelper::success('Finance account details retrieved successfully', [
            'account' => $account,
            'recent_transactions' => $recentTransactions
        ]);
    }

    private function updateAccount($id, $userData)
    {
        $this->authorizeAction('finance.account.manage');
        if (!$id) {
            ResponseHelper::error('Account ID is required', 400);
        }

        $existing = $this->userModel->getFinanceAccountById($id, $userData->tenant_id);
        if (!$existing) {
            ResponseHelper::error('Finance account not found or access denied', 404);
        }

        $data = $this->getData();
        if (empty($data['account_name']) || empty($data['account_type'])) {
            ResponseHelper::error('Account name and account type are required', 400);
        }

        if (!in_array($data['account_type'], ['main', 'unit', 'sub_account'])) {
            ResponseHelper::error('Account type must be main, unit, or sub_account', 400);
        }

        if (!empty($data['parent_id'])) {
            $parent = $this->userModel->getFinanceAccountById($data['parent_id'], $userData->tenant_id);
            if (!$parent) {
                ResponseHelper::error('Parent account not found or does not belong to your organization', 400);
            }
        }

        if (!empty($data['department_id'])) {
            $dept = $this->userModel->getDepartmentById($data['department_id'], $userData->tenant_id);
            if (!$dept) {
                ResponseHelper::error('Department not found or does not belong to your organization', 400);
            }
        }

        if ($this->userModel->updateFinanceAccount($id, $userData->tenant_id, $data)) {
            $updated = $this->userModel->getFinanceAccountById($id, $userData->tenant_id);
            ResponseHelper::success('Finance account updated successfully', $updated);
        } else {
            ResponseHelper::error('Failed to update finance account', 500);
        }
    }

    private function deleteAccount($id, $userData)
    {
        $this->authorizeAction('finance.account.manage');
        if (!$id) {
            ResponseHelper::error('Account ID is required', 400);
        }

        $existing = $this->userModel->getFinanceAccountById($id, $userData->tenant_id);
        if (!$existing) {
            ResponseHelper::error('Finance account not found or access denied', 404);
        }

        if ($this->userModel->deleteFinanceAccount($id, $userData->tenant_id)) {
            ResponseHelper::success('Finance account marked as inactive successfully');
        } else {
            ResponseHelper::error('Failed to delete finance account', 500);
        }
    }

    private function getAccountsTree($userData)
    {
        $accounts = $this->userModel->getFinanceAccounts($userData->tenant_id);
        
        $tree = [];
        $lookup = [];
        
        foreach ($accounts as $acc) {
            $acc->children = [];
            $lookup[$acc->id] = $acc;
        }
        
        foreach ($accounts as $acc) {
            if (!empty($acc->parent_id) && isset($lookup[$acc->parent_id])) {
                $lookup[$acc->parent_id]->children[] = $acc;
            } else {
                $tree[] = $acc;
            }
        }

        ResponseHelper::success('Finance accounts hierarchy tree retrieved successfully', $tree);
    }

    /**
     * Entrypoint orchestrator for /finance/budgetRequests sub-routing
     */
    public function budgetRequests($action = null, $id = null)
    {
        $userData = $this->RouteProtecion();

        if ($action === null) {
            $this->listBudgetRequests($userData);
        } elseif ($action === 'create') {
            $this->createBudgetRequest($userData);
        } elseif ($action === 'show') {
            $this->showBudgetRequest($id, $userData);
        } elseif ($action === 'submit') {
            $this->submitBudgetRequest($id, $userData);
        } elseif ($action === 'review') {
            $this->reviewBudgetRequest($id, $userData);
        } elseif ($action === 'approve') {
            $this->approveBudgetRequest($id, $userData);
        } elseif ($action === 'decline') {
            $this->declineBudgetRequest($id, $userData);
        } else {
            ResponseHelper::error('Invalid action', 400);
        }
    }

    private function listBudgetRequests($userData)
    {
        $requests = $this->userModel->getBudgetRequests($userData->tenant_id);
        ResponseHelper::success('Budget requests retrieved successfully', $requests);
    }

    private function createBudgetRequest($userData)
    {
        $this->authorizeAction('budget.create');

        $data = $this->getData();
        if (empty($data['title']) || empty($data['amount']) || empty($data['purpose'])) {
            ResponseHelper::error('Title, amount, and purpose are required', 400);
        }

        // Validate department if provided
        if (!empty($data['department_id'])) {
            $dept = $this->userModel->getDepartmentById($data['department_id'], $userData->tenant_id);
            if (!$dept) {
                ResponseHelper::error('Department not found or access denied', 404);
            }
        }

        // Validate account if provided
        if (!empty($data['account_id'])) {
            $acc = $this->userModel->getFinanceAccountById($data['account_id'], $userData->tenant_id);
            if (!$acc) {
                ResponseHelper::error('Account not found or access denied', 404);
            }
        }

        $actorUserId = $userData->user_id ?? $userData->id;
        $requestId = $this->userModel->createBudgetRequest($userData->tenant_id, $actorUserId, $data);
        if ($requestId) {
            // Add items if provided
            if (!empty($data['items']) && is_array($data['items'])) {
                foreach ($data['items'] as $item) {
                    if (!empty($item['item_name']) && isset($item['quantity']) && isset($item['unit_cost'])) {
                        $this->userModel->createBudgetRequestItem($requestId, $item, $userData->tenant_id, $actorUserId);
                    }
                }
            }

            $created = $this->userModel->getBudgetRequestById($requestId, $userData->tenant_id);
            $items = $this->userModel->getBudgetRequestItems($requestId, $userData->tenant_id);
            $created->items = $items;

            $logEntityId = $created->request_id ?? $requestId;
            
            // Check if log already exists
            $existingLogs = $this->userModel->getApprovalLogsForEntity($userData->tenant_id, 'budget_request', $logEntityId);
            $hasCreatedLog = false;
            foreach ($existingLogs as $l) {
                if ($l->action === 'created') $hasCreatedLog = true;
            }

            // Write to approval logs
            if (!$hasCreatedLog) {
                $this->userModel->createApprovalLog($userData->tenant_id, 'budget_request', $logEntityId, 'created', 'unit_head', 'Budget request draft created', $actorUserId);
            }

            ResponseHelper::success('Budget request created successfully in draft', $created, 201);
        } else {
            ResponseHelper::error('Failed to create budget request', 500);
        }
    }

    private function showBudgetRequest($id, $userData)
    {
        if (!$id) {
            ResponseHelper::error('Budget request ID is required', 400);
        }

        $request = $this->userModel->getBudgetRequestById($id, $userData->tenant_id);
        if (!$request) {
            ResponseHelper::error('Budget request not found or access denied', 404);
        }

        $items = $this->userModel->getBudgetRequestItems($id, $userData->tenant_id);
        $request->items = $items;

        // Dynamic Stage & Approval Log History
        $request->history = [
            'submitted' => !in_array($request->status, ['draft']),
            'reviewed' => !empty($request->reviewed_by),
            'reviewed_by_id' => $request->reviewed_by,
            'review_comment' => $request->review_comment,
            'approved' => ($request->status === 'approved'),
            'approved_by_id' => $request->approved_by,
            'approval_comment' => $request->approval_comment,
            'declined' => ($request->status === 'declined'),
            'declined_by_id' => $request->declined_by,
            'decline_reason' => $request->decline_reason
        ];

        ResponseHelper::success('Budget request details retrieved successfully', $request);
    }

    private function submitBudgetRequest($id, $userData)
    {
        $this->authorizeAction('budget.create');
        if (!$id) {
            ResponseHelper::error('Budget request ID is required', 400);
        }

        $request = $this->userModel->getBudgetRequestById($id, $userData->tenant_id);
        if (!$request) {
            ResponseHelper::error('Budget request not found or access denied', 404);
        }

        $requesterId = $request->requested_by_user_id ?? $request->requested_by ?? null;
        if ((string) $requesterId !== (string) ($userData->user_id ?? '')) {
            ResponseHelper::error('Budget request not found or access denied', 404);
        }

        if ($request->status !== 'draft') {
            ResponseHelper::error('Only draft budget requests can be submitted', 400);
        }

        if ($this->userModel->updateBudgetRequestStatus($id, $userData->tenant_id, 'submitted', 'secretary')) {
            // Write to approval logs
            $actorUserId = $userData->user_id ?? $userData->id;
            $this->userModel->createApprovalLog($userData->tenant_id, 'budget_request', $id, 'submitted', 'secretary', 'Budget request submitted for review', $actorUserId);
            
            // Notify Secretaries
            $secretaries = $this->userModel->getUsersByRole($userData->tenant_id, ['secretary', 'super_admin']);
            foreach ($secretaries as $sec) {
                $this->userModel->createNotification($sec->user_id ?? $sec->id, $userData->tenant_id, 'budget_request', 'Budget Request Submitted', 'A new budget request is waiting for secretary review.');
            }

            $updated = $this->userModel->getBudgetRequestById($id, $userData->tenant_id);
            ResponseHelper::success('Budget request submitted successfully', $updated);
        } else {
            ResponseHelper::error('Failed to submit budget request', 500);
        }
    }

    private function reviewBudgetRequest($id, $userData)
    {
        $this->authorizeAction('budget.review');

        if (!$id) {
            ResponseHelper::error('Budget request ID is required', 400);
        }

        $request = $this->userModel->getBudgetRequestById($id, $userData->tenant_id);
        if (!$request) {
            ResponseHelper::error('Budget request not found or access denied', 404);
        }

        if ($request->status !== 'submitted' && $request->status !== 'draft') {
            ResponseHelper::error('Only submitted or draft budget requests can be reviewed', 400);
        }

        $data = $this->getData();
        $fields = [
            'reviewed_by' => $userData->user_id ?? $userData->id,
            'review_comment' => $data['comment'] ?? 'Reviewed and forwarded'
        ];

        if ($this->userModel->updateBudgetRequestStatus($id, $userData->tenant_id, 'under_review', 'president', $fields)) {
            // Write to approval logs
            $actorUserId = $userData->user_id ?? $userData->id;
            $this->userModel->createApprovalLog($userData->tenant_id, 'budget_request', $id, 'reviewed', 'president', $data['comment'] ?? 'Reviewed and forwarded', $actorUserId);
            
            // Notify Presidents
            $presidents = $this->userModel->getUsersByRole($userData->tenant_id, ['president', 'super_admin']);
            foreach ($presidents as $pres) {
                $this->userModel->createNotification($pres->user_id ?? $pres->id, $userData->tenant_id, 'budget_request', 'Budget Request Reviewed', 'A budget request has been reviewed and is waiting for president approval.');
            }

            $updated = $this->userModel->getBudgetRequestById($id, $userData->tenant_id);
            ResponseHelper::success('Budget request reviewed and forwarded successfully', $updated);
        } else {
            ResponseHelper::error('Failed to record review of budget request', 500);
        }
    }

    private function approveBudgetRequest($id, $userData)
    {
        $this->authorizeAction('budget.approve');

        if (!$id) {
            ResponseHelper::error('Budget request ID is required', 400);
        }

        $request = $this->userModel->getBudgetRequestById($id, $userData->tenant_id);
        if (!$request) {
            ResponseHelper::error('Budget request not found or access denied', 404);
        }

        if ($request->status === 'approved' || $request->status === 'declined') {
            ResponseHelper::error('Cannot approve a finalized budget request', 400);
        }

        $data = $this->getData();
        $fields = [
            'approved_by' => $userData->user_id ?? $userData->id,
            'approval_comment' => $data['comment'] ?? 'Approved'
        ];

        if ($this->userModel->updateBudgetRequestStatus($id, $userData->tenant_id, 'approved', 'completed', $fields)) {
            // Write to approval logs
            $actorUserId = $userData->user_id ?? $userData->id;
            $this->userModel->createApprovalLog($userData->tenant_id, 'budget_request', $id, 'approved', 'completed', $data['comment'] ?? 'Approved', $actorUserId);
            
            // Notify Requester and Finance
            if (!empty($request->requested_by)) {
                $this->userModel->createNotification($request->requested_by, $userData->tenant_id, 'approval', 'Budget Request Approved', 'Your budget request has been approved.');
            } else if (!empty($request->requested_by_user_id)) {
                $this->userModel->createNotification($request->requested_by_user_id, $userData->tenant_id, 'approval', 'Budget Request Approved', 'Your budget request has been approved.');
            }
            
            $financeOfficers = $this->userModel->getUsersByRole($userData->tenant_id, ['finance_officer', 'super_admin']);
            foreach ($financeOfficers as $fo) {
                $this->userModel->createNotification($fo->user_id ?? $fo->id, $userData->tenant_id, 'finance', 'Budget Request Approved', 'A budget request has been approved and requires processing.');
            }

            $updated = $this->userModel->getBudgetRequestById($id, $userData->tenant_id);
            ResponseHelper::success('Budget request approved successfully', $updated);
        } else {
            ResponseHelper::error('Failed to approve budget request', 500);
        }
    }

    private function declineBudgetRequest($id, $userData)
    {
        $this->authorizeAction('budget.approve');
        if (!$id) {
            ResponseHelper::error('Budget request ID is required', 400);
        }

        $request = $this->userModel->getBudgetRequestById($id, $userData->tenant_id);
        if (!$request) {
            ResponseHelper::error('Budget request not found or access denied', 404);
        }

        if ($request->status === 'approved' || $request->status === 'declined') {
            ResponseHelper::error('Cannot decline a finalized budget request', 400);
        }

        $data = $this->getData();
        $fields = [
            'declined_by' => $userData->user_id ?? $userData->id,
            'decline_reason' => $data['reason'] ?? 'Declined'
        ];

        if ($this->userModel->updateBudgetRequestStatus($id, $userData->tenant_id, 'declined', 'completed', $fields)) {
            // Write to approval logs
            $actorUserId = $userData->user_id ?? $userData->id;
            $this->userModel->createApprovalLog($userData->tenant_id, 'budget_request', $id, 'declined', 'completed', $data['reason'] ?? 'Declined', $actorUserId);
            
            // Notify Requester
            if (!empty($request->requested_by)) {
                $this->userModel->createNotification($request->requested_by, $userData->tenant_id, 'approval', 'Budget Request Declined', 'Your budget request was declined.');
            } else if (!empty($request->requested_by_user_id)) {
                $this->userModel->createNotification($request->requested_by_user_id, $userData->tenant_id, 'approval', 'Budget Request Declined', 'Your budget request was declined.');
            }

            $updated = $this->userModel->getBudgetRequestById($id, $userData->tenant_id);
            ResponseHelper::success('Budget request declined successfully', $updated);
        } else {
            ResponseHelper::error('Failed to decline budget request', 500);
        }
    }
}
