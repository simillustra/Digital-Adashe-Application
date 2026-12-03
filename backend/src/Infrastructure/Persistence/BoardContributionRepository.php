<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Persistence;

use Adashe\Domain\Board\TreeNode;
use Adashe\Domain\Board\TreeReader;
use PDO;

/** board_contribution, contribution_payment, referral_event access for the Board Contribution API. */
final class BoardContributionRepository implements TreeReader
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    // ---------------------------------------------------------------- tree

    public function nodes(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $q = $this->pdo->prepare(
                "SELECT Id, PersonalIdentityId, LeftChildBcId, RightChildBcId
                   FROM board_contribution WHERE Id IN ($in) AND DeletedAt IS NULL"
            );
            $q->execute($chunk);
            foreach ($q->fetchAll() as $r) {
                $out[(int) $r['Id']] = new TreeNode(
                    (int) $r['Id'], (int) $r['PersonalIdentityId'],
                    $r['LeftChildBcId'] === null ? null : (int) $r['LeftChildBcId'],
                    $r['RightChildBcId'] === null ? null : (int) $r['RightChildBcId'],
                );
            }
        }
        return $out;
    }

    /** Fill one child slot only if it is still empty (guards against a concurrent placement). */
    public function claimChildSlot(int $parentId, string $side, int $childId, string $now): bool
    {
        $column = $side === 'LEFT' ? 'LeftChildBcId' : 'RightChildBcId';
        $st = $this->pdo->prepare("UPDATE board_contribution SET $column = ?, UpdatedAt = ? WHERE Id = ? AND $column IS NULL");
        $st->execute([$childId, $now, $parentId]);
        if ($st->rowCount() !== 1) {
            return false;
        }
        $this->pdo->prepare('UPDATE board_contribution SET UplineBcId = ?, UpdatedAt = ? WHERE Id = ? AND UplineBcId IS NULL')
            ->execute([$parentId, $now, $childId]);
        return true;
    }

    /** Every ancestor of $bcId (its upline, the upline's upline, …). */
    public function ancestorIds(int $bcId): array
    {
        $this->pdo->exec('SET SESSION cte_max_recursion_depth = 1000000');
        $q = $this->pdo->prepare(
            'WITH RECURSIVE anc (Id, UplineBcId) AS (
                 SELECT Id, UplineBcId FROM board_contribution WHERE Id = (SELECT UplineBcId FROM board_contribution WHERE Id = ?)
                 UNION ALL
                 SELECT b.Id, b.UplineBcId FROM board_contribution b JOIN anc ON b.Id = anc.UplineBcId
             ) SELECT Id FROM anc'
        );
        $q->execute([$bcId]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param list<int> $ids */
    public function incrementPartnersUnder(array $ids, string $now): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $this->pdo->prepare("UPDATE board_contribution SET TotalPartnersUnder = TotalPartnersUnder + 1, UpdatedAt = ? WHERE Id IN ($in)")
                ->execute([$now, ...$chunk]);
        }
    }

    // -------------------------------------------------------------- writes

    public function referralCodeExists(string $code): bool
    {
        $q = $this->pdo->prepare('SELECT 1 FROM board_contribution WHERE ReferralCode = ?');
        $q->execute([$code]);
        return (bool) $q->fetchColumn();
    }

    public function insert(string $uuid, int $personalIdentityId, string $referralCode, ?int $referredByBcId, string $now): int
    {
        // Values mirror sp_CreateBoardContribution (Schema PRD §5.2).
        $this->pdo->prepare(
            "INSERT INTO board_contribution (
                 Uuid, PersonalIdentityId, ReferralCode, ReferredByBcId, CycleNumber, CurrentLevel, BoardName,
                 ContributionAmount, ContributionStatus, ContributionReceivedAt, Status, HasReferred, CreatedAt, UpdatedAt
             ) VALUES (?, ?, ?, ?, 1, 'L1', fn_GetBoardName('L1'), 5000.00, 'RECEIVED', ?, 'ACTIVE', 0, ?, ?)"
        )->execute([$uuid, $personalIdentityId, $referralCode, $referredByBcId, $now, $now, $now]);
        return (int) $this->pdo->lastInsertId();
    }

    public function insertPayment(string $uuid, int $bcId, int $personalIdentityId, string $method, ?string $reference, string $now): int
    {
        $this->pdo->prepare(
            "INSERT INTO contribution_payment (Uuid, BoardContributionId, PersonalIdentityId, Amount, PaymentMethod,
                 PaymentReference, Status, ConfirmedAt, CreatedAt)
             VALUES (?, ?, ?, 5000.00, ?, ?, 'CONFIRMED', ?, ?)"
        )->execute([$uuid, $bcId, $personalIdentityId, $method, $reference, $now, $now]);
        return (int) $this->pdo->lastInsertId();
    }

    public function bankReferenceAlreadyUsed(string $reference): bool
    {
        $q = $this->pdo->prepare(
            "SELECT 1 FROM contribution_payment
              WHERE PaymentMethod = 'BANK_TRANSFER' AND PaymentReference = ? AND Status <> 'FAILED' LIMIT 1"
        );
        $q->execute([$reference]);
        return (bool) $q->fetchColumn();
    }

    public function markReferrerAndRecordEvent(int $referrerBcId, int $newBcId, string $now): void
    {
        $this->pdo->prepare('UPDATE board_contribution SET HasReferred = 1, UpdatedAt = ? WHERE Id = ?')
            ->execute([$now, $referrerBcId]);
        $this->pdo->prepare(
            "INSERT INTO referral_event (ReferrerBcId, ReferredBcId, BonusAmount, CreatedAt)
             VALUES (?, ?, fn_GetPayoutAmount('L2'), ?)"
        )->execute([$referrerBcId, $newBcId, $now]);
    }

    public function addToTotalContributed(int $personalIdentityId, string $now): void
    {
        $this->pdo->prepare('UPDATE personal_identity SET TotalContributed = TotalContributed + 5000.00, UpdatedAt = ? WHERE Id = ?')
            ->execute([$now, $personalIdentityId]);
    }

    // --------------------------------------------------------------- reads

    /** @return array<string,mixed>|null */
    public function findByReferralCodeForUpdate(string $code): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM board_contribution WHERE ReferralCode = ? AND DeletedAt IS NULL FOR UPDATE');
        $q->execute([$code]);
        return $q->fetch() ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findByUuid(string $uuid): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM board_contribution WHERE Uuid = ? AND DeletedAt IS NULL');
        $q->execute([$uuid]);
        return $q->fetch() ?: null;
    }

    /** @return array{Uuid:string,ReferralCode:string,CycleNumber:int}|null */
    public function summary(?int $id): ?array
    {
        if ($id === null) {
            return null;
        }
        $q = $this->pdo->prepare('SELECT Uuid, ReferralCode, CycleNumber FROM board_contribution WHERE Id = ?');
        $q->execute([$id]);
        $r = $q->fetch();
        return $r ?: null;
    }

    /** v_board_contribution_status (Schema PRD §3.2) + the new BC's Uuid. @return array<string,mixed>|null */
    public function status(int $id): ?array
    {
        $q = $this->pdo->prepare(
            'SELECT v.*, nb.Uuid AS ReinsertedToBcUuid
               FROM v_board_contribution_status v
               LEFT JOIN board_contribution nb ON nb.Id = v.ReinsertedToBcId
              WHERE v.BoardContributionId = ?'
        );
        $q->execute([$id]);
        return $q->fetch() ?: null;
    }

    /** @return array{rows:list<array<string,mixed>>,total:int} */
    public function listForIdentity(int $personalIdentityId, ?string $status, int $page, int $perPage): array
    {
        $where = 'PersonalIdentityId = ? AND DeletedAt IS NULL' . ($status !== null ? ' AND Status = ?' : '');
        $params = $status !== null ? [$personalIdentityId, $status] : [$personalIdentityId];

        $c = $this->pdo->prepare("SELECT COUNT(*) FROM board_contribution WHERE $where");
        $c->execute($params);
        $total = (int) $c->fetchColumn();

        $q = $this->pdo->prepare(
            "SELECT Uuid, ReferralCode, CycleNumber, CurrentLevel, BoardName, Status, ContributionStatus, HasReferred,
                    TotalPartnersUnder, CreatedAt
               FROM board_contribution WHERE $where
              ORDER BY CreatedAt DESC, Id DESC
              LIMIT " . (int) $perPage . ' OFFSET ' . (int) (($page - 1) * $perPage)
        );
        $q->execute($params);
        return ['rows' => $q->fetchAll(), 'total' => $total];
    }

    // ------------------------------------------------------------- locking

    /** Serialises placement so two new BCs can never race for one slot. */
    public function acquirePlacementLock(int $timeoutSeconds = 10): bool
    {
        $q = $this->pdo->prepare('SELECT GET_LOCK(?, ?)');
        $q->execute(['adashe.bc_placement', $timeoutSeconds]);
        return (int) $q->fetchColumn() === 1;
    }

    public function releasePlacementLock(): void
    {
        $this->pdo->query("SELECT RELEASE_LOCK('adashe.bc_placement')")->fetchAll();
    }
}
