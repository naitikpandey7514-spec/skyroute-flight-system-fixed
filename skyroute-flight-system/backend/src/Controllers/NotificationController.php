<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Repositories\NotificationRepository;
use SkyRoute\Services\AuthService;

final class NotificationController
{
    private AuthService $auth;
    private NotificationRepository $notifications;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->notifications = new NotificationRepository();
    }

    /** GET /api/notifications */
    public function index(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request, verifyCsrf: false);
        return array_map(static fn (array $n) => [
            'id' => (int) $n['id'],
            'type' => $n['type'],
            'title' => $n['title'],
            'body' => $n['body'],
            'booking_id' => $n['booking_id'] !== null ? (int) $n['booking_id'] : null,
            'read' => $n['read_at'] !== null,
            'created_at' => (new \DateTimeImmutable($n['created_at']))->format(DATE_ATOM),
        ], $this->notifications->listForUser((int) $ctx['user']['id']));
    }

    /** POST /api/notifications/{id}/read */
    public function read(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request);
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id) || !$this->notifications->markRead((int) $ctx['user']['id'], (int) $id)) {
            throw new HttpException(404, 'not_found', 'Notification not found.');
        }
        return ['message' => 'Marked as read.'];
    }
}
