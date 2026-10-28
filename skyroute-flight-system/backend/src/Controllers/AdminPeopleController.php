<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Response;
use SkyRoute\Core\Validator;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\PeopleAdminService;

/** Users, crew, and rosters. User management and crew changes are admin only. */
final class AdminPeopleController
{
    private AuthService $auth;
    private PeopleAdminService $people;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->people = new PeopleAdminService();
    }

    public function users(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin'], verifyCsrf: false);
        $v = new Validator($request->query);
        $q = $v->text('q', 0, 60, required: false);
        $role = $v->choice('role', ['any', 'passenger', 'operations', 'admin'], 'any');
        $v->validate();
        return $this->people->users($q, $role);
    }

    public function userStatus(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        $body = $request->json();
        if (!is_bool($body['is_active'] ?? null)) {
            HttpException::validation(['is_active' => 'Send true or false.']);
        }
        return $this->people->setActive($this->id($params), $body['is_active'], (int) $ctx['user']['id'], $request->ip);
    }

    /** PUT /api/admin/users/{id}/role : requires the admin's current password in the body. */
    public function userRole(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        $body = $request->json();
        return $this->people->setRole($this->id($params), (string) ($body['role'] ?? ''),
            (string) ($body['admin_password'] ?? ''), (int) $ctx['user']['id'], $request->ip);
    }

    public function crewIndex(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        return $this->people->crewList();
    }

    public function crewStore(Request $request, array $params): never
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        Response::json($this->people->crewSave(null, $request->json(), (int) $ctx['user']['id'], $request->ip), 201);
    }

    public function crewUpdate(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        return $this->people->crewSave($this->id($params), $request->json(), (int) $ctx['user']['id'], $request->ip);
    }

    public function rosterIndex(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        $v = new Validator($request->query);
        $from = $v->date('from', required: true) ?? '';
        $to = $v->date('to', required: true) ?? '';
        $v->validate();
        return $this->people->rosters($from, $to);
    }

    public function rosterStore(Request $request, array $params): never
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        $body = $request->json();
        $crew = (string) ($body['crew_id'] ?? '');
        $flight = (string) ($body['flight_id'] ?? '');
        if (!ctype_digit($crew) || !ctype_digit($flight)) {
            HttpException::validation(['crew_id' => 'Choose a crew member and a flight.']);
        }
        Response::json($this->people->assign((int) $crew, (int) $flight, (int) $ctx['user']['id'], $request->ip), 201);
    }

    public function rosterDestroy(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        return $this->people->unassign($this->id($params), (int) $ctx['user']['id'], $request->ip);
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
