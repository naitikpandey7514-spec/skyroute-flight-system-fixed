<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Validator;
use SkyRoute\Services\AdminBookingService;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\BookingService;

/** Staff booking search, booking detail, and reschedule approvals. */
final class AdminBookingController
{
    private AuthService $auth;
    private AdminBookingService $admin;
    private BookingService $bookings;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->admin = new AdminBookingService();
        $this->bookings = new BookingService();
    }

    /** GET /api/admin/bookings?q=&status= */
    public function index(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        $v = new Validator($request->query);
        $q = $v->text('q', 0, 60, required: false);
        $status = $v->choice('status', ['any', 'PENDING_PAYMENT', 'CONFIRMED', 'CANCELLED', 'EXPIRED', 'REFUNDED'], 'any');
        $v->validate();
        return $this->admin->bookings($q, $status);
    }

    /** GET /api/admin/bookings/{id} : full booking, including seats and tickets. */
    public function show(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        return $this->bookings->getById($this->id($params));
    }

    /** GET /api/admin/change-requests?status= */
    public function changes(Request $request, array $params): array
    {
        $this->auth->requireRole($request, ['admin', 'operations'], verifyCsrf: false);
        $v = new Validator($request->query);
        $status = $v->choice('status', ['any', 'pending', 'approved', 'rejected', 'withdrawn'], 'pending');
        $v->validate();
        return $this->admin->changes($status);
    }

    /** POST /api/admin/change-requests/{id}/approve */
    public function approve(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin', 'operations']);
        $note = mb_substr(trim((string) ($request->json()['note'] ?? '')), 0, 200);
        return $this->admin->approve($this->id($params), $note, (int) $ctx['user']['id'], $request->ip);
    }

    /** POST /api/admin/change-requests/{id}/reject */
    public function reject(Request $request, array $params): array
    {
        $ctx = $this->auth->requireRole($request, ['admin', 'operations']);
        $v = new Validator($request->json());
        $note = $v->text('note', 5, 200, required: true, label: 'Reason');
        $v->validate();
        return $this->admin->reject($this->id($params), $note, (int) $ctx['user']['id'], $request->ip);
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
