<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Persistence;

use PDO;

/**
 * Emergency "sign everyone out" (RUNBOOK.md → Rotate JWT secret, step 5; incident response).
 * Revokes every active member and/or staff session — their refresh tokens stop working at once and access tokens are
 * refused (AuthenticateMiddleware / AdminAuthenticateMiddleware check the session). Audited as ALL_SESSIONS_REVOKED.
 */
final class SessionRevoker
{
    public function __construct(private readonly PDO $pdo, private readonly AuditLogger $audit)
    {
    }

    /**
     * @param 'members'|'staff'|'all' $scope
     * @return array{members:int,staff:int}
     */
    public function revokeAll(string $scope, string $reason, string $now): array
    {
        if (!in_array($scope, ['members', 'staff', 'all'], true)) {
            throw new \InvalidArgumentException('scope must be members, staff or all');
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw new \InvalidArgumentException('a reason (≥ 5 characters) is required');
        }
        $this->pdo->beginTransaction();
        try {
            $members = $staff = 0;
            if ($scope !== 'staff') {
                $st = $this->pdo->prepare("UPDATE auth_session SET RevokedAt = ?, RevokedReason = 'ADMIN' WHERE RevokedAt IS NULL");
                $st->execute([$now]);
                $members = $st->rowCount();
            }
            if ($scope !== 'members') {
                $st = $this->pdo->prepare("UPDATE admin_session SET RevokedAt = ?, RevokedReason = 'ADMIN' WHERE RevokedAt IS NULL");
                $st->execute([$now]);
                $staff = $st->rowCount();
            }
            $this->audit->log('SYSTEM', null, 'ALL_SESSIONS_REVOKED', null, null, null,
                ['Scope' => $scope, 'Reason' => trim($reason), 'MemberSessions' => $members, 'StaffSessions' => $staff]);
            $this->pdo->commit();
            return ['members' => $members, 'staff' => $staff];
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
