<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use SkyRoute\Core\Database;

/** Fixed-window limiter backed by PostgreSQL, so limits hold across PHP processes. */
final class RateLimiter
{
    /** Records one attempt and returns true when the attempt is within the limit. */
    public function allow(string $bucketKey, int $maxHits, int $windowSeconds): bool
    {
        $stmt = Database::connection()->prepare('
            INSERT INTO rate_limits (bucket_key, hits, window_start) VALUES (:k, 1, now())
            ON CONFLICT (bucket_key) DO UPDATE SET
                hits = CASE WHEN rate_limits.window_start < now() - make_interval(secs => :w1)
                            THEN 1 ELSE rate_limits.hits + 1 END,
                window_start = CASE WHEN rate_limits.window_start < now() - make_interval(secs => :w2)
                            THEN now() ELSE rate_limits.window_start END
            RETURNING hits
        ');
        $stmt->bindValue(':k', $bucketKey);
        $stmt->bindValue(':w1', (string) $windowSeconds);
        $stmt->bindValue(':w2', (string) $windowSeconds);
        $stmt->execute();
        return (int) $stmt->fetchColumn() <= $maxHits;
    }
}
