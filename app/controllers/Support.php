<?php

/**
 * Tenant-facing support ticket intake and replies.
 * Platform-only ticket administration lives in the Platform controller.
 */
class Support extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    public function create()
    {
        $user = $this->RouteProtecion();
        $data = $this->getData();
        $subject = trim((string)($data['subject'] ?? ''));
        $body = trim((string)($data['message'] ?? ''));
        $category = trim((string)($data['category'] ?? 'general'));
        if (strlen($subject) < 5 || strlen($subject) > 200) {
            ResponseHelper::error('Subject must be between 5 and 200 characters', 422);
        }
        if (strlen($body) < 20 || strlen($body) > 10000) {
            ResponseHelper::error('Message must be between 20 and 10,000 characters', 422);
        }
        if (!in_array($category, ['general','billing','technical','account','feature_request'], true)) {
            $category = 'general';
        }

        $db = new Database();
        $ticketId = 'tkt_' . bin2hex(random_bytes(12));
        try {
            $db->beginTransaction();
            $db->queryStrict("
                INSERT INTO support_tickets
                    (ticket_id, tenant_id, created_by_user_id, subject, category, priority, status, last_message_at, created_at, updated_at)
                VALUES (:ticket_id, :tenant_id, :user_id, :subject, :category, 'normal', 'open', NOW(), NOW(), NOW())
            ");
            $db->bindStrict(':ticket_id', $ticketId);
            $db->bindStrict(':tenant_id', $user->tenant_id);
            $db->bindStrict(':user_id', $user->user_id);
            $db->bindStrict(':subject', $subject);
            $db->bindStrict(':category', $category);
            $db->executeStrict();

            $db->queryStrict("
                INSERT INTO support_ticket_messages
                    (message_id, ticket_id, author_type, author_id, body, is_internal, created_at)
                VALUES (:message_id, :ticket_id, 'tenant', :author_id, :body, 0, NOW())
            ");
            $db->bindStrict(':message_id', 'msg_' . bin2hex(random_bytes(12)));
            $db->bindStrict(':ticket_id', $ticketId);
            $db->bindStrict(':author_id', $user->user_id);
            $db->bindStrict(':body', $body);
            $db->executeStrict();
            $db->commit();

            ResponseHelper::success('Support ticket created successfully', [
                'ticket_id' => $ticketId,
                'status' => 'open',
                'priority' => 'normal',
            ], 201);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Tenant support ticket creation failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to create support ticket. Please contact support if this continues.', 500);
        }
    }

    public function myTickets()
    {
        $user = $this->RouteProtecion();
        $db = new Database();
        try {
            $db->queryStrict("
                SELECT ticket_id, subject, category, priority, status, last_message_at, created_at, updated_at
                FROM support_tickets WHERE tenant_id = :tenant_id
                ORDER BY updated_at DESC LIMIT 100
            ");
            $db->bindStrict(':tenant_id', $user->tenant_id);
            ResponseHelper::success('Your support tickets retrieved', $db->resultSetStrict() ?: []);
        } catch (Throwable $e) {
            error_log('Tenant support ticket list failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to retrieve support tickets', 500);
        }
    }

    public function ticket($ticketId = null)
    {
        $user = $this->RouteProtecion();
        $ticketId = trim((string)$ticketId);
        if ($ticketId === '') ResponseHelper::error('Ticket ID is required', 422);
        $db = new Database();
        try {
            $db->queryStrict("
                SELECT ticket_id, subject, category, priority, status, created_at, updated_at
                FROM support_tickets WHERE ticket_id = :ticket_id AND tenant_id = :tenant_id LIMIT 1
            ");
            $db->bindStrict(':ticket_id', $ticketId);
            $db->bindStrict(':tenant_id', $user->tenant_id);
            $ticket = $db->singleStrict();
            if (!$ticket) ResponseHelper::error('Support ticket not found', 404);
            $db->queryStrict("
                SELECT message_id, author_type, body, created_at
                FROM support_ticket_messages
                WHERE ticket_id = :ticket_id AND is_internal = 0
                ORDER BY created_at ASC, id ASC
            ");
            $db->bindStrict(':ticket_id', $ticketId);
            $ticket->messages = $db->resultSetStrict() ?: [];
            ResponseHelper::success('Support ticket retrieved', $ticket);
        } catch (Throwable $e) {
            error_log('Tenant support ticket detail failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to retrieve support ticket', 500);
        }
    }

    public function reply($ticketId = null)
    {
        $user = $this->RouteProtecion();
        $ticketId = trim((string)$ticketId);
        $data = $this->getData();
        $body = trim((string)($data['message'] ?? ''));
        if ($ticketId === '' || strlen($body) < 2 || strlen($body) > 10000) {
            ResponseHelper::error('A ticket ID and message between 2 and 10,000 characters are required', 422);
        }
        $db = new Database();
        try {
            $db->beginTransaction();
            $db->queryStrict("SELECT ticket_id, status FROM support_tickets WHERE ticket_id = :ticket_id AND tenant_id = :tenant_id LIMIT 1 FOR UPDATE");
            $db->bindStrict(':ticket_id', $ticketId);
            $db->bindStrict(':tenant_id', $user->tenant_id);
            $ticket = $db->singleStrict();
            if (!$ticket) {
                $db->rollBack();
                ResponseHelper::error('Support ticket not found', 404);
            }
            if (in_array($ticket->status, ['resolved','closed'], true)) {
                $db->rollBack();
                ResponseHelper::error('This ticket is closed. Please create a new ticket for further assistance.', 409);
            }
            $db->queryStrict("
                INSERT INTO support_ticket_messages
                    (message_id, ticket_id, author_type, author_id, body, is_internal, created_at)
                VALUES (:message_id, :ticket_id, 'tenant', :author_id, :body, 0, NOW())
            ");
            $db->bindStrict(':message_id', 'msg_' . bin2hex(random_bytes(12)));
            $db->bindStrict(':ticket_id', $ticketId);
            $db->bindStrict(':author_id', $user->user_id);
            $db->bindStrict(':body', $body);
            $db->executeStrict();
            $db->queryStrict("UPDATE support_tickets SET status = 'open', last_message_at = NOW(), updated_at = NOW() WHERE ticket_id = :ticket_id");
            $db->bindStrict(':ticket_id', $ticketId);
            $db->executeStrict();
            $db->commit();
            ResponseHelper::success('Reply added to support ticket', ['ticket_id' => $ticketId, 'status' => 'open']);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Tenant support ticket reply failed: ' . $e->getMessage());
            ResponseHelper::error('Unable to send support ticket reply', 500);
        }
    }
}
