<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Response;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\BookingService;
use SkyRoute\Services\RateLimiter;
use SkyRoute\Services\TicketService;

final class TicketController
{
    private AuthService $auth;
    private BookingService $bookings;
    private RateLimiter $limiter;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->bookings = new BookingService();
        $this->limiter = new RateLimiter();
    }

    /** GET /api/bookings/{id}/ticket : e-ticket PDF. Available only after payment is confirmed. */
    public function ticket(Request $request, array $params): never
    {
        $booking = $this->owned($request, $params);
        if ($booking['status'] !== 'CONFIRMED') {
            throw new HttpException(409, 'not_issued', 'Tickets are available once payment is confirmed.');
        }
        Response::binary(TicketService::ticketPdf($booking), 'application/pdf', "SkyRoute-e-ticket-{$booking['reference']}.pdf");
    }

    /** GET /api/bookings/{id}/receipt : payment receipt PDF. Requires a successful payment. */
    public function receipt(Request $request, array $params): never
    {
        $booking = $this->owned($request, $params);
        if ($booking['payment'] === null) {
            throw new HttpException(409, 'no_receipt', 'A receipt is available after a successful payment.');
        }
        Response::binary(TicketService::receiptPdf($booking), 'application/pdf', "SkyRoute-receipt-{$booking['reference']}.pdf");
    }

    /** GET /api/verify/{reference}/{token} : public booking verification. Shares no passport or contact data. */
    public function verify(Request $request, array $params): array
    {
        if (!$this->limiter->allow("verify:ip:{$request->ip}", 60, 60)) {
            throw new HttpException(429, 'too_many_attempts', 'Too many verification requests. Please wait a minute.');
        }
        $reference = strtoupper((string) ($params['reference'] ?? ''));
        $token = strtolower((string) ($params['token'] ?? ''));
        if (preg_match('/^[A-Z2-9]{6}$/', $reference) !== 1 || preg_match('/^[a-f0-9]{24}$/', $token) !== 1) {
            return ['valid' => false, 'message' => 'This booking could not be verified. Check the reference and code.'];
        }
        return TicketService::verify($reference, $token);
    }

    private function owned(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request, verifyCsrf: false);
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new HttpException(422, 'validation_failed', 'Booking id must be a positive integer.');
        }
        return $this->bookings->get((int) $ctx['user']['id'], (int) $id);
    }
}
