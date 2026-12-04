<?php
declare(strict_types=1);

namespace Adashe\Application\Board;

use Adashe\Domain\Board\CommissionPosting;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Security\Random;
use PDO;

/**
 * CommissionService.onLevelAdvance (Domain Rules §6, §6.1, §8.1).
 *
 * The only referral commission in the PRDs is the L2 bonus: fn_GetPayoutAmount('L2') = 1250.00, owed by an
 * advance to L2 ONLY when the advancing BC has HasReferred = 1 (someone joined with its ReferralCode). That BC
 * is the "direct referrer". sp_AdvanceBoardLevel decides, in the advance's own transaction:
 *
 *   HasReferred = 0                      -> no commission at all (0, not a fallback)
 *   HasReferred = 1 and eligible         -> payout_ledger REFERRAL_BONUS for the BC + commission_posting DIRECT
 *   HasReferred = 1 and NOT eligible     -> no payout for the BC; commission_posting PENDING_FALLBACK
 *
 * "Eligible" is fn_ReferralCommissionIneligibility (NULL = eligible): the BC is ACTIVE, HasReferred = 1, the
 * member's AccountStatus is ACTIVE (a SUSPENDED or CLOSED member is not paid a referral commission), and the BC has
 * not already received an L2 referral bonus this cycle (ReferralBonusPaid = 0 — "already paid", migration 0037).
 * So a BC receives at most ONE 1250.00 L2 bonus per cycle, its own or a fallback; uq_pl_bc_level enforces it.
 *
 * This service resolves a PENDING_FALLBACK posting with system_setting COMMISSION_FALLBACK_POLICY:
 *
 *   UPLINE  (default, §6 order) walk the REFERRAL line upwards — ReferredByBcId of the BC, then that BC's
 *           ReferredByBcId, … ("commissions use ReferredBy", §6) — and pay the first BC that is eligible and
 *           belongs to a different member: payout_ledger REFERRAL_BONUS_FALLBACK (SourceBcId = the BC that
 *           earned it), CALCULATED, then the normal batch-run / mark-paid path. No such BC -> SURPLUS.
 *   SURPLUS cooperative surplus / risk fund: risk_fund_ledger INFLOW SURPLUS_ALLOCATION.
 *
 * Exactly once: the posting row is locked and moved PENDING_FALLBACK -> POSTED in one transaction with the payout
 * or risk-fund row; uq_cpost_source_level, uq_cpost_payout, uq_cpost_risk_fund and uq_pl_bc_level make a
 * second posting impossible in the database. Replays (job retry, sweep) return the existing posting.
 * Audit: COMMISSION_FALLBACK (+ RISK_FUND_ALLOCATED for SURPLUS). DIRECT is audited by LEVEL_ADVANCED.
 */
final class CommissionService
{
    public const SETTING = 'COMMISSION_FALLBACK_POLICY';
    public const POLICY_UPLINE = 'UPLINE';
    public const POLICY_SURPLUS = 'SURPLUS';
    public const POLICIES = [self::POLICY_UPLINE, self::POLICY_SURPLUS];

    /** Levels that carry a referral commission (PRD: only L2). */
    private const COMMISSION_LEVELS = ['L2'];
    private const MAX_UPLINE_STEPS = 100000;   // the referral line only points to older BCs; this is a safety net

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Called after every level advance. Returns the commission postings of that advance (empty when the level
     * carries no commission or the BC had not referred anyone). Idempotent.
     * @return list<CommissionPosting>
     */
    public function onLevelAdvance(int $bcId, string $level): array
    {
        if (!in_array($level, self::COMMISSION_LEVELS, true)) {
            return [];
        }
        $posting = $this->find($bcId, $level);
        if ($posting === null) {
            return [];
        }
        if ($posting->status === 'PENDING_FALLBACK') {
            $posting = $this->resolve($posting->id);
        }
        return [$posting];
    }

