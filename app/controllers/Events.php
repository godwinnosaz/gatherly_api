<?php

class Events extends Controller
{
    public function __construct()
    {
        parent::__construct();
    }

    private function requireTenantEventScope(): void
    {
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Event operations currently require an organization-wide role assignment', 403);
        }
    }

    public function index()
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('events.view');
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Event listings currently require an organization-wide role assignment', 403);
        }
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : null;
        $limit = isset($_GET['limit']) ? min(200, max(1, (int)$_GET['limit'])) : null;

        if ($page !== null || $limit !== null) {
            $effectiveLimit = $limit ?: 50;
            $effectivePage = $page ?: 1;
            $offset = ($effectivePage - 1) * $effectiveLimit;

            $total = $this->userModel->getEventsCount($userData->tenant_id);
            $events = $this->userModel->getEventsByTenantPaginated($userData->tenant_id, $effectiveLimit, $offset);

            ResponseHelper::success('Events retrieved', $events, 200, [
                'pagination' => [
                    'total' => $total,
                    'page' => $effectivePage,
                    'limit' => $effectiveLimit,
                    'pages' => ceil($total / $effectiveLimit) ?: 1,
                ]
            ]);
        }

        $events = $this->userModel->getEventsByTenant($userData->tenant_id);
        ResponseHelper::success('Events retrieved', $events);
    }

    public function create()
    {
        $userData = $this->RouteProtecion();
        $this->requireTenantEventScope();
        $this->requireActiveSubscription();
        $this->authorizeAction('events.create');
        $data = $this->getData();
        if (empty($data['title'])) {
            ResponseHelper::error('Event title is required', 400);
        }
        if (empty($data['event_date'])) {
            ResponseHelper::error('Event date is required', 400);
        }

        $storedFlyer = null;
        try {
            if (isset($_FILES['flyer']) && ($_FILES['flyer']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $storedFlyer = ImageAssetStorage::storeEventFlyer($_FILES['flyer']);
                $data['image_url'] = $storedFlyer['url'];
                $data['thumbnail_url'] = $storedFlyer['url'];
                $data['cover_image_url'] = $storedFlyer['url'];
            }
            $data['tenant_id'] = $userData->tenant_id;
            $data['user_id'] = $userData->user_id ?? $userData->id;
            $data['status'] = 'scheduled';
            if ($this->userModel->addEvent($data)) {
                ResponseHelper::success('Event scheduled', ['image_url' => $data['image_url'] ?? null]);
            }
            if ($storedFlyer && is_file($storedFlyer['path'])) unlink($storedFlyer['path']);
            ResponseHelper::error('Failed to schedule event', 500);
        } catch (InvalidArgumentException $e) {
            ResponseHelper::error($e->getMessage(), 422);
        } catch (Throwable $e) {
            if ($storedFlyer && is_file($storedFlyer['path'])) unlink($storedFlyer['path']);
            error_log('Event creation failed: ' . $e->getMessage());
            ResponseHelper::error('Failed to create event', 500);
        }
    }

    public function update($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireTenantEventScope();
        $this->requireActiveSubscription();
        $this->authorizeAction('events.create');

        if (!$id) {
            ResponseHelper::error('Event ID is required', 400);
        }

        $existing = $this->userModel->getEventById($id, $userData->tenant_id);
        if (!$existing) {
            ResponseHelper::error('Event not found or access denied', 404);
        }

        $data = $this->getData();
        if (isset($data['title']) && trim((string) $data['title']) === '') {
            ResponseHelper::error('Event title is required', 400);
        }
        if (isset($data['event_date']) && empty($data['event_date'])) {
            ResponseHelper::error('Event date is required', 400);
        }

        $storedFlyer = null;
        try {
            if (isset($_FILES['flyer']) && ($_FILES['flyer']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $storedFlyer = ImageAssetStorage::storeEventFlyer($_FILES['flyer']);
                $data['image_url'] = $storedFlyer['url'];
                $data['thumbnail_url'] = $storedFlyer['url'];
                $data['cover_image_url'] = $storedFlyer['url'];
            }
            if ($this->userModel->updateEventRecord($id, $userData->tenant_id, $data)) {
                $updated = $this->userModel->getEventById($id, $userData->tenant_id);
                ResponseHelper::success('Event updated successfully', $updated);
            }
            if ($storedFlyer && is_file($storedFlyer['path'])) unlink($storedFlyer['path']);
            ResponseHelper::error('Failed to update event', 500);
        } catch (InvalidArgumentException $e) {
            ResponseHelper::error($e->getMessage(), 422);
        } catch (Throwable $e) {
            if ($storedFlyer && is_file($storedFlyer['path'])) unlink($storedFlyer['path']);
            error_log('Event update failed: ' . $e->getMessage());
            ResponseHelper::error('Failed to update event', 500);
        }
    }

    public function show($id = null)
    {
        $userData = $this->RouteProtecion();
        $this->authorizeAction('events.view');
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            ResponseHelper::error('Event details currently require an organization-wide role assignment', 403);
        }
        if (!$id) ResponseHelper::error('Event ID required', 400);
        $event = $this->userModel->getEventById($id, $userData->tenant_id);
        if (!$event) ResponseHelper::error('Event not found or access denied', 404);
        ResponseHelper::success('Event details retrieved', $event);
    }

    public function publicShow($id = null)
    {
        if (!$id) {
            ResponseHelper::error('Event ID required', 400);
        }

        $event = $this->userModel->getPublicEventById($id);
        if (!$event) {
            ResponseHelper::error('Event not found', 404);
        }

        $publicEvent = clone $event;
        unset($publicEvent->tenant_id, $publicEvent->user_id, $publicEvent->created_at, $publicEvent->updated_at);
        ResponseHelper::success('Event details retrieved', $publicEvent);
    }

    public function publicRegister()
    {
        $data = $this->getData();

        $eventId = trim((string) ($data['event_id'] ?? ''));
        $name = trim((string) ($data['name'] ?? $data['full_name'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? ''));
        $dob = trim((string) ($data['date_of_birth'] ?? ''));

        if ($eventId === '' || $name === '' || $email === '' || $phone === '' || $dob === '') {
            ResponseHelper::error('Event ID, full name, email, phone number, and date of birth are required', 400);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            ResponseHelper::error('A valid email address is required', 422);
        }

        $event = $this->userModel->getPublicEventById($eventId);
        if (!$event) {
            ResponseHelper::error('Event not found', 404);
        }

        $normalizedDob = $this->normalizeDateOfBirth($dob);
        if (!$normalizedDob) {
            ResponseHelper::error('Please provide a valid date of birth in YYYY-MM-DD format', 422);
        }

        if ($this->userModel->eventGuestRegistrationExists($eventId, $email)) {
            ResponseHelper::error('This email has already been registered for this event', 409);
        }

        $registration = [
            'event_id' => $eventId,
            'tenant_id' => $event->tenant_id,
            'guest_name' => $name,
            'email' => $email,
            'phone' => $phone,
            'date_of_birth' => $normalizedDob,
            'status' => 'registered',
            'source' => 'public',
        ];

        $created = $this->userModel->createPublicEventRegistration($registration);
        if (!$created) {
            ResponseHelper::error('Failed to register guest for this event', 500);
        }

        ResponseHelper::success('Registration submitted successfully', [
            'registration_id' => $created,
            'event_id' => $eventId,
            'status' => 'registered',
            'guest' => [
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'date_of_birth' => $normalizedDob,
            ],
        ]);
    }

    private function normalizeDateOfBirth($value)
    {
        if (empty($value)) {
            return null;
        }

        $raw = trim((string) $value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            $date = DateTime::createFromFormat('Y-m-d', $raw);
            if ($date && $date->format('Y-m-d') === $raw) {
                return $raw;
            }
        }

        $date = DateTime::createFromFormat('d/m/Y', $raw);
        if ($date) {
            return $date->format('Y-m-d');
        }

        $date = DateTime::createFromFormat('m/d/Y', $raw);
        if ($date) {
            return $date->format('Y-m-d');
        }

        return null;
    }

    public function attendance($eventId = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireTenantEventScope();
        if (!$eventId) ResponseHelper::error('Event ID required', 400);

        $event = $this->userModel->getEventById($eventId, $userData->tenant_id);
        if (!$event) ResponseHelper::error('Event not found or access denied', 404);

        $this->authorizeAction('events.checkin');
        $attendees = $this->userModel->getEventAttendance($eventId, $userData->tenant_id);
        ResponseHelper::success('Event attendance retrieved', ['attendees' => $attendees]);
    }

    public function registrations($eventId = null)
    {
        $userData = $this->RouteProtecion();
        $this->requireTenantEventScope();
        if (!$eventId) {
            ResponseHelper::error('Event ID required', 400);
        }

        $event = $this->userModel->getEventById($eventId, $userData->tenant_id);
        if (!$event) {
            ResponseHelper::error('Event not found or access denied', 404);
        }

        $this->authorizeAction('events.checkin');
        $registrations = $this->userModel->getEventGuestRegistrations($eventId, $userData->tenant_id);
        ResponseHelper::success('Event guest registrations retrieved', ['registrations' => $registrations]);
    }

    public function rsvp()
    {
        $userData = $this->RouteProtecion();
        $data = $this->getData();
        if (empty($data['event_id']) || empty($data['status'])) {
            ResponseHelper::error('Event ID and status are required', 400);
        }
        if (!in_array($data['status'], ['rsvp', 'checked_in', 'cancelled'], true)) {
            ResponseHelper::error('Status must be rsvp, checked_in, or cancelled', 422);
        }

        if ($this->userModel->updateRSVP($userData->tenant_id, $userData->user_id ?? $userData->id, $data['event_id'], $data['status'])) {
            ResponseHelper::success('RSVP updated');
        } else {
            ResponseHelper::error('Failed to update RSVP', 500);
        }
    }

    private function assertEventCheckInWindow($event): void
    {
        try {
            $eventStartsAt = new DateTimeImmutable((string) $event->event_date);
            $checkInClosesAt = $eventStartsAt->modify('+4 hours');
            $now = new DateTimeImmutable('now', $eventStartsAt->getTimezone());
        } catch (Throwable $e) {
            error_log('Unable to validate event check-in window: ' . $e->getMessage());
            ResponseHelper::error('The event start time is invalid. Check-in is unavailable.', 422);
        }

        if ($now < $eventStartsAt) {
            ResponseHelper::error('Check-in opens when the event starts. Early check-in is not permitted.', 403);
        }
        if ($now > $checkInClosesAt) {
            ResponseHelper::error('The four-hour event check-in window has closed.', 403);
        }
    }
    public function checkIn()
    {
        $userData = $this->RouteProtecion();
        $this->requireTenantEventScope();
        $this->authorizeAction('events.checkin');
        $data = $this->getData();
        if (empty($data['member_id']) || empty($data['event_id'])) {
            ResponseHelper::error('Member ID and event ID are required', 422);
        }
        $event = $this->userModel->getEventById($data['event_id'], $userData->tenant_id);
        if (!$event || !$this->userModel->getMemberById($data['member_id'], $userData->tenant_id)) {
            ResponseHelper::error('Event or member not found or access denied', 404);
        }

        $this->assertEventCheckInWindow($event);

        $result = $this->userModel->markAttendance($data['member_id'], $data['event_id'], $userData->tenant_id, $userData->user_id ?? $userData->id);
        if ($result === 'already_checked_in') {
            ResponseHelper::error('Member is already checked in for this event', 409);
        }
        if ($result === 'checked_in') {
            try {
                require_once APPROOT . '/services/FollowUpTriggerService.php';
                $triggerService = new FollowUpTriggerService($this->userModel);
                $triggerService->onEventAttended($data['member_id'], $data['event_id'], $userData->tenant_id, $userData->branch_id ?? null);
            } catch (Throwable $e) {
                error_log('FollowUp trigger error on event attendance: ' . $e->getMessage());
            }
            ResponseHelper::success('Member checked in');
        }
        ResponseHelper::error('Failed to check in', 500);
    }

    public function checkInGuest()
    {
        $userData = $this->RouteProtecion();
        $this->requireTenantEventScope();
        $this->authorizeAction('events.checkin');
        $data = $this->getData();
        if (empty($data['event_id']) || empty($data['registration_id'])) {
            ResponseHelper::error('Event ID and registration ID are required', 422);
        }

        $event = $this->userModel->getEventById($data['event_id'], $userData->tenant_id);
        if (!$event) {
            ResponseHelper::error('Event not found or access denied', 404);
        }
        $this->assertEventCheckInWindow($event);

        $result = $this->userModel->markGuestRegistrationCheckedIn(
            $data['registration_id'],
            $data['event_id'],
            $userData->tenant_id
        );
        if ($result === 'already_checked_in') {
            ResponseHelper::error('Guest is already checked in for this event', 409);
        }
        if ($result) {
            ResponseHelper::success('Guest checked in');
        }

        ResponseHelper::error('Guest registration not found or could not be checked in', 404);
    }
}
