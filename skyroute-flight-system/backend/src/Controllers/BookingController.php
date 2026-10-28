<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Response;
use SkyRoute\Core\Validator;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\BookingService;

final class BookingController
{
    private AuthService $auth;
    private BookingService $bookings;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->bookings = new BookingService();
    }

    /** POST /api/bookings/quote : validates and prices without reserving seats. */
    public function quote(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request);
        return $this->bookings->quote((int) $ctx['user']['id'], $request->json());
    }

    /** POST /api/bookings : reserves seats and creates a PENDING_PAYMENT booking. Requires an Idempotency-Key header. */
    public function create(Request $request, array $params): never
    {
        $ctx = $this->auth->requireUser($request);
        $key = (string) $request->header('idempotency-key');
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $key) !== 1) {
            throw new HttpException(422, 'idempotency_key_required', 'A unique Idempotency-Key header (16 to 64 characters) is required.');
        }

        $result = $this->bookings->create((int) $ctx['user']['id'], $request->json(), $key, $request->ip);
        Response::json($result['booking'], $result['replayed'] ? 200 : 201, ['replayed' => $result['replayed']]);
    }

    /** GET /api/bookings : the current user's bookings, newest first. */
    public function index(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request, verifyCsrf: false);
        $v = new Validator($request->query);
        $filters = [
            'status' => $v->choice('status', ['any', 'PENDING_PAYMENT', 'CONFIRMED', 'CANCELLED', 'EXPIRED', 'REFUNDED'], 'any'),
            'period' => $v->choice('period', ['all', 'upcoming', 'past'], 'all'),
            'q' => $v->text('q', 0, 60, required: false),
        ];
        $v->validate();
        return $this->bookings->listFor((int) $ctx['user']['id'], $filters);
    }

    /** GET /api/bookings/{id} */
    public function show(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request, verifyCsrf: false);
        return $this->bookings->get((int) $ctx['user']['id'], $this->id($params));
    }

    /** POST /api/bookings/{id}/release */
    public function release(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request);
        return $this->bookings->release((int) $ctx['user']['id'], $this->id($params), $request->ip);
    }

    private function id(array $params): int
    {
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new HttpException(422, 'validation_failed', 'Booking id must be a positive integer.');
        }
        return (int) $id;
    }
}
