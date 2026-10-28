<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Validator;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\SupportService;

/** Staff support queue. Admins and operations staff both work tickets. */
final class AdminSupportController
{
    private AuthService $auth;
    private SupportService $support;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->support = new SupportService();
    }

    /** GET /api/admin/support/tickets?status=&category=&priority=&mine=1 */
    public function index(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        $v = new Validator($request->query);
        $filters = [
            'status' => $v->choice('status', array_merge(['any'], SupportService::STATUSES), 'any'),
            'category' => $v->choice('category', array_merge(['any'], SupportService::CATEGORIES), 'any'),
            'priority' => $v->choice('priority', array_merge(['any'], SupportService::PRIORITIES), 'any'),
            'mine' => (string) ($request->query['mine'] ?? '') === '1',
            'me' => (int) $ctx['user']['id'],
        ];
        $v->validate();
        return $this->support->staffList($filters);
    }

    /** GET /api/admin/support/tickets/{id} : includes internal notes. */
    public function show(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        return $this->support->detail((int) $ctx['user']['id'], $this->id($params), true);
    }

    /** POST /api/admin/support/tickets/{id}/messages : body, internal flag. */
    public function reply(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin', 'operations']);
        $v = new Validator($request->json());
        $body = $v->text('body', 2, 2000, label: 'Message');
        $internal = $v->bool('internal');
        $v->validate();
        return $this->support->staffReply((int) $ctx['user']['id'], $this->id($params), $body, $internal, $request->ip);
    }

    /** PATCH /api/admin/support/tickets/{id} : status, priority, assign_to_me, note (required when closing). */
    public function update(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin', 'operations']);
        return $this->support->staffUpdate((int) $ctx['user']['id'], $this->id($params), $request->json(), $request->ip);
    }

    /** POST /api/admin/flights/{id}/notify : ops notice to all passengers on a flight. */
    public function flightNotice(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin', 'operations']);
        $v = new Validator($request->json());
        $message = $v->text('message', 10, 300, label: 'Message');
        $v->validate();
        return $this->support->flightNotice((int) $ctx['user']['id'], $this->id($params), $message, $request->ip);
    }

    private function id(array $params): int
    {
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new HttpException(422, 'validation_failed', 'Id must be a positive integer.');
        }
        return (int) $id;
    }
}
