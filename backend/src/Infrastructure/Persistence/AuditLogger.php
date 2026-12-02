<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Persistence;

use PDO;

/**
 * Writes audit_log rows (append-only: DB triggers reject UPDATE/DELETE).
 * Never pass passwords, tokens or hashes in $old / $new.
 */
final class AuditLogger
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param 'MEMBER'|'ADMIN'|'SYSTEM' $actorType
     * @param array<string,mixed>|null  $old
     * @param array<string,mixed>|null  $new
     */
    public function log(
        string $actorType,
        ?int $actorId,
        string $action,
        ?string $entityType,
        ?int $entityId,
        ?array $old = null,
        ?array $new = null,
        ?string $ip = null,
        ?string $userAgent = null,
    ): void {
        $this->pdo->prepare(
            'INSERT INTO audit_log (ActorType, ActorId, Action, EntityType, EntityId, OldValues, NewValues, IpAddress, UserAgent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $actorType, $actorId, $action, $entityType, $entityId,
            $old === null ? null : json_encode($old, JSON_THROW_ON_ERROR),
            $new === null ? null : json_encode($new, JSON_THROW_ON_ERROR),
            $ip === null ? null : substr($ip, 0, 45),
            $userAgent === null ? null : mb_substr($userAgent, 0, 255),
        ]);
    }
}
