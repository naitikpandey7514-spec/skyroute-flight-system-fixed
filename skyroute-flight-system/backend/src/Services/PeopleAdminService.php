<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use DateTimeImmutable;
use DateTimeZone;
use SkyRoute\Core\Config;
use SkyRoute\Core\Database;
use SkyRoute\Core\HttpException;
use SkyRoute\Repositories\SessionRepository;
use SkyRoute\Repositories\UserRepository;

/** User administration (admins only), crew profiles, and rosters with rest and duty checks. */
final class PeopleAdminService
{
    private AuditLogger $audit;

    public function __construct()
    {
        $this->audit = new AuditLogger();
    }

    public function users(string $q, string $role): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = '(u.email ILIKE :q1 OR u.full_name ILIKE :q2)';
            $params += [':q1' => $like, ':q2' => $like];
        }
        if ($role !== 'any') {
            $where[] = 'u.role = :role';
            $params[':role'] = $role;
        }
        $stmt = Database::connection()->prepare('
            SELECT u.id, u.full_name, u.email, u.mobile, u.role, u.is_active, u.created_at, u.last_login_at,
                   (SELECT COUNT(*) FROM bookings b WHERE b.user_id = u.id) AS bookings
            FROM users u WHERE ' . implode(' AND ', $where) . ' ORDER BY u.created_at DESC LIMIT 100
        ');
        $stmt->execute($params);
        return array_map(fn (array $r) => [
            'id' => (int) $r['id'],
            'full_name' => $r['full_name'],
            'email' => $r['email'],
            'mobile' => $r['mobile'],
            'role' => $r['role'],
            'is_active' => Database::toBool($r['is_active']),
            'created_at' => (new DateTimeImmutable($r['created_at']))->format(DATE_ATOM),
            'last_login_at' => $r['last_login_at'] ? (new DateTimeImmutable($r['last_login_at']))->format(DATE_ATOM) : null,
            'bookings' => (int) $r['bookings'],
        ], $stmt->fetchAll());
    }

    public function setActive(int $targetId, bool $active, int $adminId, string $ip): array
    {
        if ($targetId === $adminId) {
            throw new HttpException(409, 'self_action', 'You cannot change the status of your own account.');
        }
        $users = new UserRepository();
        $user = $users->findById($targetId) ?? throw new HttpException(404, 'not_found', 'User not found.');
        Database::connection()->prepare('UPDATE users SET is_active = :a, updated_at = now() WHERE id = :id')
            ->execute([':a' => $active ? 'true' : 'false', ':id' => $targetId]);
        if (!$active) {
            (new SessionRepository())->deleteForUser($targetId);
        }
        $this->audit->record($adminId, $active ? 'user.activated' : 'user.deactivated', 'user', (string) $targetId, ['email_domain' => substr(strrchr($user['email'], '@') ?: '', 1)], $ip);
        return ['id' => $targetId, 'is_active' => $active];
    }

    /**
     * Changes a role. Requires the acting admin's current password, so a stolen session alone cannot grant access.
     * The user's sessions are ended so the new role takes effect at the next login.
     */
    public function setRole(int $targetId, string $role, string $adminPassword, int $adminId, string $ip): array
    {
        if (!in_array($role, ['passenger', 'operations', 'admin'], true)) {
            HttpException::validation(['role' => 'Choose passenger, operations, or admin.']);
        }
        if ($targetId === $adminId) {
            throw new HttpException(409, 'self_role_change', 'You cannot change your own role.');
        }
        $users = new UserRepository();
        $admin = $users->findById($adminId);
        if ($admin === null || !PasswordPolicy::verify($adminPassword, $admin['password_hash'])) {
            HttpException::validation(['admin_password' => 'Enter your current password to confirm this change.']);
        }
        $target = $users->findById($targetId) ?? throw new HttpException(404, 'not_found', 'User not found.');
        Database::connection()->prepare('UPDATE users SET role = :r, updated_at = now() WHERE id = :id')
            ->execute([':r' => $role, ':id' => $targetId]);
        (new SessionRepository())->deleteForUser($targetId);
        $this->audit->record($adminId, 'user.role_changed', 'user', (string) $targetId, ['from' => $target['role'], 'to' => $role], $ip);
        return ['id' => $targetId, 'role' => $role];
    }

    public function crewList(): array
    {
        $rows = Database::connection()->query('
            SELECT c.id, c.employee_code, c.full_name, c.crew_role, c.license_expiry, c.is_active,
                   (SELECT COUNT(*) FROM crew_rosters r WHERE r.crew_member_id = c.id AND r.duty_start > now()) AS upcoming_duties
            FROM crew_members c ORDER BY c.full_name
        ')->fetchAll();
        return array_map(fn (array $r) => [
            'id' => (int) $r['id'], 'employee_code' => $r['employee_code'], 'full_name' => $r['full_name'],
            'crew_role' => $r['crew_role'], 'license_expiry' => $r['license_expiry'],
            'is_active' => Database::toBool($r['is_active']), 'upcoming_duties' => (int) $r['upcoming_duties'],
        ], $rows);
    }

    public function crewSave(?int $id, array $in, int $adminId, string $ip): array
    {
        $errors = [];
        $code = strtoupper(trim((string) ($in['employee_code'] ?? '')));
        if ($id === null && preg_match('/^[A-Z0-9-]{3,12}$/', $code) !== 1) {
            $errors['employee_code'] = 'Use 3 to 12 letters, digits, or hyphens.';
        }
        $name = trim((string) ($in['full_name'] ?? ''));
        if (mb_strlen($name) < 2) {
            $errors['full_name'] = 'Enter the crew member\'s name.';
        }
        $role = (string) ($in['crew_role'] ?? '');
        if (!in_array($role, ['pilot', 'co_pilot', 'cabin_crew', 'purser'], true)) {
            $errors['crew_role'] = 'Choose a crew role.';
        }
        $licence = trim((string) ($in['license_expiry'] ?? ''));
        if ($licence !== '' && DateTimeImmutable::createFromFormat('!Y-m-d', $licence) === false) {
            $errors['license_expiry'] = 'Use the date format YYYY-MM-DD.';
        }
        if ($errors !== []) {
            HttpException::validation($errors);
        }
        $pdo = Database::connection();
        try {
            if ($id === null) {
                $stmt = $pdo->prepare('INSERT INTO crew_members (employee_code, full_name, crew_role, license_expiry)
                                       VALUES (:c, :n, :r, :l) RETURNING id');
                $stmt->execute([':c' => $code, ':n' => $name, ':r' => $role, ':l' => $licence ?: null]);
                $id = (int) $stmt->fetchColumn();
                $action = 'crew.created';
            } else {
                $active = array_key_exists('is_active', $in) ? (bool) $in['is_active'] : true;
                $stmt = $pdo->prepare('UPDATE crew_members SET full_name = :n, crew_role = :r, license_expiry = :l, is_active = :a, updated_at = now()
                                       WHERE id = :id');
                $stmt->execute([':n' => $name, ':r' => $role, ':l' => $licence ?: null, ':a' => $active ? 'true' : 'false', ':id' => $id]);
                if ($stmt->rowCount() === 0) {
                    throw new HttpException(404, 'not_found', 'Crew member not found.');
                }
                $action = 'crew.updated';
            }
        } catch (\PDOException $e) {
            if ($e->getCode() === '23505') {
                throw new HttpException(409, 'duplicate_employee_code', 'That employee code is already in use.');
            }
            throw $e;
        }
        $this->audit->record($adminId, $action, 'crew_member', (string) $id, ['role' => $role], $ip);
        return ['id' => $id];
    }

    public function rosters(string $from, string $to): array
    {
        $stmt = Database::connection()->prepare('
            SELECT r.id, r.duty_start, r.duty_end, c.full_name, c.crew_role, c.id AS crew_id,
                   al.code || \' \' || f.flight_number AS flight, f.id AS flight_id,
                   o.iata_code || \'-\' || d.iata_code AS route
            FROM crew_rosters r
            JOIN crew_members c ON c.id = r.crew_member_id
            JOIN flights f ON f.id = r.flight_id JOIN airlines al ON al.id = f.airline_id
            JOIN airports o ON o.id = f.origin_airport_id JOIN airports d ON d.id = f.destination_airport_id
            WHERE r.duty_start >= CAST(:from AS timestamptz) AND r.duty_start < CAST(:to AS timestamptz)
            ORDER BY r.duty_start
        ');
        $stmt->execute([':from' => $from, ':to' => $to]);
        return array_map(fn (array $r) => [
            'id' => (int) $r['id'], 'crew_id' => (int) $r['crew_id'], 'crew_name' => $r['full_name'], 'crew_role' => $r['crew_role'],
            'flight' => $r['flight'], 'flight_id' => (int) $r['flight_id'], 'route' => $r['route'],
            'duty_start' => (new DateTimeImmutable($r['duty_start']))->format(DATE_ATOM),
            'duty_end' => (new DateTimeImmutable($r['duty_end']))->format(DATE_ATOM),
        ], $stmt->fetchAll());
    }

    /**
     * Assigns a crew member to a flight. Duty times come from the flight (pre-duty and post-duty allowances).
     * Refused when the assignment breaks the licence, rest, overlap, or daily duty rules. Every violation is listed.
     */
    public function assign(int $crewId, int $flightId, int $adminId, string $ip): array
    {
        $pdo = Database::connection();
        $crew = $pdo->prepare('SELECT * FROM crew_members WHERE id = :id');
        $crew->execute([':id' => $crewId]);
        $member = $crew->fetch();
        if ($member === false) {
            throw new HttpException(404, 'not_found', 'Crew member not found.');
        }
        if (!Database::toBool($member['is_active'])) {
            throw new HttpException(409, 'crew_inactive', 'This crew member is inactive.');
        }
        $fl = $pdo->prepare("
            SELECT f.departure_at, f.arrival_at, f.status, o.time_zone AS tz, al.code || ' ' || f.flight_number AS num
            FROM flights f JOIN airports o ON o.id = f.origin_airport_id JOIN airlines al ON al.id = f.airline_id
            WHERE f.id = :id
        ");
        $fl->execute([':id' => $flightId]);
        $flight = $fl->fetch();
        if ($flight === false) {
            throw new HttpException(404, 'not_found', 'Flight not found.');
        }
        if ($flight['status'] === 'cancelled') {
            throw new HttpException(409, 'flight_cancelled', 'Crew cannot be assigned to a cancelled flight.');
        }

        $cfg = Config::get('crew');
        $start = (new DateTimeImmutable($flight['departure_at']))->modify('-' . (int) $cfg['pre_duty_minutes'] . ' minutes');
        $end = (new DateTimeImmutable($flight['arrival_at']))->modify('+' . (int) $cfg['post_duty_minutes'] . ' minutes');
        $violations = [];

        if ($member['license_expiry'] !== null) {
            $localDate = (new DateTimeImmutable($flight['departure_at']))->setTimezone(new DateTimeZone($flight['tz']))->format('Y-m-d');
            if ($member['license_expiry'] < $localDate) {
                $violations[] = 'Licence expired on ' . $member['license_expiry'] . '.';
            }
        }

        $rest = (int) $cfg['min_rest_hours'];
        $near = $pdo->prepare('
            SELECT duty_start, duty_end FROM crew_rosters
            WHERE crew_member_id = :c AND duty_end > CAST(:from AS timestamptz) AND duty_start < CAST(:to AS timestamptz)
        ');
        $near->execute([
            ':c' => $crewId,
            ':from' => $start->modify("-{$rest} hours")->format(DATE_ATOM),
            ':to' => $end->modify("+{$rest} hours")->format(DATE_ATOM),
        ]);
        foreach ($near->fetchAll() as $other) {
            $os = new DateTimeImmutable($other['duty_start']);
            $oe = new DateTimeImmutable($other['duty_end']);
            if ($os < $end && $oe > $start) {
                $violations[] = 'Overlaps another duty on ' . $os->format('d M H:i') . '.';
            } else {
                $violations[] = 'Less than ' . $rest . ' hours of rest before or after the duty on ' . $os->format('d M H:i') . '.';
            }
        }

        $dayDuty = $pdo->prepare('SELECT duty_start, duty_end FROM crew_rosters
                                  WHERE crew_member_id = :c AND (duty_start AT TIME ZONE \'UTC\')::date = CAST(:d AS date)');
        $dayDuty->execute([':c' => $crewId, ':d' => $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d')]);
        $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
        foreach ($dayDuty->fetchAll() as $other) {
            $minutes += intdiv((new DateTimeImmutable($other['duty_end']))->getTimestamp() - (new DateTimeImmutable($other['duty_start']))->getTimestamp(), 60);
        }
        if ($minutes > (int) $cfg['max_duty_hours'] * 60) {
            $violations[] = 'Total duty on this day would be ' . round($minutes / 60, 1) . ' hours; the limit is ' . $cfg['max_duty_hours'] . '.';
        }

        if ($violations !== []) {
            throw new HttpException(409, 'roster_violation', 'This assignment breaks crew rules.', ['violations' => $violations]);
        }

        try {
            $ins = $pdo->prepare('INSERT INTO crew_rosters (crew_member_id, flight_id, duty_start, duty_end, created_by)
                                  VALUES (:c, :f, :s, :e, :u) RETURNING id');
            $ins->execute([':c' => $crewId, ':f' => $flightId, ':s' => $start->format(DATE_ATOM), ':e' => $end->format(DATE_ATOM), ':u' => $adminId]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23505') {
                throw new HttpException(409, 'already_rostered', 'This crew member is already rostered on this flight.');
            }
            throw $e;
        }
        $id = (int) $ins->fetchColumn();
        $this->audit->record($adminId, 'roster.assigned', 'crew_roster', (string) $id, ['crew_id' => $crewId, 'flight_id' => $flightId], $ip);
        return ['id' => $id];
    }

    public function unassign(int $rosterId, int $adminId, string $ip): array
    {
        $stmt = Database::connection()->prepare('DELETE FROM crew_rosters WHERE id = :id');
        $stmt->execute([':id' => $rosterId]);
        if ($stmt->rowCount() === 0) {
            throw new HttpException(404, 'not_found', 'Roster entry not found.');
        }
        $this->audit->record($adminId, 'roster.removed', 'crew_roster', (string) $rosterId, [], $ip);
        return ['removed' => true];
    }
}
