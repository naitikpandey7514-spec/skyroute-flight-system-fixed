<?php
declare(strict_types=1);

namespace SkyRoute\Repositories;

use PDO;
use SkyRoute\Core\Database;

final class SavedPassengerRepository
{
    public function listForUser(int $userId): array
    {
        $stmt = Database::connection()->prepare('
            SELECT id, full_name, date_of_birth, gender, nationality, relation_type, created_at
            FROM saved_passengers WHERE user_id = :user ORDER BY created_at, id
        ');
        $stmt->execute([':user' => $userId]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll());
    }

    public function countForUser(int $userId): int
    {
        $stmt = Database::connection()->prepare('SELECT COUNT(*) FROM saved_passengers WHERE user_id = :user');
        $stmt->execute([':user' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    public function create(int $userId, array $p): array
    {
        $stmt = Database::connection()->prepare('
            INSERT INTO saved_passengers (user_id, full_name, date_of_birth, gender, nationality, relation_type)
            VALUES (:user, :name, :dob, :gender, :nationality, :relation)
            RETURNING id, full_name, date_of_birth, gender, nationality, relation_type, created_at
        ');
        $stmt->execute([
            ':user' => $userId,
            ':name' => $p['full_name'],
            ':dob' => $p['date_of_birth'],
            ':gender' => $p['gender'],
            ':nationality' => $p['nationality'],
            ':relation' => $p['relation_type'],
        ]);
        return $this->hydrate($stmt->fetch());
    }

    /** Deletes only when the passenger belongs to the user. Returns true when a row was removed. */
    public function delete(int $userId, int $passengerId): bool
    {
        $stmt = Database::connection()->prepare('DELETE FROM saved_passengers WHERE id = :id AND user_id = :user');
        $stmt->bindValue(':id', $passengerId, PDO::PARAM_INT);
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() === 1;
    }

    private function hydrate(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'full_name' => $row['full_name'],
            'date_of_birth' => $row['date_of_birth'],
            'gender' => $row['gender'],
            'nationality' => $row['nationality'],
            'relation_type' => $row['relation_type'],
            'created_at' => $row['created_at'],
        ];
    }
}
