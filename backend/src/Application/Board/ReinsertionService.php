<?php
declare(strict_types=1);

namespace Adashe\Application\Board;

use Adashe\Domain\Board\PlacementResult;
use Adashe\Domain\Board\ReferralCodeGenerator;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\BoardContributionRepository;
use PDO;
use PDOException;
use Psr\Clock\ClockInterface;

/**
 * ReinsertionService.process (Domain Rules §7, §8.1) — automatic, no admin step.
 *
 * 1. sp_ProcessReinsertion (one transaction, PRD §5.4 + migration 0029): L9 gross 375000.00 − fee 5000.00 =
 *    net 370000.00 credited to the wallet once (the L9 payout_ledger row is settled PAID), old BC REINSERTED,
 *    new BC at L1 / Bronze-3 with CycleNumber + 1 and HasReferred preserved, REINSERTION_CREDIT payment,
 *    reinsertion_log, audit REINSERTION_COMPLETED.
 * 2. The new BC is placed by PlacementService (§7 "place new BC via same placement engine"), in its own
 *    transaction under the placement lock: same entry node and breadth-first search as an auto-assignment
 *    (ReferralService::resolveForReinsertion), placement_log Mode REINSERTION, audits REFERRAL_ASSIGNED /
 *    PLACEMENT / SPILLOVER. Its ReferralCode is replaced by a CSPRNG code (PHASE3_NOTES D8) before anyone sees it.
 *
 * Both steps are idempotent. If the process stops between them, placePending() (run by the progression sweep)
 * places every reinsertion BC that was never placed.
 */
final class ReinsertionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly BoardContributionRepository $bcs,
        private readonly ReferralService $referrals,
        private readonly PlacementService $placement,
        private readonly ClockInterface $clock,
        private readonly ReferralCodeGenerator $codes = new ReferralCodeGenerator(),
    ) {
    }

    /** @return array{NewBcId:int,Placement:?PlacementResult}|null null when the BC was already reinserted */
    public function process(int $oldBcId): ?array
    {
        try {
            $st = $this->pdo->prepare('CALL sp_ProcessReinsertion(?, @adashe_new_bc)');
            $st->execute([$oldBcId]);
            $st->closeCursor();
        } catch (PDOException $e) {
            if (($e->errorInfo[0] ?? '') === '45000' && str_contains((string) ($e->errorInfo[2] ?? $e->getMessage()), 'already reinserted')) {
                // Lost a race / replay. Make sure the earlier reinsertion's BC got placed, then stop.
                $q = $this->pdo->prepare('SELECT NewBcId FROM reinsertion_log WHERE OldBcId = ?');
                $q->execute([$oldBcId]);
                if (($id = $q->fetchColumn()) !== false) {
                    $this->place((int) $id);
                }
                return null;
            }
            throw $e;
        }
        $newId = (int) $this->pdo->query('SELECT @adashe_new_bc')->fetchColumn();
        return ['NewBcId' => $newId, 'Placement' => $this->place($newId)];
    }

    /**
     * Place a reinsertion BC that is not placed yet. Returns null when there is nothing to do.
     * Only a BC with no children is placed: a pre-Phase-4 reinsertion BC that already grew its own tree as a root
     * stays a root (moving it would not carry its descendants' partner counts along).
     */
    public function place(int $newBcId): ?PlacementResult
    {
        if (!$this->bcs->acquirePlacementLock()) {
            throw new \RuntimeException('Placement lock busy; the progression sweep will place the reinsertion BC later.');
        }
        try {
            $this->pdo->beginTransaction();
            try {
                $q = $this->pdo->prepare(
                    "SELECT Id, PersonalIdentityId, Status, ReinsertedFromBcId, LeftChildBcId, RightChildBcId, TotalPartnersUnder
                       FROM board_contribution WHERE Id = ? AND DeletedAt IS NULL FOR UPDATE"
                );
                $q->execute([$newBcId]);
                $bc = $q->fetch();
                if (!$bc || $bc['ReinsertedFromBcId'] === null || $bc['Status'] !== 'ACTIVE'
                    || $bc['LeftChildBcId'] !== null || $bc['RightChildBcId'] !== null || (int) $bc['TotalPartnersUnder'] !== 0
                    || $this->bcs->isPlaced($newBcId)) {
                    $this->pdo->commit();
                    return null;
                }
                $now = DbTime::format($this->clock->now());
                $this->pdo->prepare('UPDATE board_contribution SET ReferralCode = ?, UpdatedAt = ? WHERE Id = ?')
                    ->execute([$this->newReferralCode(), $now, $newBcId]);
                $decision = $this->referrals->resolveForReinsertion($newBcId, (int) $bc['PersonalIdentityId']);
                $result = $this->placement->place($newBcId, (int) $bc['PersonalIdentityId'], $decision, $now);
                $this->pdo->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        } finally {
            $this->bcs->releasePlacementLock();
        }
    }

    /** Recovery: every ACTIVE reinsertion BC that was never placed. @return list<int> ids placed */
    public function placePending(): array
    {
        $ids = $this->pdo->query(
            "SELECT b.Id FROM board_contribution b
              WHERE b.ReinsertedFromBcId IS NOT NULL AND b.Status = 'ACTIVE' AND b.DeletedAt IS NULL
                AND b.UplineBcId IS NULL AND b.LeftChildBcId IS NULL AND b.RightChildBcId IS NULL AND b.TotalPartnersUnder = 0
                AND NOT EXISTS (SELECT 1 FROM placement_log l WHERE l.BoardContributionId = b.Id)
              ORDER BY b.Id"
        )->fetchAll(PDO::FETCH_COLUMN);
        $placed = [];
        foreach ($ids as $id) {
            if ($this->place((int) $id) !== null) {
                $placed[] = (int) $id;
            }
        }
        return $placed;
    }

    private function newReferralCode(): string
    {
        for ($i = 0; $i < 5; $i++) {
            $code = $this->codes->generate();
            if (!$this->bcs->referralCodeExists($code)) {
                return $code;   // uq_bc_referral still guards the update
            }
        }
        throw new \RuntimeException('Could not generate a unique referral code.');
    }
}
