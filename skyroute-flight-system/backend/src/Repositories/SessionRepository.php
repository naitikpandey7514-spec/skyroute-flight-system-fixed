<?php
declare(strict_types=1);

namespace SkyRoute\Repositories;

use DateTimeImmutable;
use PDO;
use SkyRoute\Core\Database;

final class SessionRepository
{
    public function create(int $userId, string $tokenHash, string $csrfToken, string $ip, string $userAgent,
                           DateTimeImmutable $idleUntil, DateTimeImmutable $absoluteUntil): void
    {
        $stmt = Database::connection()->prepare('
            INSERT INTO user_sessions (user_id, token_hash, csrf_token, ip_address, user_agent,
                                       idle_expires_at, absolute_expires_at)
            VALUES (:user_id, :token_hash, :csrf, :ip, :ua, :idle, :absolute)
        ');
        $stmt->execute([
            ':user_id' => $userId,
            ':token_hash' => $tokenHash,
            ':csrf' => $csrfToken,
            ':ip' => $ip,
            ':ua' => mb_substr($userAgent, 0, 255),
            ':idle' => $idleUntil->format('Y-m-d H:i:sP'),
            ':absolute' => $absoluteUntil->format('Y-m-d H:i:sP'),
        ]);
    }

    /** Returns the session and its user when the session is still valid. Password hashes are never selected. */
    public function findActive(string $tokenHash): ?array
    {
        $stmt = Database::connection()->prepare('
            SELECT s.id AS session_id, s.csrf_token, s.last_seen_at,
                   u.id, u.full_name, u.email, u.mobile, u.date_of_birth, u.role,
                   u.is_active, u.email_verified_at, u.created_at
            FROM user_sessions s
            JOIN users u ON u.id = s.user_id
            WHERE s.token_hash = :hash
              AND s.idle_expires_at > now()
              AND s.absolute_expires_at > now()
        ');
        $stmt->execute([':hash' => $tokenHash]);
        return $stmt->fetch() ?: null;
    }

    public function touch(int $sessionId, DateTimeImmutable $idleUntil): void
    {
        $stmt = Database::connection()->prepare('
            UPDATE user_sessions SET last_seen_at = now(), idle_expires_at = :idle WHERE id = :id
        ');
        $stmt->execute([':idle' => $idleUntil->format('Y-m-d H:i:sP'), ':id' => $sessionId]);
    }

    public function deleteByHash(string $tokenHash): void
    {
        $stmt = Database::connection()->prepare('DELETE FROM user_sessions WHERE token_hash = :hash');
        $stmt->execute([':hash' => $tokenHash]);
    }

    /** Signs a user out everywhere, optionally keeping one session (the current one). */
    public function deleteForUser(int $userId, ?int $exceptSessionId = null): void
    {
        $sql = 'DELETE FROM user_sessions WHERE user_id = :user';
        if ($exceptSessionId !== null) {
            $sql .= ' AND id <> :except';
        }
        $stmt = Database::connection()->prepare($sql);
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        if ($exceptSessionId !== null) {
            $stmt->bindValue(':except', $exceptSessionId, PDO::PARAM_INT);
        }
        $stmt->execute();
    }

    public function deleteExpired(): void
    {
        Database::connection()->exec('DELETE FROM user_sessions WHERE absolute_expires_at < now()');
    }
}
