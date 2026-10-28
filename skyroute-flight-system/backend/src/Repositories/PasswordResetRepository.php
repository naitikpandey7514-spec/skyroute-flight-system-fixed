<?php
declare(strict_types=1);

namespace SkyRoute\Repositories;

use DateTimeImmutable;
use SkyRoute\Core\Database;

final class PasswordResetRepository
{
    /** Invalidates every unused token for a user so only the newest link works. */
    public function invalidateForUser(int $userId): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE password_reset_tokens SET used_at = now() WHERE user_id = :user AND used_at IS NULL'
        );
        $stmt->execute([':user' => $userId]);
    }

    public function create(int $userId, string $tokenHash, DateTimeImmutable $expiresAt): void
    {
        $stmt = Database::connection()->prepare('
            INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (:user, :hash, :expires)
        ');
        $stmt->execute([
            ':user' => $userId,
            ':hash' => $tokenHash,
            ':expires' => $expiresAt->format('Y-m-d H:i:sP'),
        ]);
    }

    /** Atomically consumes a valid token. Returns the user id, or null when the token is unknown, used, or expired. */
    public function consume(string $tokenHash): ?int
    {
        $stmt = Database::connection()->prepare('
            UPDATE password_reset_tokens SET used_at = now()
            WHERE token_hash = :hash AND used_at IS NULL AND expires_at > now()
            RETURNING user_id
        ');
        $stmt->execute([':hash' => $tokenHash]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }
}
