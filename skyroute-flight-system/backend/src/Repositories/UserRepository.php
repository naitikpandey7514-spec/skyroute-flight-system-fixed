<?php
declare(strict_types=1);

namespace SkyRoute\Repositories;

use PDO;
use SkyRoute\Core\Database;

final class UserRepository
{
    public function findByEmail(string $email): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE LOWER(email) = LOWER(:email)');
        $stmt->execute([':email' => $email]);
        return $stmt->fetch() ?: null;
    }

    public function findById(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetch() ?: null;
    }

    /** Creates a user and their profile in one transaction. Role is always set by the server. */
    public function create(array $user, array $profile, string $role = 'passenger'): int
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('
                INSERT INTO users (full_name, email, mobile, date_of_birth, password_hash, role, terms_accepted_at)
                VALUES (:full_name, :email, :mobile, :dob, :hash, :role, now())
                RETURNING id
            ');
            $stmt->execute([
                ':full_name' => $user['full_name'],
                ':email' => $user['email'],
                ':mobile' => $user['mobile'],
                ':dob' => $user['date_of_birth'],
                ':hash' => $user['password_hash'],
                ':role' => $role,
            ]);
            $id = (int) $stmt->fetchColumn();

            $profileStmt = $pdo->prepare('
                INSERT INTO user_profiles (user_id, address_line, nationality)
                VALUES (:id, :address, :nationality)
            ');
            $profileStmt->execute([
                ':id' => $id,
                ':address' => $profile['address_line'] ?? null,
                ':nationality' => $profile['nationality'] ?? null,
            ]);

            $pdo->commit();
            return $id;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public function updateContact(int $id, string $fullName, ?string $mobile): void
    {
        $stmt = Database::connection()->prepare('
            UPDATE users SET full_name = :name, mobile = :mobile, updated_at = now() WHERE id = :id
        ');
        $stmt->execute([':name' => $fullName, ':mobile' => $mobile, ':id' => $id]);
    }

    public function updatePasswordHash(int $id, string $hash): void
    {
        $stmt = Database::connection()->prepare('
            UPDATE users SET password_hash = :hash, password_changed_at = now(), updated_at = now() WHERE id = :id
        ');
        $stmt->execute([':hash' => $hash, ':id' => $id]);
    }

    public function recordLogin(int $id): void
    {
        $stmt = Database::connection()->prepare('UPDATE users SET last_login_at = now() WHERE id = :id');
        $stmt->execute([':id' => $id]);
    }

    public function getProfile(int $userId): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM user_profiles WHERE user_id = :id');
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch() ?: [];
        return [
            'address_line' => $row['address_line'] ?? null,
            'city' => $row['city'] ?? null,
            'state' => $row['state'] ?? null,
            'postal_code' => $row['postal_code'] ?? null,
            'country' => $row['country'] ?? 'India',
            'nationality' => $row['nationality'] ?? null,
            'preferred_cabin' => $row['preferred_cabin'] ?? 'economy',
            'preferred_seat' => $row['preferred_seat'] ?? 'any',
            'newsletter_opt_in' => Database::toBool($row['newsletter_opt_in'] ?? false),
        ];
    }

    public function saveProfile(int $userId, array $p): void
    {
        $stmt = Database::connection()->prepare('
            INSERT INTO user_profiles (user_id, address_line, city, state, postal_code, country, nationality,
                                       preferred_cabin, preferred_seat, newsletter_opt_in, updated_at)
            VALUES (:user_id, :address_line, :city, :state, :postal_code, :country, :nationality,
                    :preferred_cabin, :preferred_seat, :newsletter, now())
            ON CONFLICT (user_id) DO UPDATE SET
                address_line = EXCLUDED.address_line, city = EXCLUDED.city, state = EXCLUDED.state,
                postal_code = EXCLUDED.postal_code, country = EXCLUDED.country,
                nationality = EXCLUDED.nationality, preferred_cabin = EXCLUDED.preferred_cabin,
                preferred_seat = EXCLUDED.preferred_seat, newsletter_opt_in = EXCLUDED.newsletter_opt_in,
                updated_at = now()
        ');
        $stmt->execute([
            ':user_id' => $userId,
            ':address_line' => $p['address_line'],
            ':city' => $p['city'],
            ':state' => $p['state'],
            ':postal_code' => $p['postal_code'],
            ':country' => $p['country'],
            ':nationality' => $p['nationality'],
            ':preferred_cabin' => $p['preferred_cabin'],
            ':preferred_seat' => $p['preferred_seat'],
            ':newsletter' => $p['newsletter_opt_in'] ? 'true' : 'false',
        ]);
    }
}
