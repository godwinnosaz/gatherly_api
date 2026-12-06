<?php

class Notifications extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    public function index()
    {
        $userData = $this->RouteProtecion();
        $userId = $userData->user_id ?? $userData->id;
        $notifications = $this->userModel->getNotifications($userId, $userData->tenant_id);
        ResponseHelper::success('Notifications retrieved', $notifications);
    }

    public function read($id = null)
    {
        $userData = $this->RouteProtecion();
        if (!is_string($id) || trim($id) === '') ResponseHelper::error('Notification ID required', 400);
        $userId = $userData->user_id ?? $userData->id;
        $notification = $this->userModel->getNotificationForUser(trim($id), $userId, $userData->tenant_id);
        if (!$notification) {
            ResponseHelper::error('Notification not found', 404);
        }
        if ((int) $notification->is_read === 0 && !$this->userModel->markNotificationRecordAsRead($notification->id, $userId, $userData->tenant_id)) {
            ResponseHelper::error('Failed to mark notification as read', 500);
        }
        ResponseHelper::success('Notification marked as read');
    }

    public function readAll()
    {
        $userData = $this->RouteProtecion();
        $userId = $userData->user_id ?? $userData->id;
        $this->userModel->markAllNotificationsAsRead($userId, $userData->tenant_id);
        ResponseHelper::success('All notifications cleared');
    }

    public function announcements()
    {
        $userData = $this->RouteProtecion();
        $announcements = $this->userModel->getAnnouncements($userData->tenant_id);
        ResponseHelper::success('Announcements retrieved', $announcements);
    }
}
