<?php

/**
 * Users Controller (Legacy/Utility)
 * Primarily handles Chat functionality and generic user utilities.
 * Most core logic has been moved to Auth, Members, Finance, etc.
 */
class Users extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Chat Functionality
     */
    public function chats()
    {
        $user = $this->getAuthenticatedContext();
        $this->requireActiveSubscription();
        $sentData = $this->getData();
        $userId2 = trim((string) ($sentData['userId2'] ?? ''));

        if ($userId2 === '') {
            ResponseHelper::error('Target user ID is required', 400);
        }
        if (!$this->userModel->getAuthenticatedUser($userId2, $user['tenant_id'])) {
            ResponseHelper::error('User not found', 404);
        }

        $chat = $this->userModel->getOrCreateChat($user['user_id'], $userId2, $user['tenant_id']);
        if ($chat) {
            ResponseHelper::success('success', $chat);
        } else {
            ResponseHelper::error('Failed to get or create chat', 500);
        }
    }

    public function chatsunread_count()
    {
        $user = $this->getAuthenticatedContext();
        $this->requireActiveSubscription();
        $count = $this->userModel->getUnreadMessageCount($user['user_id'], $user['tenant_id']);
        ResponseHelper::success('Unread count retrieved', ['count' => $count]);
    }

    public function messagesread()
    {
        $user = $this->getAuthenticatedContext();
        $this->requireActiveSubscription();
        $data = $this->getData();
        $chatId = $data['chatId'] ?? null;

        if (!$chatId) ResponseHelper::error('chatId is required', 400);

        if (!$this->userModel->markMessagesAsRead($chatId, $user['user_id'], $user['tenant_id'])) {
            ResponseHelper::error('Chat not found', 404);
        }
        ResponseHelper::success('Messages marked as read');
    }

    public function chatsuser()
    {
        $user = $this->getAuthenticatedContext();
        $this->requireActiveSubscription();
        $chats = $this->userModel->getChatsByUserId($user['user_id'], $user['tenant_id']);
        ResponseHelper::success('Chats retrieved', $chats);
    }

    public function messages()
    {
        $user = $this->getAuthenticatedContext();
        $this->requireActiveSubscription();
        $data = $this->getData();
        $success = $this->userModel->savePersonalMessage($data, $user['user_id'], $user['tenant_id']);
        if ($success) {
            ResponseHelper::success('Message saved successfully');
        } else {
            ResponseHelper::error('Failed to save message', 400);
        }
    }

    public function messagesget()
    {
        $user = $this->getAuthenticatedContext();
        $this->requireActiveSubscription();
        $data = $this->getData();
        $chatId = $data['chatId'] ?? null;
        if (!$chatId) ResponseHelper::error('chatId is required', 400);

        $messages = $this->userModel->getMessagesByChatId($chatId, $user['user_id'], $user['tenant_id']);
        ResponseHelper::success('Messages retrieved', $messages);
    }

    /**
     * Image Proxy (from Controller legacy)
     */
    public function imageProxy()
    {
        $s3_key = $_GET['key'] ?? null;
        if (empty($s3_key)) {
            ResponseHelper::error('Missing key', 400);
        }
        // This would require S3 client initialization if used
        ResponseHelper::error('S3 Proxy not configured for Gatherly yet', 501);
    }
}
