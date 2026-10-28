<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Validator;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\FlightAdminService;

/** Flight scheduling, status, cancellations, and fares. Admins and operations staff can read and change status. */
final class AdminFlightController
{
    private AuthService $auth;
    private FlightAdminService $flights;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->flights = new FlightAdminService();
    }

    /** GET /api/admin/flights?date=&status=&q= */
    public function index(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        $v = new Validator($request->query);
        $date = $v->date('date', required: false) ?? '';
        $status = $v->choice('status', array_merge(['any'], FlightAdminService::STATUSES, ['scheduled', 'cancelled']), 'any');
        $q = $v->text('q', 0, 40, required: false);
        $v->validate();
        return $this->flights->list([
            'date' => $date,
            'status' => $status === 'any' ? '' : $status,
            'q' => $q,
        ]);
    }

    /** GET /api/admin/flights/{id} */
    public function show(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        return $this->flights->detail($this->id($params));
    }

    /** POST /api/admin/flights (admin) */
    public function create(Request $request, array $params): never
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        $result = $this->flights->create($request->json(), (int) $ctx['user']['id'], $request->ip);
        \SkyRoute\Core\Response::json($result, 201);
    }

    /** PUT /api/admin/flights/{id} (admin) */
    public function update(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        return $this->flights->update($this->id($params), $request->json(), (int) $ctx['user']['id'], $request->ip);
    }

    /** POST /api/admin/flights/{id}/status (admin, operations) */
    public function status(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin', 'operations']);
        $body = $request->json();
        $delay = isset($body['delay_minutes']) ? (int) $body['delay_minutes'] : null;
        if ($delay !== null && ($delay < 0 || $delay > 1440)) {
            HttpException::validation(['delay_minutes' => 'Delay must be between 0 and 1440 minutes.']);
        }
        return $this->flights->setStatus($this->id($params), (string) ($body['status'] ?? ''), $delay,
            mb_substr(trim((string) ($body['note'] ?? '')), 0, 200), (int) $ctx['user']['id'], $request->ip);
    }

    /** POST /api/admin/flights/{id}/cancel (admin, operations). Refunds every affected confirmed booking in full. */
    public function cancel(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin', 'operations']);
        $v = new Validator($request->json());
        $reason = $v->text('reason', 5, 200, required: true, label: 'Reason');
        $v->validate();
        return $this->flights->cancel($this->id($params), $reason, (int) $ctx['user']['id'], $request->ip);
    }

    /** PUT /api/admin/flights/{id}/fares/{cabin} (admin) */
    public function fare(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        $cabin = (string) ($params['cabin'] ?? '');
        if (!in_array($cabin, ['economy', 'premium_economy', 'business', 'first'], true)) {
            HttpException::validation(['cabin' => 'Unknown cabin class.']);
        }
        return $this->flights->updateFare($this->id($params), $cabin, $request->json(), (int) $ctx['user']['id'], $request->ip);
    }

    private function id(array $params): int
    {
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new HttpException(422, 'validation_failed', 'Flight id must be a positive integer.');
        }
        return (int) $id;
    }
}
