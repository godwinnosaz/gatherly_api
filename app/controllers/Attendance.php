<?php

class Attendance extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * GET /attendance
     * Returns all attendance sessions.
     */
    public function index()
    {
        $userData = $this->RouteProtecion();
        $this->requireTenantWideAttendanceAccess($userData);
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : null;
        $limit = isset($_GET['limit']) ? min(200, max(1, (int)$_GET['limit'])) : null;

        if ($page !== null || $limit !== null) {
            $effectiveLimit = $limit ?: 50;
            $effectivePage = $page ?: 1;
            $offset = ($effectivePage - 1) * $effectiveLimit;
            $total = $this->userModel->getAttendanceSessionsCount($userData->tenant_id);
            $sessions = $this->userModel->getAttendanceSessionsPaginated($userData->tenant_id, $effectiveLimit, $offset);

            ResponseHelper::success('Attendance sessions retrieved successfully', $sessions, 200, [
                'pagination' => [
                    'total' => $total,
                    'page' => $effectivePage,
                    'limit' => $effectiveLimit,
                    'pages' => ceil($total / $effectiveLimit) ?: 1,
                ]
            ]);
        }

        $sessions = $this->userModel->getAttendanceSessions($userData->tenant_id);
        ResponseHelper::success('Attendance sessions retrieved successfully', $sessions);
    }

    /**
     * POST /attendance/createSession
     * Body:
     * {
     *   "title": "Sunday Service",
     *   "session_date": "2026-05-10",
     *   "type": "Service",
     *   "event_id": null
     * }
     */
    public function createSession()
    {
        $userData = $this->RouteProtecion();
        $this->requireTenantWideAttendanceAccess($userData);
        $this->requireActiveSubscription();
        $data = $this->getData();

        if (empty($data['title']) || empty($data['session_date']) || empty($data['type'])) {
            ResponseHelper::error('Title, session date, and type are required', 400);
        }

        if (!empty($data['event_id']) && !$this->userModel->getEventById($data['event_id'], $userData->tenant_id)) {
            ResponseHelper::error('Event not found or access denied', 404);
        }
        $this->authorizeAction('attendance.create');

        $sessionId = $this->userModel->createAttendanceSession($userData->tenant_id, $userData->user_id ?? $userData->id, $data);
        if ($sessionId) {
            $session = $this->userModel->getAttendanceSessionById($sessionId, $userData->tenant_id);
            ResponseHelper::success('Attendance session created successfully', $session, 201);
        } else {
            ResponseHelper::error('Failed to create attendance session', 500);
        }
    }

    /**
     * GET /attendance/session/{id}
     * Returns session details and records.
     */
    public function session($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireTenantWideAttendanceAccess($userData);
        if (!$id) {
            ResponseHelper::error('Session ID is required', 400);
        }

        $session = $this->userModel->getAttendanceSessionById($id, $userData->tenant_id);
        if (!$session) {
            ResponseHelper::error('Attendance session not found or access denied', 404);
        }

        $records = $this->userModel->getAttendanceRecordsBySession($id, $userData->tenant_id);
        
        ResponseHelper::success('Attendance session details retrieved successfully', [
            'session' => $session,
            'records' => $records
        ]);
    }

    /**
     * POST /attendance/mark
     * Body:
     * {
     *   "session_id": 1,
     *   "records": [
     *     {
     *       "member_id": 1,
     *       "status": "present"
     *     },
     *     {
     *       "member_id": 2,
     *       "status": "absent"
     *     }
     *   ]
     * }
     */
    public function mark()
    {
        $userData = $this->RouteProtecion();
        $this->requireTenantWideAttendanceAccess($userData);
        $this->requireActiveSubscription();
        $data = $this->getData();

        if (empty($data['session_id']) || !isset($data['records']) || !is_array($data['records'])) {
            ResponseHelper::error('Session ID and records array are required', 400);
        }

        $session = $this->userModel->getAttendanceSessionById($data['session_id'], $userData->tenant_id);
        if (!$session) {
            ResponseHelper::error('Session not found or access denied', 404);
        }

        // Validate all records before database insert
        $memberIds = [];
        foreach ($data['records'] as $record) {
            if (empty($record['member_id']) || empty($record['status'])) {
                ResponseHelper::error('Each record must contain member_id and status', 400);
            }
            if (!in_array($record['status'], ['present', 'absent', 'excused'])) {
                ResponseHelper::error('Status must be present, absent, or excused', 400);
            }
            $memberIds[] = $record['member_id'];
        }

        // Batch verify members belong to this tenant (avoids N+1 query loop)
        $missingMembers = $this->userModel->validateMembersBelongToTenant($memberIds, $userData->tenant_id);
        if (!empty($missingMembers)) {
            ResponseHelper::error('Member with ID ' . $missingMembers[0] . ' not found or access denied', 404);
        }

        $this->authorizeAction('attendance.mark');

        $marked = $this->userModel->markAttendanceRecords($userData->tenant_id, $userData->user_id ?? $userData->id, $data['session_id'], $data['records']);
        if ($marked) {
            ResponseHelper::success('Attendance marked successfully');
        } else {
            ResponseHelper::error('Failed to mark attendance', 500);
        }
    }

    /**
     * GET /attendance/member/{member_id}
     * Returns attendance history for one member.
     */
    public function member($memberId = null)
    {
        $userData = $this->RouteProtecion();
        if (!$memberId) {
            ResponseHelper::error('Member ID is required', 400);
        }

        $userId = $userData->user_id ?? $userData->id;
        $ownMember = $this->userModel->getMemberForUser($userId, $userData->tenant_id);
        $isOwnMember = $ownMember && (string)$ownMember->member_id === (string)$memberId;
        if (!$isOwnMember) {
            $this->requireTenantWideAttendanceAccess($userData);
        }

        $member = $this->userModel->getMemberById($memberId, $userData->tenant_id);
        if (!$member) {
            ResponseHelper::error('Member not found or access denied', 404);
        }

        $history = $this->userModel->getMemberAttendanceHistory($memberId, $userData->tenant_id);
        ResponseHelper::success('Member attendance history retrieved successfully', $history);
    }

    /**
     * GET /attendance/summary
     * Returns total present, absent, excused, and attendance rate.
     */
    public function summary()
    {
        $userData = $this->RouteProtecion();
        $this->requireTenantWideAttendanceAccess($userData);
        $branchId = $this->getRequestedBranchId();
        if (!empty($branchId)) {
            ResponseHelper::error('Branch-scoped attendance summaries are unavailable until attendance records support branch ownership', 501);
        }

        $summary = $this->userModel->getAttendanceSummaryStats($userData->tenant_id);
        ResponseHelper::success('Attendance summary retrieved successfully', $summary);
    }

    private function requireTenantWideAttendanceAccess($userData)
    {
        $this->authorizeAction('attendance.view');
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Organization-wide attendance access requires an organization-wide role assignment', 403);
        }
    }
}
