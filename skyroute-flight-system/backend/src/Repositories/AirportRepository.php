<?php
declare(strict_types=1);

namespace SkyRoute\Repositories;

use PDO;
use SkyRoute\Core\Database;

final class AirportRepository
{
    private const SELECT_COLUMNS = 'id, iata_code, icao_code, name, city, state, country,
        latitude, longitude, time_zone';

    /** Search active airports by name, city, IATA code, state, or country. Uses prepared statements only. */
    public function search(string $term, int $limit = 50): array
    {
        $sql = 'SELECT ' . self::SELECT_COLUMNS . ' FROM airports WHERE is_active = TRUE';
        $bindings = [];

        if ($term !== '') {
            // Escape LIKE wildcards so user input is matched literally.
            $like = '%' . addcslashes($term, '%_\\') . '%';
            $sql .= ' AND (name ILIKE :t1 OR city ILIKE :t2 OR iata_code ILIKE :t3 OR state ILIKE :t4 OR country ILIKE :t5)';
            $bindings = [':t1' => $like, ':t2' => $like, ':t3' => $like, ':t4' => $like, ':t5' => $like];
        }

        $sql .= ' ORDER BY city, iata_code LIMIT :lim';
        $stmt = Database::connection()->prepare($sql);
        foreach ($bindings as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map([$this, 'hydrate'], $stmt->fetchAll());
    }

    public function findById(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SELECT_COLUMNS . ' FROM airports WHERE id = :id AND is_active = TRUE'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();
        return $row ? $this->hydrate($row) : null;
    }

    /** Convert PostgreSQL string output into typed PHP values for JSON. */
    private function hydrate(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'iata_code' => $row['iata_code'],
            'icao_code' => $row['icao_code'],
            'name' => $row['name'],
            'city' => $row['city'],
            'state' => $row['state'],
            'country' => $row['country'],
            'latitude' => (float) $row['latitude'],
            'longitude' => (float) $row['longitude'],
            'time_zone' => $row['time_zone'],
        ];
    }

    public function existsActive(string $iata): bool
    {
        $stmt = Database::connection()->prepare('SELECT 1 FROM airports WHERE iata_code = :code AND is_active = TRUE');
        $stmt->execute([':code' => $iata]);
        return $stmt->fetchColumn() !== false;
    }
}