    /** Recovery (progression sweep): resolve every posting a crash left PENDING_FALLBACK. @return int resolved */
    public function resolvePending(): int
    {
        $ids = $this->pdo->query("SELECT Id FROM commission_posting WHERE Status = 'PENDING_FALLBACK' ORDER BY Id")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $this->resolve((int) $id);
        }
        return count($ids);
    }

    public function policy(): string
    {
        $q = $this->pdo->prepare('SELECT SettingValue FROM system_setting WHERE SettingKey = ?');
        $q->execute([self::SETTING]);
        $v = strtoupper(trim((string) ($q->fetchColumn() ?: '')));
        // Unknown / missing value: the safest choice pays no person by mistake.
        return in_array($v, self::POLICIES, true) ? $v : self::POLICY_SURPLUS;
    }

    // ---------------------------------------------------------------- internals

    private function find(int $bcId, string $level): ?CommissionPosting
    {
        $q = $this->pdo->prepare('SELECT * FROM commission_posting WHERE SourceBcId = ? AND Level = ?');
        $q->execute([$bcId, $level]);
        $r = $q->fetch();
        return $r ? CommissionPosting::fromRow($r) : null;
    }

    private function resolve(int $postingId): CommissionPosting
    {
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $q = $this->pdo->prepare('SELECT * FROM commission_posting WHERE Id = ? FOR UPDATE');
            $q->execute([$postingId]);
            $row = $q->fetch() ?: throw new \LogicException("commission_posting $postingId not found");
            if ($row['Status'] !== 'PENDING_FALLBACK') {     // someone else resolved it first: never post twice
                if ($own) {
                    $this->pdo->commit();
                }
                return CommissionPosting::fromRow($row);
            }

            $sourceId = (int) $row['SourceBcId'];
            $source = $this->bc($sourceId);
            $policy = $this->policy();
            $beneficiary = $policy === self::POLICY_UPLINE ? $this->eligibleUpline($source) : null;

            if ($beneficiary !== null) {
                // The beneficiary has now been paid its one L2 bonus of this cycle ("already paid" from here on).
                $this->pdo->prepare('UPDATE board_contribution SET ReferralBonusPaid = 1 WHERE Id = ?')->execute([$beneficiary['Id']]);
                $this->pdo->prepare(
                    "INSERT INTO payout_ledger (Uuid, BoardContributionId, PersonalIdentityId, Level, BoardName, GrossAmount,
                         ReinsertionFee, NetAmount, IsReferralBonus, SourceBcId, Status, CreatedAt, UpdatedAt)
                     VALUES (?, ?, ?, ?, fn_GetBoardName(?), ?, 0.00, ?, 1, ?, 'CALCULATED', NOW(3), NOW(3))"
                )->execute([Random::uuid(), $beneficiary['Id'], $beneficiary['PersonalIdentityId'], $row['Level'], $row['Level'],
                    $row['Amount'], $row['Amount'], $sourceId]);
                $payoutId = (int) $this->pdo->lastInsertId();
                $this->pdo->prepare(
                    "UPDATE commission_posting SET Status = 'POSTED', Outcome = 'UPLINE', PolicyApplied = ?, BeneficiaryBcId = ?,
                            BeneficiaryPersonalIdentityId = ?, PayoutLedgerId = ?, ResolvedAt = NOW(3) WHERE Id = ?"
                )->execute([$policy, $beneficiary['Id'], $beneficiary['PersonalIdentityId'], $payoutId, $postingId]);
                $details = ['Outcome' => CommissionPosting::UPLINE, 'BeneficiaryBcId' => (int) $beneficiary['Id'],
                    'BeneficiaryPersonalIdentityId' => (int) $beneficiary['PersonalIdentityId'], 'PayoutLedgerId' => $payoutId];
            } else {
                $riskId = $this->allocateToRiskFund((string) $row['Amount'], sprintf(
                    'L2 referral bonus of BC %s not paid (%s): commission fallback to surplus', $source['Uuid'], $row['IneligibleReason']));
                $this->pdo->prepare(
                    "UPDATE commission_posting SET Status = 'POSTED', Outcome = 'SURPLUS', PolicyApplied = ?, RiskFundLedgerId = ?,
                            ResolvedAt = NOW(3) WHERE Id = ?"
                )->execute([$policy, $riskId, $postingId]);
                $details = ['Outcome' => CommissionPosting::SURPLUS, 'RiskFundLedgerId' => $riskId,
                    'NoEligibleUpline' => $policy === self::POLICY_UPLINE];
            }

            $this->audit->log('SYSTEM', null, 'COMMISSION_FALLBACK', 'board_contribution', $sourceId, null, [
                'CommissionPostingId' => $postingId, 'Level' => $row['Level'], 'Amount' => $row['Amount'],
                'IneligibleReason' => $row['IneligibleReason'], 'Policy' => $policy,
            ] + $details);

            $q->execute([$postingId]);
            $done = CommissionPosting::fromRow($q->fetch());
            if ($own) {
                $this->pdo->commit();
            }
            return $done;
        } catch (\Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * First BC up the referral line (ReferredByBcId chain) that may receive a referral commission and belongs
     * to another member. @param array<string,mixed> $source @return array<string,mixed>|null
     */
    private function eligibleUpline(array $source): ?array
    {
        $seen = [(int) $source['Id'] => true];
        $next = $source['ReferredByBcId'] === null ? null : (int) $source['ReferredByBcId'];
        for ($i = 0; $next !== null && $i < self::MAX_UPLINE_STEPS && !isset($seen[$next]); $i++) {
            $seen[$next] = true;
            $q = $this->pdo->prepare('SELECT Id, Uuid, PersonalIdentityId, ReferredByBcId, fn_ReferralCommissionIneligibility(Id) AS Reason
                                        FROM board_contribution WHERE Id = ?');
            $q->execute([$next]);
            $c = $q->fetch();
            if (!$c) {
                return null;
            }
            if ($c['Reason'] === null && (int) $c['PersonalIdentityId'] !== (int) $source['PersonalIdentityId']) {
                // Lock it and check again: its own L2 advance or another fallback may be paying it right now.
                $l = $this->pdo->prepare('SELECT Id, Uuid, PersonalIdentityId, ReferredByBcId FROM board_contribution WHERE Id = ? FOR UPDATE');
                $l->execute([$next]);
                $locked = $l->fetch();
                $again = $this->pdo->prepare('SELECT fn_ReferralCommissionIneligibility(?)');
                $again->execute([$next]);
                if ($locked && $again->fetchColumn() === null) {
                    return $locked;
                }
            }
            $next = $c['ReferredByBcId'] === null ? null : (int) $c['ReferredByBcId'];
        }
        return null;
    }

    /** risk_fund_ledger INFLOW SURPLUS_ALLOCATION, same running balance rule as sp_AllocateSurplusToRiskFund. */
    private function allocateToRiskFund(string $amount, string $description): int
    {
        $bal = $this->pdo->query('SELECT BalanceAfter FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1 FOR UPDATE')->fetchColumn();
        $bal = $bal === false ? '0.00' : (string) $bal;
        $this->pdo->prepare(
            "INSERT INTO risk_fund_ledger (Uuid, Type, Category, Amount, BalanceAfter, Description, CreatedAt)
             VALUES (?, 'INFLOW', 'SURPLUS_ALLOCATION', ?, CAST(? AS DECIMAL(15,2)) + CAST(? AS DECIMAL(15,2)), ?, NOW(3))"
        )->execute([Random::uuid(), $amount, $bal, $amount, mb_substr($description, 0, 255)]);
        $id = (int) $this->pdo->lastInsertId();
        $q = $this->pdo->prepare('SELECT Amount, BalanceAfter FROM risk_fund_ledger WHERE Id = ?');
        $q->execute([$id]);
        $r = $q->fetch();
        $this->audit->log('SYSTEM', null, 'RISK_FUND_ALLOCATED', 'risk_fund_ledger', $id, null,
            ['Amount' => $r['Amount'], 'BalanceAfter' => $r['BalanceAfter'], 'Reason' => 'COMMISSION_FALLBACK']);
        return $id;
    }

    /** @return array<string,mixed> */
    private function bc(int $id): array
    {
        $q = $this->pdo->prepare('SELECT Id, Uuid, PersonalIdentityId, ReferredByBcId FROM board_contribution WHERE Id = ?');
        $q->execute([$id]);
        return $q->fetch() ?: throw new \LogicException("Board Contribution $id not found");
    }
}
