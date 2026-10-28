<?php
declare(strict_types=1);

namespace SkyRoute\Controllers;

use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Core\Response;
use SkyRoute\Core\Validator;
use SkyRoute\Repositories\BookingRepository;
use SkyRoute\Services\AttachmentStore;
use SkyRoute\Services\AuthService;
use SkyRoute\Services\FaqKnowledge;
use SkyRoute\Services\RateLimiter;
use SkyRoute\Services\SupportAssistant;
use SkyRoute\Services\SupportService;

/** Customer support: assistant, FAQ, support requests, replies, and attachments. */
final class SupportController
{
    private AuthService $auth;
    private SupportService $support;
    private RateLimiter $limiter;

    public function __construct()
    {
        $this->auth = new AuthService();
        $this->support = new SupportService();
        $this->limiter = new RateLimiter();
    }

    /** GET /api/support/faq (public) */
    public function faq(Request $request, array $params): array
    {
        return array_map(fn (array $e) => [
            'id' => $e['id'], 'question' => $e['question'], 'answer' => $e['answer'],
            'link' => $e['link'], 'link_label' => $e['link_label'],
        ], FaqKnowledge::entries());
    }

    /**
     * POST /api/ai/chat (public; personalised when signed in).
     * The body holds a message list only. The server ignores any system role and any other field.
     */
    public function chat(Request $request, array $params): array
    {
        $user = $this->auth->authenticate($request);
        $ipOk = $this->limiter->allow('ai:ip:' . $request->ip, 30, 600);
        $userOk = $user === null || $this->limiter->allow('ai:user:' . $user['user']['id'], 40, 600);
        if (!$ipOk || !$userOk) {
            throw new HttpException(429, 'too_many_attempts', 'You are sending messages too quickly. Please wait a few minutes.');
        }
        $body = $request->json();
        if (!isset($body['messages']) || !is_array($body['messages'])) {
            HttpException::validation(['messages' => 'Send a list of messages.']);
        }
        return (new SupportAssistant())->chat($user['user'] ?? null, $body['messages']);
    }

    /** GET /api/support/tickets */
    public function index(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request, verifyCsrf: false);
        return $this->support->listMine((int) $ctx['user']['id']);
    }

    /** POST /api/support/tickets */
    public function store(Request $request, array $params): never
    {
        $ctx = $this->auth->requireUser($request);
        Response::json($this->support->create((int) $ctx['user']['id'], $request->json(), $request->ip), 201);
    }

    /** GET /api/support/tickets/{id} */
    public function show(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request, verifyCsrf: false);
        return $this->support->detail((int) $ctx['user']['id'], $this->id($params), false);
    }

    /** POST /api/support/tickets/{id}/messages */
    public function reply(Request $request, array $params): array
    {
        $ctx = $this->auth->requireUser($request);
        $v = new Validator($request->json());
        $body = $v->text('body', 2, 2000, label: 'Message');
        $v->validate();
        return $this->support->customerReply((int) $ctx['user']['id'], $this->id($params), $body, $request->ip);
    }

    /** POST /api/support/tickets/{id}/attachments : JSON body with filename and base64 content. */
    public function attach(Request $request, array $params): never
    {
        $ctx = $this->auth->requireUser($request);
        $body = $request->json();
        $v = new Validator($body);
        $filename = $v->text('filename', 1, 200, label: 'File name');
        $v->validate();
        $saved = $this->support->attach((int) $ctx['user']['id'], $this->id($params), $filename,
            (string) ($body['content_base64'] ?? ''), false, $request->ip);
        Response::json($saved, 201);
    }

    /** GET /api/support/attachments/{id} : owner or staff only. */
    public function download(Request $request, array $params): never
    {
        $ctx = $this->auth->requireUser($request, verifyCsrf: false);
        $id = (string) ($params['id'] ?? '');
        if (!ctype_digit($id)) {
            throw new HttpException(422, 'validation_failed', 'Attachment id must be a positive integer.');
        }
        $file = AttachmentStore::forDownload((int) $id);
        $isStaff = in_array($ctx['user']['role'], ['admin', 'operations'], true);
        if (!$isStaff) {
            $stmt = \SkyRoute\Core\Database::connection()->prepare('SELECT user_id FROM support_tickets WHERE id = :t');
            $stmt->execute([':t' => $file['ticket_id']]);
            if ((int) $stmt->fetchColumn() !== (int) $ctx['user']['id']) {
                throw new HttpException(404, 'not_found', 'Attachment not found.');
            }
        }
        Response::binary((string) file_get_contents($file['path']), $file['mime'], $file['name']);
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
