<?php
declare(strict_types=1);

namespace SkyRoute\Services;

use PDO;
use SkyRoute\Core\Database;

/** Records security and administrative events. Metadata must never contain passwords or tokens. */
final class AuditLogger
{
    public function record(?int $actorId, string $action, string $entityType, ?string $entityId = null,
                           array $metadata = [], ?string $ip = null): void
    {
        $stmt = Database::connection()->prepare('
            INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, metadata, ip_address)
            VALUES (:actor, :action, :entity_type, :entity_id, CAST(:metadata AS JSONB), :ip)
        ');
        $stmt->bindValue(':actor', $actorId, $actorId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':action', $action);
        $stmt->bindValue(':entity_type', $entityType);
        $stmt->bindValue(':entity_id', $entityId);
        $stmt->bindValue(':metadata', json_encode($metadata, JSON_THROW_ON_ERROR));
        $stmt->bindValue(':ip', $ip);
        $stmt->execute();
    }
}
