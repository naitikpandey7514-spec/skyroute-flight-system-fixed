<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use PDOException;
use SkyRoute\Core\Config;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;
use SkyRoute\Core\Request;
use SkyRoute\Repositories\PasswordResetRepository;
use SkyRoute\Repositories\SessionRepository;
use SkyRoute\Repositories\UserRepository;

/**
 * Authentication, sessions, CSRF checks, password reset, and role checks.
 *
 * Sessions are opaque random tokens stored hashed in user_sessions, sent to the browser as an
 * HttpOnly cookie. Every state-changing request from a logged-in user must also send the CSRF
 * token issued with the session in the X-CSRF-Token header.
 */
final class AuthService
{
    private const SESSION_REFRESH_SECONDS = 300;

    private UserRepository $users;
    private SessionRepository $sessions;
    private PasswordResetRepository $resets;
    private RateLimiter $limiter;
    private Mailer $mailer;
    private AuditLogger $audit;

    public function __construct()
    {
        $this->users = new UserRepository();
        $this->sessions = new SessionRepository();
        $this->resets = new PasswordResetRepository();
        $this->limiter = new RateLimiter();
        $this->mailer = new OutboxMailer();
        $this->audit = new AuditLogger();
    }

    /** Creates a passenger account, signs the user in, and returns the public user and CSRF token. */
    public function register(array $data, Request $request): array
    {
        if (!$this->limiter->allow('register:ip:' . $request->ip, 10, 3600)) {
            throw new HttpException(429, 'too_many_attempts', 'Too many accounts created from this network. Try again later.');
        }
        if ($this->users->findByEmail($data['email']) !== null) {
            throw new HttpException(409, 'email_taken', 'An account with this email already exists.');
        }

        try {
            $id = $this->users->create([
                'full_name' => $data['full_name'],
                'email' => $data['email'],
                'mobile' => $data['mobile'],
                'date_of_birth' => $data['date_of_birth'],
                'password_hash' => PasswordPolicy::hash($data['password']),
            ], [
                'address_line' => $data['address_line'],
                'nationality' => $data['nationality'],
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23505') {
                throw new HttpException(409, 'email_taken', 'An account with this email already exists.');
            }
            throw $e;
        }

        $csrf = $this->startSession($id, $request);
        $this->audit->record($id, 'auth.register', 'user', (string) $id, [], $request->ip);
        return ['user' => self::publicUser($this->users->findById($id)), 'csrf_token' => $csrf];
    }

    public function login(string $email, string $password, Request $request): array
    {
        $emailHash = hash('sha256', $email);
        $emailAllowed = $this->limiter->allow("login:email:{$emailHash}", 10, 900);
        $ipAllowed = $this->limiter->allow("login:ip:{$request->ip}", 40, 900);
        if (!$emailAllowed || !$ipAllowed) {
            throw new HttpException(429, 'too_many_attempts', 'Too many sign-in attempts. Please wait 15 minutes and try again.');
        }

        $user = $this->users->findByEmail($email);
        // Always run one password check so response timing does not reveal whether the email exists.
        $hash = $user['password_hash'] ?? PasswordPolicy::dummyHash();
        $passwordOk = PasswordPolicy::verify($password, $hash);

        if ($user === null || !$passwordOk) {
            $this->audit->record(null, 'auth.login_failed', 'user', null, ['email_sha256' => $emailHash], $request->ip);
            throw new HttpException(401, 'invalid_credentials', 'Email or password is incorrect.');
        }
        if (!Database::toBool($user['is_active'])) {
            throw new HttpException(403, 'account_disabled', 'This account is deactivated. Please contact support.');
        }

        $id = (int) $user['id'];
        if (PasswordPolicy::needsRehash($user['password_hash'])) {
            $this->users->updatePasswordHash($id, PasswordPolicy::hash($password));
        }

        // Remove the previous session if one exists, then issue a fresh token (prevents session fixation).
        $existing = $request->cookie(Config::get('session.cookie'));
        if ($existing !== null) {
            $this->sessions->deleteByHash(hash('sha256', $existing));
        }
        $this->sessions->deleteExpired();
        $this->users->recordLogin($id);
        $csrf = $this->startSession($id, $request);
        $this->audit->record($id, 'auth.login', 'user', (string) $id, [], $request->ip);

        return ['user' => self::publicUser($this->users->findById($id)), 'csrf_token' => $csrf];
    }

    /** Returns the authenticated user and session, or null. Refreshes the idle timeout occasionally. */
    public function authenticate(Request $request): ?array
    {
        $cookie = $request->cookie(Config::get('session.cookie'));
        if ($cookie === null) {
            return null;
        }
        $row = $this->sessions->findActive(hash('sha256', $cookie));
        if ($row === null || !Database::toBool($row['is_active'])) {
            return null;
        }

        $lastSeen = new DateTimeImmutable($row['last_seen_at']);
        if ($lastSeen < (new DateTimeImmutable('now'))->modify('-' . self::SESSION_REFRESH_SECONDS . ' seconds')) {
            $this->sessions->touch((int) $row['session_id'], $this->idleUntil());
        }

        return [
            'user' => self::publicUser($row),
            'csrf_token' => $row['csrf_token'],
            'session_id' => (int) $row['session_id'],
        ];
    }

    /**
     * Requires a valid session. Unsafe methods also require the matching CSRF header
     * unless $verifyCsrf is false.
     */
    public function requireUser(Request $request, bool $verifyCsrf = true): array
    {
        $context = $this->authenticate($request);
        if ($context === null) {
            throw new HttpException(401, 'unauthenticated', 'Please log in to continue.');
        }
        if ($verifyCsrf && !in_array($request->method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            $sent = (string) $request->header('x-csrf-token');
            if ($sent === '' || !hash_equals($context['csrf_token'], $sent)) {
                throw new HttpException(403, 'csrf_failed', 'Your session could not be verified. Refresh the page and try again.');
            }
        }
        return $context;
    }

    /** Requires a valid session whose role is one of the given roles. Authorization is always server-side. */
    public function requireRole(Request $request, array $roles, bool $verifyCsrf = true): array
    {
        $context = $this->requireUser($request, $verifyCsrf);
        if (!in_array($context['user']['role'], $roles, true)) {
            throw new HttpException(403, 'forbidden', 'You do not have permission to perform this action.');
        }
        return $context;
    }

    public function logout(Request $request, ?array $context): void
    {
        $cookie = $request->cookie(Config::get('session.cookie'));
        if ($cookie !== null) {
            $this->sessions->deleteByHash(hash('sha256', $cookie));
        }
        $this->clearCookie();
        if ($context !== null) {
            $this->audit->record((int) $context['user']['id'], 'auth.logout', 'user', (string) $context['user']['id'], [], $request->ip);
        }
    }

    public function changePassword(array $context, string $current, string $new, Request $request): void
    {
        $user = $this->users->findById((int) $context['user']['id']);
        if ($user === null || !PasswordPolicy::verify($current, $user['password_hash'])) {
            throw new HttpException(422, 'validation_failed', 'Please correct the highlighted fields.', [
                'fields' => ['current_password' => 'Current password is incorrect.'],
            ]);
        }
        $this->users->updatePasswordHash((int) $user['id'], PasswordPolicy::hash($new));
        // Sign out every other device; keep the current session so the user stays logged in here.
        $this->sessions->deleteForUser((int) $user['id'], (int) $context['session_id']);
        $this->audit->record((int) $user['id'], 'auth.password_changed', 'user', (string) $user['id'], [], $request->ip);
    }

    /** Always returns normally so the response never reveals whether the email is registered. */
    public function requestPasswordReset(string $email, Request $request): void
    {
        $emailHash = hash('sha256', $email);
        $allowed = $this->limiter->allow("reset:email:{$emailHash}", 5, 3600)
            && $this->limiter->allow("reset:ip:{$request->ip}", 20, 3600);
        if (!$allowed) {
            throw new HttpException(429, 'too_many_attempts', 'Too many reset requests. Please try again later.');
        }

        $user = $this->users->findByEmail($email);
        if ($user === null || !Database::toBool($user['is_active'])) {
            return;
        }

        $id = (int) $user['id'];
        $this->resets->invalidateForUser($id);
        $raw = bin2hex(random_bytes(32));
        $expires = (new DateTimeImmutable('now'))->modify('+' . Config::get('auth.reset_token_minutes') . ' minutes');
        $this->resets->create($id, hash('sha256', $raw), $expires);

        $link = rtrim((string) Config::get('frontend_url'), '/') . '/reset-password?token=' . $raw;
        $body = "Hello {$user['full_name']},\n\n"
            . "We received a request to reset your SkyRoute password. Open this link within "
            . Config::get('auth.reset_token_minutes') . " minutes:\n\n{$link}\n\n"
            . "If you did not request this, you can ignore this message. Your password will not change.\n";
        $this->mailer->send($user['email'], 'Reset your SkyRoute password', $body);
        $this->audit->record($id, 'auth.password_reset_requested', 'user', (string) $id, [], $request->ip);
    }

    public function resetPassword(string $rawToken, string $newPassword, Request $request): void
    {
        if (preg_match('/^[a-f0-9]{64}$/', $rawToken) !== 1) {
            throw new HttpException(422, 'invalid_token', 'This reset link is invalid or has expired. Request a new one.');
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $userId = $this->resets->consume(hash('sha256', $rawToken));
            if ($userId === null) {
                $pdo->rollBack();
                throw new HttpException(422, 'invalid_token', 'This reset link is invalid or has expired. Request a new one.');
            }
            $this->users->updatePasswordHash($userId, PasswordPolicy::hash($newPassword));
            $this->sessions->deleteForUser($userId);
            $pdo->commit();
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->audit->record($userId, 'auth.password_reset_completed', 'user', (string) $userId, [], $request->ip);
    }

    /** Issues a new session cookie and returns the CSRF token for the browser to keep in memory. */
    private function startSession(int $userId, Request $request): string
    {
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $now = new DateTimeImmutable('now');
        $absolute = $now->modify('+' . Config::get('session.absolute_days') . ' days');

        $this->sessions->create(
            $userId,
            hash('sha256', $token),
            $csrf,
            $request->ip,
            (string) $request->header('user-agent'),
            $this->idleUntil(),
            $absolute
        );

        setcookie(Config::get('session.cookie'), $token, [
            'expires' => $absolute->getTimestamp(),
            'path' => '/',
            'secure' => (bool) Config::get('session.secure'),
            'httponly' => true,
            'samesite' => (string) Config::get('session.samesite', 'Lax'),
        ]);
        return $csrf;
    }

    private function clearCookie(): void
    {
        setcookie(Config::get('session.cookie'), '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => (bool) Config::get('session.secure'),
            'httponly' => true,
            'samesite' => (string) Config::get('session.samesite', 'Lax'),
        ]);
    }

    private function idleUntil(): DateTimeImmutable
    {
        return (new DateTimeImmutable('now'))->modify('+' . Config::get('session.idle_minutes') . ' minutes');
    }

    /** Whitelisted user fields. Password hashes and internal columns are never returned. */
    public static function publicUser(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'full_name' => $row['full_name'],
            'email' => $row['email'],
            'mobile' => $row['mobile'],
            'date_of_birth' => $row['date_of_birth'],
            'role' => $row['role'],
            'email_verified' => $row['email_verified_at'] !== null,
            'created_at' => $row['created_at'],
        ];
    }
}
