<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Response;
use SkyRoute\Core\Validator;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\FleetAdminService;

/** Aircraft, maintenance, airports, and fare rules. Reads are for staff; changes are admin only. */
final class AdminFleetController
{
    private AuthService $auth;
    private FleetAdminService $fleet;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->fleet = new FleetAdminService();
    }

    public function aircraftIndex(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        return $this->fleet->aircraftList();
    }

    public function aircraftStore(Request $request, array $params): never
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        Response::json($this->fleet->aircraftCreate($request->json(), (int) $ctx['user']['id'], $request->ip), 201);
    }

    public function aircraftUpdate(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        return $this->fleet->aircraftUpdate($this->id($params), $request->json(), (int) $ctx['user']['id'], $request->ip);
    }

    public function maintenance(Request $request, array $params): never
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        Response::json($this->fleet->addMaintenance($this->id($params), $request->json(), (int) $ctx['user']['id'], $request->ip), 201);
    }

    public function airportsIndex(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        $v = new Validator($request->query);
        $q = $v->text('q', 0, 40, required: false);
        $v->validate();
        return $this->fleet->airportsList($q);
    }

    public function airportStore(Request $request, array $params): never
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        Response::json($this->fleet->airportSave(null, $request->json(), (int) $ctx['user']['id'], $request->ip), 201);
    }

    public function airportUpdate(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        return $this->fleet->airportSave($this->id($params), $request->json(), (int) $ctx['user']['id'], $request->ip);
    }

    public function fareClassesIndex(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        return $this->fleet->fareClasses();
    }

    public function fareClassUpdate(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        return $this->fleet->fareClassUpdate($this->id($params), $request->json(), (int) $ctx['user']['id'], $request->ip);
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
