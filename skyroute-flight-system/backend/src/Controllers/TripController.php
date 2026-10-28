<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Validator;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\BookingService;
use SkyRoute\Services\CancellationService;
use SkyRoute\Services\RefundService;
use SkyRoute\Services\RescheduleService;

/** Cancellations, simulated refunds, and reschedule requests. */
final class TripController
{
    private AuthService $auth;
    private BookingService $bookings;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->bookings = new BookingService();
    }

    /** POST /api/bookings/{id}/cancellation/quote */
    public function cancelQuote(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request);
        return (new CancellationService())->quote((int) $ctx['user']['id'], $this->id($params));
    }

    /** POST /api/bookings/{id}/cancel : cancels the booking and starts the simulated refund. */
    public function cancel(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request);
        $v = new Validator($request->json());
        $reason = $v->text('reason', 0, 200, required: false);
        $v->validate();

        $userId = (int) $ctx['user']['id'];
        $id = $this->id($params);
        $result = (new CancellationService())->cancel($userId, $id, $reason !== '' ? $reason : 'Passenger request', $request->ip);
        return [
            'cancellation' => $result['cancellation'],
            'booking' => $this->bookings->get($userId, $id),
            'replayed' => $result['replayed'],
        ];
    }

    /** GET /api/bookings/{id}/change-requests */
    public function changes(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request, verifyCsrf: false);
        $booking = $this->bookings->get((int) $ctx['user']['id'], $this->id($params));
        return $booking['change_requests'];
    }

    /** POST /api/bookings/{id}/change-requests/quote */
    public function changeQuote(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request);
        [$leg, $flightId] = $this->changeInput($request);
        return (new RescheduleService())->quote((int) $ctx['user']['id'], $this->id($params), $leg, $flightId);
    }

    /** POST /api/bookings/{id}/change-requests : creates a pending request for staff review. */
    public function changeCreate(Request $request, array $params): never
    {
        $ctx = $this->auth->requireUser($request);
        [$leg, $flightId, $reason] = $this->changeInput($request, true);
        $userId = (int) $ctx['user']['id'];
        $id = $this->id($params);
        $created = (new RescheduleService())->create($userId, $id, $leg, $flightId, $reason, $request->ip);
        \SkyRoute\Core\Response::json(['id' => $created['id'], 'booking' => $this->bookings->get($userId, $id)], 201);
    }

    /** POST /api/change-requests/{id}/withdraw */
    public function changeWithdraw(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request);
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new HttpException(422, 'validation_failed', 'Request id must be a positive integer.');
        }
        return (new RescheduleService())->withdraw((int) $ctx['user']['id'], (int) $id, $request->ip);
    }

    /** GET /api/refunds/{id} */
    public function refund(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request, verifyCsrf: false);
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new HttpException(422, 'validation_failed', 'Refund id must be a positive integer.');
        }
        return (new RefundService())->show((int) $ctx['user']['id'], (int) $id);
    }

    /** @return array{0:string,1:int,2?:string} */
    private function changeInput(Request $request, bool $withReason = false): array
    {
        $v = new Validator($request->json());
        $leg = $v->choice('leg', ['outbound', 'return'], null, true) ?? '';
        $flight = (string) ($request->json()['flight_id'] ?? '');
        if (!ctype_digit($flight)) {
            $v->fail('flight_id', 'Choose a replacement flight.');
        }
        $reason = $withReason ? $v->text('reason', 0, 200, required: false) : '';
        $v->validate();
        return $withReason ? [$leg, (int) $flight, $reason] : [$leg, (int) $flight];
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
