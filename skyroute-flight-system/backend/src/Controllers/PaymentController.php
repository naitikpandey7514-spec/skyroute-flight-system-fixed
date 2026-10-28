<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Response;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\PaymentService;

final class PaymentController
{
    private AuthService $auth;
    private PaymentService $payments;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->payments = new PaymentService();
    }

    /** POST /api/payments : creates a DEMO payment attempt for a booking. Requires Idempotency-Key. */
    public function create(Request $request, array $params): never
    {
        $ctx = $this->auth->requireUser($request);
        $key = (string) $request->header('idempotency-key');
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $key) !== 1) {
            throw new HttpException(422, 'idempotency_key_required', 'A unique Idempotency-Key header (16 to 64 characters) is required.');
        }
        $result = $this->payments->create((int) $ctx['user']['id'], $request->json(), $key, $request->ip);
        Response::json($result['payment'], $result['replayed'] ? 200 : 201, ['replayed' => $result['replayed']]);
    }

    /** POST /api/payments/demo-process : runs the simulated outcome. Repeat calls return the stored result. */
    public function process(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request);
        $body = $request->json();
        $paymentId = ctype_digit((string) ($body['payment_id'] ?? '')) ? (int) $body['payment_id'] : 0;
        if ($paymentId === 0) {
            throw new HttpException(422, 'validation_failed', 'Payment id is required.', ['fields' => ['payment_id' => 'Payment id is required.']]);
        }
        return $this->payments->process((int) $ctx['user']['id'], $paymentId, (string) ($body['scenario'] ?? ''), $request->ip);
    }

    /** GET /api/payments/{id} */
    public function show(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request, verifyCsrf: false);
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new HttpException(422, 'validation_failed', 'Payment id must be a positive integer.');
        }
        return $this->payments->show((int) $ctx['user']['id'], (int) $id);
    }
}
