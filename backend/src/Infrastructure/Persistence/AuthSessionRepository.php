<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Persistence;

use PDO;

/** auth_session + refresh_token (rotation with reuse detection). */
final class AuthSessionRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function createSession(string $uuid, int $personalIdentityId, ?string $ip, ?string $userAgent, string $now): int
    {
        $this->pdo->prepare(
            'INSERT INTO auth_session (Uuid, PersonalIdentityId, IpAddress, UserAgent, LastUsedAt, CreatedAt) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$uuid, $personalIdentityId, $ip === null ? null : substr($ip, 0, 45),
            $userAgent === null ? null : mb_substr($userAgent, 0, 255), $now, $now]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string,mixed>|null active (not revoked) session */
    public function findActiveSessionByUuid(string $uuid): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM auth_session WHERE Uuid = ? AND RevokedAt IS NULL');
        $q->execute([$uuid]);
        return $q->fetch() ?: null;
    }

    public function touchSession(int $sessionId, string $now): void
    {
        $this->pdo->prepare('UPDATE auth_session SET LastUsedAt = ? WHERE Id = ?')->execute([$now, $sessionId]);
    }

    public function revokeSession(int $sessionId, string $reason, string $now): void
    {
        $this->pdo->prepare('UPDATE auth_session SET RevokedAt = ?, RevokedReason = ? WHERE Id = ? AND RevokedAt IS NULL')
            ->execute([$now, $reason, $sessionId]);
    }

    public function revokeAllForIdentity(int $personalIdentityId, string $reason, string $now): int
    {
        $st = $this->pdo->prepare(
            'UPDATE auth_session SET RevokedAt = ?, RevokedReason = ? WHERE PersonalIdentityId = ? AND RevokedAt IS NULL'
        );
        $st->execute([$now, $reason, $personalIdentityId]);
        return $st->rowCount();
    }

    public function createRefreshToken(int $sessionId, string $tokenHash, string $expiresAt, string $now): int
    {
        $this->pdo->prepare('INSERT INTO refresh_token (SessionId, TokenHash, ExpiresAt, CreatedAt) VALUES (?, ?, ?, ?)')
            ->execute([$sessionId, $tokenHash, $expiresAt, $now]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Locks the token row and its session (call inside a transaction).
     * @return array<string,mixed>|null token row + session columns prefixed Session*
     */
    public function findRefreshTokenForUpdate(string $tokenHash): ?array
    {
        $q = $this->pdo->prepare(
            'SELECT rt.Id, rt.SessionId, rt.ExpiresAt, rt.UsedAt,
                    s.Uuid AS SessionUuid, s.RevokedAt AS SessionRevokedAt, s.PersonalIdentityId
               FROM refresh_token rt
               JOIN auth_session s ON s.Id = rt.SessionId
              WHERE rt.TokenHash = ?
                FOR UPDATE'
        );
        $q->execute([$tokenHash]);
        return $q->fetch() ?: null;
    }

    public function markRefreshTokenUsed(int $id, int $replacedById, string $now): void
    {
        $this->pdo->prepare('UPDATE refresh_token SET UsedAt = ?, ReplacedById = ? WHERE Id = ?')
            ->execute([$now, $replacedById, $id]);
    }
}
