<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\Request;
use SkyRoute\Core\Validator;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\OpsService;

final class AdminOpsController
{
    private AuthService $auth;
    private OpsService $ops;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->ops = new OpsService();
    }

    /** GET /api/admin/dashboard */
    public function dashboard(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        return $this->ops->dashboard();
    }

    /** GET /api/admin/operations */
    public function operations(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        return $this->ops->operations();
    }

    /** GET /api/admin/audit-logs?action=&entity=&limit= (admin only) */
    public function audit(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin'], verifyCsrf: false);
        $v = new Validator($request->query);
        $action = $v->text('action', 0, 60, required: false);
        $entity = $v->choice('entity', ['', 'flight', 'aircraft', 'airport', 'user', 'booking', 'booking_change_request', 'fare_class', 'flight_fare', 'crew_member', 'crew_roster', 'payment'], '');
        $limit = (int) ($v->text('limit', 1, 3, required: false) ?: 100);
        $v->validate();
        return $this->ops->auditLog($action, (string) $entity, max(1, min(200, $limit)));
    }
}
