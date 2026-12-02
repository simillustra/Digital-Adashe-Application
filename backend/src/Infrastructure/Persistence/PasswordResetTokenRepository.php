<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Persistence;

use PDO;

final class PasswordResetTokenRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** A new request supersedes any earlier unused token. */
    public function invalidateOpen(int $personalIdentityId, string $now): void
    {
        $this->pdo->prepare(
            'UPDATE password_reset_token SET InvalidatedAt = ?
              WHERE PersonalIdentityId = ? AND UsedAt IS NULL AND InvalidatedAt IS NULL'
        )->execute([$now, $personalIdentityId]);
    }

    public function create(int $personalIdentityId, string $tokenHash, string $expiresAt, ?string $ip, string $now): void
    {
        $this->pdo->prepare(
            'INSERT INTO password_reset_token (PersonalIdentityId, TokenHash, ExpiresAt, RequestIp, CreatedAt) VALUES (?, ?, ?, ?, ?)'
        )->execute([$personalIdentityId, $tokenHash, $expiresAt, $ip === null ? null : substr($ip, 0, 45), $now]);
    }

    /** @return array<string,mixed>|null unused, not invalidated, not expired (locked) */
    public function findUsableForUpdate(string $tokenHash, string $now): ?array
    {
        $q = $this->pdo->prepare(
            'SELECT * FROM password_reset_token
              WHERE TokenHash = ? AND UsedAt IS NULL AND InvalidatedAt IS NULL AND ExpiresAt > ?
                FOR UPDATE'
        );
        $q->execute([$tokenHash, $now]);
        return $q->fetch() ?: null;
    }

    public function markUsed(int $id, string $now): void
    {
        $this->pdo->prepare('UPDATE password_reset_token SET UsedAt = ? WHERE Id = ?')->execute([$now, $id]);
    }
}
