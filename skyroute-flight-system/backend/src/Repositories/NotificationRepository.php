<?php
declare(strict_types=1);

namespace SkyRoute\Repositories;

use PDO;
use SkyRoute\Core\Database;

final class NotificationRepository
{
    public function insert(int $userId, string $type, string $title, string $body, ?int $bookingId): void
    {
        $stmt = Database::connection()->prepare('
            INSERT INTO notifications (user_id, type, title, body, booking_id) VALUES (:u, :t, :title, :body, :b)
        ');
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':t', $type);
        $stmt->bindValue(':title', $title);
        $stmt->bindValue(':body', $body);
        $stmt->bindValue(':b', $bookingId, $bookingId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->execute();
    }

    public function listForUser(int $userId, int $limit = 50): array
    {
        $stmt = Database::connection()->prepare('
            SELECT id, type, title, body, booking_id, read_at, created_at
            FROM notifications WHERE user_id = :u ORDER BY created_at DESC, id DESC LIMIT :lim
        ');
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function markRead(int $userId, int $id): bool
    {
        $stmt = Database::connection()->prepare('
            UPDATE notifications SET read_at = COALESCE(read_at, now()) WHERE id = :id AND user_id = :u
        ');
        $stmt->execute([':id' => $id, ':u' => $userId]);
        return $stmt->rowCount() === 1;
    }
}
