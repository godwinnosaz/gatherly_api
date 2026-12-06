<?php

class Approvals extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * GET /approvals
     * Returns approval items waiting for the authenticated user's role.
     */
    public function index()
    {
        $userData = $this->RouteProtecion();
        $userId = $userData->user_id ?? $userData->id;
        $pending = $this->userModel->getPendingApprovalsForRole($userData->tenant_id, $userData->role, $userId);
        ResponseHelper::success('Pending approval items waiting for your role', $pending);
    }

    /**
     * GET /approvals/history/{entity_type}/{entity_id}
     * Returns approval history timeline for a request.
     */
    public function history($entityType = null, $entityId = null)
    {
        $userData = $this->RouteProtecion();
        if (empty($entityType) || empty($entityId)) {
            ResponseHelper::error('Entity type and entity ID are required', 400);
        }

        if ($entityType !== 'budget_request') {
            ResponseHelper::error('Unsupported entity type', 400);
        }

        // Verify entity belongs to organization
        $entity = $this->userModel->getBudgetRequestById($entityId, $userData->tenant_id);
        if (!$entity) {
            ResponseHelper::error('Request not found or access denied', 404);
        }

        $logs = $this->userModel->getApprovalLogsForEntity($userData->tenant_id, $entityType, $entityId);
        ResponseHelper::success('Approval history logs retrieved successfully', $logs);
    }

    /**
     * POST /approvals/return/{entity_type}/{entity_id}
     * Return request back to previous/draft stage.
     */
    public function return($entityType = null, $entityId = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('approval.return');
        if (empty($entityType) || empty($entityId)) {
            ResponseHelper::error('Entity type and entity ID are required', 400);
        }

        if ($entityType !== 'budget_request') {
            ResponseHelper::error('Unsupported entity type', 400);
        }

        $entity = $this->userModel->getBudgetRequestById($entityId, $userData->tenant_id);
        if (!$entity) {
            ResponseHelper::error('Request not found or access denied', 404);
        }

        if ($entity->status === 'approved' || $entity->status === 'declined') {
            ResponseHelper::error('Cannot return a finalized budget request', 400);
        }

        $data = $this->getData();
        $comment = $data['comment'] ?? 'Returned for more details';

        // Revert to draft status and unit_head stage
        if ($this->userModel->updateBudgetRequestStatus($entityId, $userData->tenant_id, 'draft', 'unit_head')) {
            // Write to approval logs
            $userId = $userData->user_id ?? $userData->id;
            $this->userModel->createApprovalLog($userData->tenant_id, $entityType, $entityId, 'returned', 'unit_head', $comment, $userId);
            
            $updated = $this->userModel->getBudgetRequestById($entityId, $userData->tenant_id);
            ResponseHelper::success('Budget request returned to draft stage successfully', $updated);
        } else {
            ResponseHelper::error('Failed to return budget request', 500);
        }
    }
}
