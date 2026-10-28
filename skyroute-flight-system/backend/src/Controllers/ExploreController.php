<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Response;
use SkyRoute\Core\Validator;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\DestinationService;
use SkyRoute\Services\FlightStatusService;
use SkyRoute\Services\RouteService;

/** Flight status, route explorer, destinations, trip planner, and saved plans. */
final class ExploreController
{
    private AuthService $auth;

    public function __construct()
    {
        $this->auth = new AuthService();
    }

    /** GET /api/flight-status/search?q=&date= (public) */
    public function statusSearch(Request $request, array $params): array
    {
        $v = new Validator($request->query);
        $q = $v->text('q', 2, 40);
        $date = $v->date('date', required: false) ?? '';
        $v->validate();
        return (new FlightStatusService())->search($q, $date);
    }

    /** GET /api/flights/{id}/status (public) */
    public function status(Request $request, array $params): array
    {
        return (new FlightStatusService())->forFlight($this->id($params));
    }

    /** GET /api/routes/distance?from=&to= */
    public function distance(Request $request, array $params): array
    {
        $v = new Validator($request->query);
        $from = $v->text('from', 3, 3);
        $to = $v->text('to', 3, 3);
        $v->validate();
        return (new RouteService())->distance($from, $to);
    }

    /** GET /api/routes/compare?from=&to=DEL,BOM,BLR */
    public function compare(Request $request, array $params): array
    {
        $v = new Validator($request->query);
        $from = $v->text('from', 3, 3);
        $to = array_filter(array_map('trim', explode(',', $v->raw('to'))));
        $v->validate();
        return (new RouteService())->compare($from, $to);
    }

    /** GET /api/airports/{iata}/nearby?radius= */
    public function nearby(Request $request, array $params): array
    {
        $v = new Validator($request->query);
        $radius = (int) ($v->text('radius', 1, 4, required: false) ?: 250);
        $v->validate();
        return (new RouteService())->nearby((string) ($params['iata'] ?? ''), max(10, min(1000, $radius)));
    }

    /** GET /api/destinations?q=&tag= */
    public function destinations(Request $request, array $params): array
    {
        $v = new Validator($request->query);
        $q = $v->text('q', 0, 60, required: false);
        $tag = $v->choice('tag', DestinationService::INTERESTS, '');
        $v->validate();
        return (new DestinationService())->list($q, (string) $tag);
    }

    /** GET /api/destinations/{slug} */
    public function destination(Request $request, array $params): array
    {
        return (new DestinationService())->show((string) ($params['slug'] ?? ''));
    }

    /** POST /api/trip-plans/preview : itinerary and estimate, nothing saved. */
    public function preview(Request $request, array $params): array
    {
        return (new DestinationService())->preview($request->json());
    }

    /** POST /api/trip-plans : saves a plan for the signed-in user. */
    public function save(Request $request, array $params): never
    {
        $ctx = $this->auth->requireUser($request);
        Response::json((new DestinationService())->savePlan((int) $ctx['user']['id'], $request->json(), $request->ip), 201);
    }

    /** GET /api/trip-plans */
    public function plans(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request, verifyCsrf: false);
        return (new DestinationService())->plans((int) $ctx['user']['id']);
    }

    /** GET /api/trip-plans/{id} */
    public function plan(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request, verifyCsrf: false);
        return (new DestinationService())->planDetail((int) $ctx['user']['id'], $this->id($params));
    }

    /** DELETE /api/trip-plans/{id} */
    public function deletePlan(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request);
        return (new DestinationService())->deletePlan((int) $ctx['user']['id'], $this->id($params), $request->ip);
    }

    /** POST /api/admin/destinations (admin) */
    public function adminStore(Request $request, array $params): never
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        Response::json((new DestinationService())->adminSave(null, $request->json(), (int) $ctx['user']['id'], $request->ip), 201);
    }

    /** PUT /api/admin/destinations/{id} (admin) */
    public function adminUpdate(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin']);
        return (new DestinationService())->adminSave($this->id($params), $request->json(), (int) $ctx['user']['id'], $request->ip);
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
