<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Persistence;

use PDO;

/** personal_identity access. Creation goes through the PRD procedure sp_CreatePersonalIdentity. */
final class PersonalIdentityRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array{Id:int,Uuid:string}
     * @throws \PDOException 23000/1062 on a unique-key race (uq_pi_phone / uq_pi_govid / uq_pi_email)
     */
    public function create(string $fullName, string $phone, ?string $email, string $govIdType, string $govIdNumber, string $passwordHash): array
    {
        $st = $this->pdo->prepare('CALL sp_CreatePersonalIdentity(?, ?, ?, ?, ?, ?, @pi_id, @pi_uuid)');
        $st->execute([$fullName, $phone, $email, $govIdType, $govIdNumber, $passwordHash]);
        $st->closeCursor();
        $row = $this->pdo->query('SELECT @pi_id AS Id, @pi_uuid AS Uuid')->fetch();
        return ['Id' => (int) $row['Id'], 'Uuid' => (string) $row['Uuid']];
    }

    public function setNextOfKin(int $id, ?string $name, ?string $phone): void
    {
        if ($name === null && $phone === null) {
            return;
        }
        $this->pdo->prepare('UPDATE personal_identity SET NextOfKinName = ?, NextOfKinPhone = ? WHERE Id = ?')
            ->execute([$name, $phone, $id]);
    }

    /** @return list<string> which of Phone / GovIdNumber / Email are already taken */
    public function findConflicts(string $phone, string $govIdNumber, ?string $email): array
    {
        $taken = [];
        $checks = ['Phone' => $phone, 'GovIdNumber' => $govIdNumber];
        if ($email !== null) {
            $checks['Email'] = $email;
        }
        foreach ($checks as $column => $value) {
            // Soft-deleted rows still hold the unique key, so they count as taken.
            $q = $this->pdo->prepare("SELECT 1 FROM personal_identity WHERE $column = ? LIMIT 1");
            $q->execute([$value]);
            if ($q->fetchColumn()) {
                $taken[] = $column;
            }
        }
        return $taken;
    }

    /** @return array<string,mixed>|null */
    public function findByPhone(string $phone): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM personal_identity WHERE Phone = ? AND DeletedAt IS NULL');
        $q->execute([$phone]);
        return $q->fetch() ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findByUuid(string $uuid): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM personal_identity WHERE Uuid = ? AND DeletedAt IS NULL');
        $q->execute([$uuid]);
        return $q->fetch() ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM personal_identity WHERE Id = ? AND DeletedAt IS NULL');
        $q->execute([$id]);
        return $q->fetch() ?: null;
    }

    public function updatePasswordHash(int $id, string $hash): void
    {
        $this->pdo->prepare('UPDATE personal_identity SET PasswordHash = ? WHERE Id = ?')->execute([$hash, $id]);
    }

    public function touchLastLogin(int $id, string $at): void
    {
        $this->pdo->prepare('UPDATE personal_identity SET LastLoginAt = ? WHERE Id = ?')->execute([$at, $id]);
    }

    public function countBoardContributions(int $id): int
    {
        $q = $this->pdo->prepare('SELECT COUNT(*) FROM board_contribution WHERE PersonalIdentityId = ? AND DeletedAt IS NULL');
        $q->execute([$id]);
        return (int) $q->fetchColumn();
    }
}
