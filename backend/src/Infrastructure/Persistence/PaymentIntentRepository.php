<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Persistence;

use PDO;

/** payment_intent (Payments PRD §6.1). Money columns are read back as DECIMAL strings. */
final class PaymentIntentRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @param array<string,mixed> $row */
    public function insert(array $row): int
    {
        $cols = array_keys($row);
        $this->pdo->prepare('INSERT INTO payment_intent (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute(array_values($row));
        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string,mixed>|null */
    public function find(int $id, bool $forUpdate = false): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM payment_intent WHERE Id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
        $q->execute([$id]);
        return $q->fetch() ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findByUuid(string $uuid, bool $forUpdate = false): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM payment_intent WHERE Uuid = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
        $q->execute([strtolower($uuid)]);
        return $q->fetch() ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findByIdempotencyKey(int $personalIdentityId, string $key): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM payment_intent WHERE PersonalIdentityId = ? AND IdempotencyKey = ?');
        $q->execute([$personalIdentityId, $key]);
        return $q->fetch() ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findByProviderReference(string $provider, string $reference): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM payment_intent WHERE Provider = ? AND ProviderReference = ?');
        $q->execute([$provider, $reference]);
        return $q->fetch() ?: null;
    }

    /**
     * Oldest SUCCESS contribution pay-in of this member that has not funded a BC yet (locked).
     * @return array<string,mixed>|null
     */
    public function oldestUnconsumedSuccessForUpdate(int $personalIdentityId): ?array
    {
        $q = $this->pdo->prepare("SELECT * FROM payment_intent
             WHERE PersonalIdentityId = ? AND Purpose = 'CONTRIBUTION' AND Status = 'SUCCESS' AND BoardContributionId IS NULL
             ORDER BY Id LIMIT 1 FOR UPDATE");
        $q->execute([$personalIdentityId]);
        return $q->fetch() ?: null;
    }

    /** @param array<string,mixed> $set */
    public function update(int $id, array $set, string $now): void
    {
        $set['UpdatedAt'] = $now;
        $this->pdo->prepare('UPDATE payment_intent SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($set)))
            . ' WHERE Id = ?')->execute([...array_values($set), $id]);
    }

    /** One paid intent funds one BC: only links an unlinked SUCCESS intent. */
    public function linkBoardContribution(int $id, int $bcId, string $now): bool
    {
        $st = $this->pdo->prepare("UPDATE payment_intent SET BoardContributionId = ?, UpdatedAt = ?
             WHERE Id = ? AND Status = 'SUCCESS' AND BoardContributionId IS NULL");
        $st->execute([$bcId, $now, $id]);
        return $st->rowCount() === 1;
    }

    /** PENDING intents past ExpiresAt (ids), for the expiry sweep. @return list<int> */
    public function expiredPendingIds(string $now, int $limit = 500): array
    {
        $q = $this->pdo->prepare("SELECT Id FROM payment_intent WHERE Status = 'PENDING' AND ExpiresAt < ? ORDER BY Id LIMIT " . max(1, $limit));
        $q->execute([$now]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }
}
