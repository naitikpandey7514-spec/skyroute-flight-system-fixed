<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;

/**
 * Destination catalogue, trip planner, and saved plans.
 * Budgets are illustrative per-person, per-day estimates in INR. Hotels, transfers, tickets, and insurance are not booked here.
 */
final class DestinationService
{
    public const INTERESTS = ['beaches', 'heritage', 'nature', 'food', 'shopping', 'adventure', 'spiritual', 'city'];
    private const BUDGET_FACTOR = ['budget' => 0.8, 'mid' => 1.0, 'premium' => 1.6];
    private const MAX_PLAN_DAYS = 14;
    private const SLOTS = ['morning', 'afternoon'];

    private AuditLogger $audit;

    public function __construct()
    {
        $this->audit = new AuditLogger();
    }

    public function list(string $q, string $tag): array
    {
        $where = ['d.is_published'];
        $params = [];
        if ($q !== '') {
            $where[] = '(d.name ILIKE :q1 OR d.country ILIKE :q2 OR d.region ILIKE :q3)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += [':q1' => $like, ':q2' => $like, ':q3' => $like];
        }
        if ($tag !== '') {
            $where[] = ':tag = ANY (d.tags)';
            $params[':tag'] = $tag;
        }
        $stmt = Database::connection()->prepare($this->baseSql() . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY d.name');
        $stmt->execute($params);
        return array_map(fn (array $r) => $this->summary($r), $stmt->fetchAll());
    }

    public function show(string $slug): array
    {
        $stmt = Database::connection()->prepare($this->baseSql() . ' WHERE d.slug = :s AND d.is_published');
        $stmt->execute([':s' => $slug]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'not_found', 'Destination not found.');
        }
        $att = Database::connection()->prepare('SELECT name, description, tags, typical_minutes FROM destination_attractions
                                                WHERE destination_id = :d ORDER BY sort_order, name');
        $att->execute([':d' => $row['id']]);
        return array_merge($this->summary($row), [
            'attractions' => array_map(fn (array $a) => [
                'name' => $a['name'], 'description' => $a['description'],
                'tags' => self::pgArray($a['tags']), 'typical_minutes' => (int) $a['typical_minutes'],
            ], $att->fetchAll()),
            'estimate_note' => 'Budget ranges are illustrative estimates for planning. They are not prices.',
        ]);
    }

    /** Builds an itinerary and estimate without saving. Used by the planner preview. */
    public function preview(array $in): array
    {
        $plan = $this->validatePlan($in);
        $dest = $this->destinationRow($plan['slug']);
        $attractions = Database::connection()->prepare('SELECT name, description, tags, typical_minutes FROM destination_attractions
                                                        WHERE destination_id = :d ORDER BY sort_order, name');
        $attractions->execute([':d' => $dest['id']]);
        $list = $attractions->fetchAll();

        $ranked = [];
        foreach ($list as $i => $a) {
            $tags = self::pgArray($a['tags']);
            $score = count(array_intersect($tags, $plan['interests']));
            $ranked[] = ['score' => $score, 'order' => $i, 'a' => $a];
        }
        usort($ranked, fn (array $x, array $y) => [$y['score'], $x['order']] <=> [$x['score'], $y['order']]);
        $queue = array_map(fn (array $r) => $r['a'], $ranked);

        $days = [];
        $start = new DateTimeImmutable($plan['start_date']);
        for ($d = 0; $d < $plan['days']; $d++) {
            $items = [];
            foreach (self::SLOTS as $slot) {
                $a = array_shift($queue);
                $items[] = $a === null
                    ? ['slot' => $slot, 'name' => 'Free time', 'description' => 'Rest, local food, or a spontaneous walk.', 'minutes' => null]
                    : ['slot' => $slot, 'name' => $a['name'], 'description' => $a['description'], 'minutes' => (int) $a['typical_minutes']];
            }
            $items[] = ['slot' => 'evening', 'name' => 'Dinner and rest', 'description' => 'Local restaurants, at your own pace.', 'minutes' => null];
            $days[] = ['day' => $d + 1, 'date' => $start->modify("+{$d} days")->format('Y-m-d'), 'items' => $items];
        }

        $factor = self::BUDGET_FACTOR[$plan['budget']];
        $perMin = round((float) $dest['budget_min'] * $factor, 2);
        $perMax = round((float) $dest['budget_max'] * $factor, 2);

        return [
            'destination' => ['slug' => $dest['slug'], 'name' => $dest['name'], 'region' => $dest['region']],
            'start_date' => $plan['start_date'],
            'end_date' => $plan['end_date'],
            'days' => $plan['days'],
            'travellers' => $plan['travellers'],
            'budget_band' => $plan['budget'],
            'interests' => $plan['interests'],
            'itinerary' => $days,
            'estimate' => [
                'currency' => 'INR',
                'per_person_per_day' => ['min' => $perMin, 'max' => $perMax],
                'total' => [
                    'min' => round($perMin * $plan['days'] * $plan['travellers'], 2),
                    'max' => round($perMax * $plan['days'] * $plan['travellers'], 2),
                ],
                'basis' => 'Illustrative estimate of daily spending. Excludes flights, hotels, transfers, tickets, and insurance.',
            ],
            'not_bookable' => 'Hotels, transfers, attraction tickets, and insurance are not booked through SkyRoute in this build.',
            'demo' => true,
        ];
    }

    public function savePlan(int $userId, array $in, string $ip): array
    {
        $preview = $this->preview($in);
        $title = trim((string) ($in['title'] ?? '')) ?: 'Trip to ' . $preview['destination']['name'];
        if (mb_strlen($title) > 120) {
            HttpException::validation(['title' => 'Keep the title to 120 characters.']);
        }
        $dest = $this->destinationRow($preview['destination']['slug']);
        $stmt = Database::connection()->prepare('
            INSERT INTO saved_trip_plans (user_id, destination_id, title, start_date, end_date, travellers, budget_band,
                                          interests, itinerary, estimate)
            VALUES (:u, :d, :t, :s, :e, :tr, :b, :i, CAST(:it AS JSONB), CAST(:es AS JSONB))
            RETURNING id
        ');
        $stmt->execute([
            ':u' => $userId, ':d' => $dest['id'], ':t' => $title, ':s' => $preview['start_date'], ':e' => $preview['end_date'],
            ':tr' => $preview['travellers'], ':b' => $preview['budget_band'],
            ':i' => '{' . implode(',', $preview['interests']) . '}',
            ':it' => json_encode($preview['itinerary'], JSON_THROW_ON_ERROR),
            ':es' => json_encode($preview['estimate'], JSON_THROW_ON_ERROR),
        ]);
        $id = (int) $stmt->fetchColumn();
        $this->audit->record($userId, 'trip_plan.saved', 'trip_plan', (string) $id, ['destination' => $preview['destination']['slug']], $ip);
        return array_merge($preview, ['id' => $id, 'title' => $title]);
    }

    public function plans(int $userId): array
    {
        $stmt = Database::connection()->prepare('
            SELECT p.id, p.title, p.start_date, p.end_date, p.travellers, p.budget_band, p.created_at,
                   d.slug, d.name AS destination
            FROM saved_trip_plans p JOIN travel_destinations d ON d.id = p.destination_id
            WHERE p.user_id = :u ORDER BY p.created_at DESC LIMIT 50
        ');
        $stmt->execute([':u' => $userId]);
        return array_map(fn (array $r) => [
            'id' => (int) $r['id'], 'title' => $r['title'], 'destination' => $r['destination'], 'slug' => $r['slug'],
            'start_date' => $r['start_date'], 'end_date' => $r['end_date'], 'travellers' => (int) $r['travellers'],
            'budget_band' => $r['budget_band'], 'created_at' => (new DateTimeImmutable($r['created_at']))->format(DATE_ATOM),
        ], $stmt->fetchAll());
    }

    public function planDetail(int $userId, int $id): array
    {
        $stmt = Database::connection()->prepare('
            SELECT p.*, d.slug, d.name AS destination, d.region FROM saved_trip_plans p
            JOIN travel_destinations d ON d.id = p.destination_id WHERE p.id = :id AND p.user_id = :u
        ');
        $stmt->execute([':id' => $id, ':u' => $userId]);
        $r = $stmt->fetch();
        if ($r === false) {
            throw new HttpException(404, 'not_found', 'Saved plan not found.');
        }
        return [
            'id' => (int) $r['id'], 'title' => $r['title'],
            'destination' => ['slug' => $r['slug'], 'name' => $r['destination'], 'region' => $r['region']],
            'start_date' => $r['start_date'], 'end_date' => $r['end_date'], 'travellers' => (int) $r['travellers'],
            'budget_band' => $r['budget_band'], 'interests' => self::pgArray($r['interests']),
            'itinerary' => json_decode($r['itinerary'], true), 'estimate' => json_decode($r['estimate'], true),
            'not_bookable' => 'Hotels, transfers, attraction tickets, and insurance are not booked through SkyRoute in this build.',
            'demo' => true,
        ];
    }

    public function deletePlan(int $userId, int $id, string $ip): array
    {
        $stmt = Database::connection()->prepare('DELETE FROM saved_trip_plans WHERE id = :id AND user_id = :u');
        $stmt->execute([':id' => $id, ':u' => $userId]);
        if ($stmt->rowCount() === 0) {
            throw new HttpException(404, 'not_found', 'Saved plan not found.');
        }
        $this->audit->record($userId, 'trip_plan.deleted', 'trip_plan', (string) $id, [], $ip);
        return ['deleted' => true];
    }

    /** Admin: creates or updates a destination. Attraction editing is not included in this phase. */
    public function adminSave(?int $id, array $in, int $adminId, string $ip): array
    {
        $errors = [];
        $name = trim((string) ($in['name'] ?? ''));
        $country = trim((string) ($in['country'] ?? ''));
        $region = trim((string) ($in['region'] ?? ''));
        $description = trim((string) ($in['description'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['name'] = 'Name must be 2 to 100 characters.';
        }
        if (mb_strlen($country) < 2 || mb_strlen($region) < 2) {
            $errors['country'] = 'Country and region are required.';
        }
        if (mb_strlen($description) < 20 || mb_strlen($description) > 1000) {
            $errors['description'] = 'Description must be 20 to 1000 characters.';
        }
        $minDays = (int) ($in['min_days'] ?? 2);
        $maxDays = (int) ($in['max_days'] ?? 5);
        if ($minDays < 1 || $maxDays < $minDays || $maxDays > 30) {
            $errors['max_days'] = 'Days must be 1 to 30, with the maximum at least the minimum.';
        }
        $bMin = $in['budget_per_day_min'] ?? null;
        $bMax = $in['budget_per_day_max'] ?? null;
        if (!is_numeric($bMin) || !is_numeric($bMax) || (float) $bMin < 0 || (float) $bMax < (float) $bMin) {
            $errors['budget_per_day_max'] = 'Enter a budget range with the maximum at least the minimum.';
        }
        $tags = array_values(array_intersect((array) ($in['tags'] ?? []), self::INTERESTS));
        if ($errors !== []) {
            HttpException::validation($errors);
        }

        $nearby = strtoupper(trim((string) ($in['nearby_airport'] ?? '')));
        $airportId = null;
        if ($nearby !== '') {
            $a = Database::connection()->prepare('SELECT id FROM airports WHERE iata_code = :c AND is_active');
            $a->execute([':c' => $nearby]);
            $airportId = $a->fetchColumn() ?: HttpException::validation(['nearby_airport' => 'Unknown airport code.']);
        }
        $published = array_key_exists('is_published', $in) ? (bool) $in['is_published'] : true;
        $params = [
            ':name' => $name, ':country' => $country, ':region' => $region, ':desc' => $description,
            ':best' => trim((string) ($in['best_time'] ?? '')) ?: null, ':min' => $minDays, ':max' => $maxDays,
            ':bmin' => round((float) $bMin, 2), ':bmax' => round((float) $bMax, 2), ':ap' => $airportId,
            ':tags' => '{' . implode(',', $tags) . '}', ':pub' => $published ? 'true' : 'false',
        ];

        $pdo = Database::connection();
        if ($id === null) {
            $slug = $this->slugify($name);
            try {
                $stmt = $pdo->prepare('
                    INSERT INTO travel_destinations (slug, name, country, region, description, best_time, min_days, max_days,
                        budget_per_day_min, budget_per_day_max, nearby_airport_id, tags, is_published)
                    VALUES (:slug, :name, :country, :region, :desc, :best, :min, :max, :bmin, :bmax, :ap, :tags, :pub)
                    RETURNING id
                ');
                $stmt->execute($params + [':slug' => $slug]);
            } catch (\PDOException $e) {
                if ($e->getCode() === '23505') {
                    throw new HttpException(409, 'duplicate_destination', 'A destination with this name already exists.');
                }
                throw $e;
            }
            $id = (int) $stmt->fetchColumn();
            $action = 'destination.created';
        } else {
            $stmt = $pdo->prepare('
                UPDATE travel_destinations SET name = :name, country = :country, region = :region, description = :desc,
                       best_time = :best, min_days = :min, max_days = :max, budget_per_day_min = :bmin,
                       budget_per_day_max = :bmax, nearby_airport_id = :ap, tags = :tags, is_published = :pub, updated_at = now()
                WHERE id = :id
            ');
            $stmt->execute($params + [':id' => $id]);
            if ($stmt->rowCount() === 0) {
                throw new HttpException(404, 'not_found', 'Destination not found.');
            }
            $action = 'destination.updated';
        }
        $this->audit->record($adminId, $action, 'destination', (string) $id, ['published' => $published], $ip);
        return ['id' => $id];
    }

    private function validatePlan(array $in): array
    {
        $errors = [];
        $slug = strtolower(trim((string) ($in['destination'] ?? '')));
        $dest = $slug === '' ? null : $this->destinationRowOrNull($slug);
        if ($dest === null) {
            $errors['destination'] = 'Choose a destination.';
        }
        $start = (string) ($in['start_date'] ?? '');
        $end = (string) ($in['end_date'] ?? '');
        $s = DateTimeImmutable::createFromFormat('!Y-m-d', $start);
        $e = DateTimeImmutable::createFromFormat('!Y-m-d', $end);
        $days = 0;
        if ($s === false || $s->format('Y-m-d') !== $start) {
            $errors['start_date'] = 'Enter a valid start date.';
        } elseif ($s < new DateTimeImmutable('today')) {
            $errors['start_date'] = 'The start date cannot be in the past.';
        }
        if ($e === false || $e->format('Y-m-d') !== $end) {
            $errors['end_date'] = 'Enter a valid end date.';
        } elseif ($s !== false && $e < $s) {
            $errors['end_date'] = 'The end date must be on or after the start date.';
        } elseif ($s !== false) {
            $days = (int) $s->diff($e)->days + 1;
            if ($days > self::MAX_PLAN_DAYS) {
                $errors['end_date'] = 'Plans cover up to ' . self::MAX_PLAN_DAYS . ' days.';
            }
        }
        $travellers = (string) ($in['travellers'] ?? '1');
        if (!ctype_digit($travellers) || (int) $travellers < 1 || (int) $travellers > 9) {
            $errors['travellers'] = 'Between 1 and 9 travellers.';
        }
        $budget = (string) ($in['budget_band'] ?? 'mid');
        if (!isset(self::BUDGET_FACTOR[$budget])) {
            $errors['budget_band'] = 'Choose budget, mid, or premium.';
        }
        $interests = array_values(array_unique(array_map('strval', (array) ($in['interests'] ?? []))));
        if (count($interests) > 6 || array_diff($interests, self::INTERESTS) !== []) {
            $errors['interests'] = 'Choose up to six interests from the list.';
        }
        if ($errors !== []) {
            HttpException::validation($errors);
        }
        return [
            'slug' => $dest['slug'], 'start_date' => $start, 'end_date' => $end, 'days' => $days,
            'travellers' => (int) $travellers, 'budget' => $budget, 'interests' => $interests,
        ];
    }

    private function destinationRow(string $slug): array
    {
        $row = $this->destinationRowOrNull($slug);
        if ($row === null) {
            throw new HttpException(404, 'not_found', 'Destination not found.');
        }
        return $row;
    }

    private function destinationRowOrNull(string $slug): ?array
    {
        $stmt = Database::connection()->prepare('SELECT id, slug, name, region, budget_per_day_min AS budget_min, budget_per_day_max AS budget_max
                                                 FROM travel_destinations WHERE slug = :s AND is_published');
        $stmt->execute([':s' => $slug]);
        return $stmt->fetch() ?: null;
    }

    private function summary(array $r): array
    {
        return [
            'slug' => $r['slug'],
            'name' => $r['name'],
            'country' => $r['country'],
            'region' => $r['region'],
            'description' => $r['description'],
            'best_time' => $r['best_time'],
            'min_days' => (int) $r['min_days'],
            'max_days' => (int) $r['max_days'],
            'budget_per_day' => ['min' => (float) $r['budget_min'], 'max' => (float) $r['budget_max'], 'basis' => 'estimate'],
            'nearby_airport' => $r['airport_iata'] ? ['iata_code' => $r['airport_iata'], 'name' => $r['airport_name'], 'city' => $r['airport_city']] : null,
            'tags' => self::pgArray($r['tags']),
            'attraction_count' => (int) $r['attraction_count'],
        ];
    }

    private function baseSql(): string
    {
        return "SELECT d.id, d.slug, d.name, d.country, d.region, d.description, d.best_time, d.min_days, d.max_days,
                       d.budget_per_day_min AS budget_min, d.budget_per_day_max AS budget_max, d.tags,
                       a.iata_code AS airport_iata, a.name AS airport_name, a.city AS airport_city,
                       (SELECT COUNT(*) FROM destination_attractions x WHERE x.destination_id = d.id) AS attraction_count
                FROM travel_destinations d
                LEFT JOIN airports a ON a.id = d.nearby_airport_id";
    }

    private function slugify(string $name): string
    {
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name) ?? '');
        $slug = trim(substr($slug, 0, 50), '-');
        return $slug !== '' ? $slug : 'destination-' . bin2hex(random_bytes(3));
    }

    /** Parses a PostgreSQL text array such as {beaches,food}. Tags never contain commas. */
    public static function pgArray(?string $value): array
    {
        if ($value === null || $value === '' || $value === '{}') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', trim($value, '{}')))));
    }
}
