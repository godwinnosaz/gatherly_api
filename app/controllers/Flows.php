<?php

class Flows extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * GET /api/flows
     * List saved flows for the current organization.
     */
    public function index()
    {
        $userData = $this->RouteProtecion();
        $type = $_GET['type'] ?? null;
        $status = $_GET['status'] ?? null;

        $flows = $this->userModel->getFlowsByTenant($userData->tenant_id, $type, $status);
        ResponseHelper::success('Flows retrieved successfully', $flows);
    }

    /**
     * POST /api/flows/save
     * Create or update a flow. Send id or flow_key to update an existing flow.
     */
    public function save()
    {
        $userData = $this->RouteProtecion();
        $this->ensureCanManageFlows($userData);

        $data = $this->getData();
        $flowData = $this->normalizeFlowData($data);

        if (!empty($data['id'])) {
            $existing = $this->userModel->getFlowById($data['id'], $userData->tenant_id);
            if (!$existing) {
                ResponseHelper::error('Flow not found or access denied', 404);
            }

            if ($this->userModel->updateFlow($data['id'], $userData->tenant_id, $userData->id, $flowData)) {
                $flow = $this->userModel->getFlowById($data['id'], $userData->tenant_id);
                ResponseHelper::success('Flow updated successfully', $flow);
            }

            ResponseHelper::error('Failed to update flow', 500);
        }

        if (!empty($flowData['flow_key'])) {
            $existing = $this->userModel->getFlowByKey($userData->tenant_id, $flowData['flow_key']);
            if ($existing) {
                if ($this->userModel->updateFlow($existing->id, $userData->tenant_id, $userData->id, $flowData)) {
                    $flow = $this->userModel->getFlowById($existing->id, $userData->tenant_id);
                    ResponseHelper::success('Flow updated successfully', $flow);
                }

                ResponseHelper::error('Failed to update flow', 500);
            }
        }

        $flowId = $this->userModel->createFlow($userData->tenant_id, $userData->id, $flowData);
        if ($flowId) {
            $flow = $this->userModel->getFlowById($flowId, $userData->tenant_id);
            ResponseHelper::success('Flow saved successfully', $flow, 201);
        }

        ResponseHelper::error('Failed to save flow', 500);
    }

    /**
     * GET /api/flows/show/{id}
     */
    public function show($id = null)
    {
        $userData = $this->RouteProtecion();
        if (empty($id)) {
            ResponseHelper::error('Flow ID is required', 400);
        }

        $flow = $this->userModel->getFlowById($id, $userData->tenant_id);
        if (!$flow) {
            ResponseHelper::error('Flow not found or access denied', 404);
        }

        ResponseHelper::success('Flow retrieved successfully', $flow);
    }

    /**
     * GET /api/flows/byKey/{flow_key}
     */
    public function byKey($flowKey = null)
    {
        $userData = $this->RouteProtecion();
        if (empty($flowKey)) {
            ResponseHelper::error('Flow key is required', 400);
        }

        $flow = $this->userModel->getFlowByKey($userData->tenant_id, $flowKey);
        if (!$flow) {
            ResponseHelper::error('Flow not found or access denied', 404);
        }

        ResponseHelper::success('Flow retrieved successfully', $flow);
    }

    /**
     * POST /api/flows/publish/{id}
     */
    public function publish($id = null)
    {
        $this->setStatus($id, 'published', 'Flow published successfully');
    }

    /**
     * POST /api/flows/archive/{id}
     */
    public function archive($id = null)
    {
        $this->setStatus($id, 'archived', 'Flow archived successfully');
    }

    /**
     * DELETE /api/flows/delete/{id}
     */
    public function delete($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->ensureCanManageFlows($userData);

        if (empty($id)) {
            ResponseHelper::error('Flow ID is required', 400);
        }

        $existing = $this->userModel->getFlowById($id, $userData->tenant_id);
        if (!$existing) {
            ResponseHelper::error('Flow not found or access denied', 404);
        }

        if ($this->userModel->deleteFlow($id, $userData->tenant_id)) {
            ResponseHelper::success('Flow deleted successfully');
        }

        ResponseHelper::error('Failed to delete flow', 500);
    }

    private function setStatus($id, $status, $message)
    {
        $userData = $this->RouteProtecion();
        $this->ensureCanManageFlows($userData);

        if (empty($id)) {
            ResponseHelper::error('Flow ID is required', 400);
        }

        $existing = $this->userModel->getFlowById($id, $userData->tenant_id);
        if (!$existing) {
            ResponseHelper::error('Flow not found or access denied', 404);
        }

        if ($this->userModel->updateFlowStatus($id, $userData->tenant_id, $status)) {
            $flow = $this->userModel->getFlowById($id, $userData->tenant_id);
            ResponseHelper::success($message, $flow);
        }

        ResponseHelper::error('Failed to update flow status', 500);
    }

    private function ensureCanManageFlows($userData)
    {
        $allowedRoles = ['super_admin', 'fellowship_admin', 'pastor', 'president', 'secretary'];
        if (!in_array($userData->role, $allowedRoles)) {
            ResponseHelper::error('Unauthorized', 403);
        }
    }

    private function normalizeFlowData($data)
    {
        if (empty($data['name'])) {
            ResponseHelper::error('Flow name is required', 400);
        }

        $definition = $data['definition'] ?? null;
        if ($definition === null) {
            $definition = [
                'nodes' => $data['nodes'] ?? [],
                'edges' => $data['edges'] ?? [],
                'settings' => $data['settings'] ?? new stdClass()
            ];
        }

        if (is_string($definition)) {
            $decoded = json_decode($definition, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                ResponseHelper::error('Flow definition must be valid JSON', 400);
            }
            $definition = $decoded;
        }

        if (!is_array($definition) && !is_object($definition)) {
            ResponseHelper::error('Flow definition must be an object or array', 400);
        }

        $flowJson = json_encode($definition);
        if ($flowJson === false) {
            ResponseHelper::error('Unable to encode flow definition', 400);
        }

        $status = $data['status'] ?? 'draft';
        if (!in_array($status, ['draft', 'published', 'archived'])) {
            ResponseHelper::error('Flow status must be draft, published, or archived', 400);
        }

        return [
            'name' => trim($data['name']),
            'flow_key' => !empty($data['flow_key']) ? trim($data['flow_key']) : $this->makeFlowKey($data['name']),
            'type' => !empty($data['type']) ? trim($data['type']) : 'custom',
            'description' => $data['description'] ?? null,
            'status' => $status,
            'flow_json' => $flowJson
        ];
    }

    private function makeFlowKey($name)
    {
        $key = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '_', $name), '_'));
        return $key ?: 'flow_' . time();
    }
}
