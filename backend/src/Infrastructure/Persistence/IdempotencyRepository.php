<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Persistence;

use PDO;
use PDOException;

/** idempotency_key rows (migration 0027). */
final class IdempotencyRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Reserve the key inside the caller's transaction.
     * A concurrent request with the same key blocks on the unique index until
     * this transaction ends, then sees the stored response.
     * @return bool false if the key already exists for this member
     */
    public function reserve(int $personalIdentityId, string $key, string $method, string $path, string $requestHash, string $now): bool
    {
        try {
            $this->pdo->prepare(
                'INSERT INTO idempotency_key (PersonalIdentityId, IdempotencyKey, RequestMethod, RequestPath, RequestHash, CreatedAt)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$personalIdentityId, $key, $method, $path, $requestHash, $now]);
            return true;
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                return false;
            }
            throw $e;
        }
    }

    /** @param string $body exact JSON response body */
    public function complete(int $personalIdentityId, string $key, int $status, string $body, ?string $resourceUuid): void
    {
        $this->pdo->prepare(
            'UPDATE idempotency_key SET ResponseStatus = ?, ResponseBody = ?, ResourceUuid = ?
              WHERE PersonalIdentityId = ? AND IdempotencyKey = ?'
        )->execute([$status, $body, $resourceUuid, $personalIdentityId, $key]);
    }

    /** @return array<string,mixed>|null */
    public function find(int $personalIdentityId, string $key): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM idempotency_key WHERE PersonalIdentityId = ? AND IdempotencyKey = ?');
        $q->execute([$personalIdentityId, $key]);
        return $q->fetch() ?: null;
    }
}
