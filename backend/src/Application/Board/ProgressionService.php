<?php
declare(strict_types=1);

namespace Adashe\Application\Board;

use Adashe\Infrastructure\Persistence\BoardContributionRepository;
use Adashe\Notifications\NotificationMessage;
use Adashe\Notifications\Notifier;
use PDO;
use PDOException;

/**
 * Board progression + reinsertion engine (Phase 4).
 *
 * WHEN a BC advances (REQ-BP-002: "advances when the minimum partner count
 * under it is satisfied"):
 *     partners = TotalPartnersUnder + 1   (the BC itself counts — see PHASE4_NOTES §2)
 *     advance L(n) -> L(n+1) while partners >= fn_GetMinPartnersForLevel('L(n+1)')
 * This is the only reading under which the PRD's 512-member acceptance figures
 * hold (gross 1,890,000 / net 1,885,000 / surplus 670,000 / one L9), and it
 * matches "L1 = 1 partner" (a new BC is its own first partner).
 *
 * HOW it advances — through the PRD procedures, so amounts live in one place:
 *     sp_AdvanceBoardLevel(bc, next)  -> level/board name + payout_ledger CALCULATED
 *                                        (fn_GetPayoutAmount; L2 only if HasReferred=1;
 *                                         L9 fee 5000) + audit LEVEL_ADVANCED
 *     CommissionService::onLevelAdvance -> L2 referral bonus: DIRECT, or (referrer not
 *                                        eligible) COMMISSION_FALLBACK_POLICY: upline / surplus
 *     ReinsertionService::process     -> at L9 (sp_ProcessReinsertion): net 370000 to wallet,
 *                                        L9 row PAID, old BC REINSERTED, new L1 BC (cycle+1,
 *                                        HasReferred kept), reinsertion_log, REINSERTION_CREDIT
 *                                        payment + audit; then the new BC is placed by
 *                                        PlacementService and its new uplines are re-evaluated
 * Both procedures lock the BC row and re-check state, so concurrent workers
 * cannot double-advance or double-reinsert; a lost race is detected and skipped.
 *
 * Notifications (API-First PRD §2.6): board.graduated on every advance,
 * reinsertion.completed after L9.
 */
final class ProgressionService
{
    private const MAX_STEPS = 9;   // a BC can never move more than L1 -> L9

    /** @var array<string,array{min:int,board:string}>|null  fn_GetMinPartnersForLevel / fn_GetBoardName, read once */
    private ?array $levels = null;

    /** Notifications produced by the current run; written together in ONE transaction (one commit, not one per email). */
    private array $outbox = [];
    private int $depth = 0;

    public function __construct(
        private readonly PDO $pdo,
        private readonly BoardContributionRepository $bcs,
        private readonly Notifier $notifier,
        private readonly CommissionService $commissions,
        private readonly ReinsertionService $reinsertions,
    ) {
    }

    /**
     * After a BC was placed: every ancestor gained one partner, so re-evaluate them (nearest first).
     * @return array{advanced:list<array<string,mixed>>,reinserted:list<array<string,int>>}
     */
    public function onPlaced(int $bcId): array
    {
        $result = ['advanced' => [], 'reinserted' => []];
        $ancestors = $this->bcs->ancestorIds($bcId);
        if ($ancestors === []) {
            return $result;
        }
        // One read for the whole chain; only the ancestors that are actually due get evaluated.
        $in = implode(',', array_fill(0, count($ancestors), '?'));
        $q = $this->pdo->prepare("SELECT Id, CurrentLevel, Status, TotalPartnersUnder FROM board_contribution WHERE Id IN ($in)");
        $q->execute($ancestors);
        $rows = [];
        foreach ($q->fetchAll() as $r) {
            $rows[(int) $r['Id']] = $r;
        }

        $this->depth++;
        try {
            foreach ($ancestors as $ancestorId) {               // nearest first
                if (!isset($rows[$ancestorId]) || !$this->isDue($rows[$ancestorId])) {
                    continue;
                }
                $r = $this->evaluate($ancestorId);
                $result['advanced'] = array_merge($result['advanced'], $r['advanced']);
                $result['reinserted'] = array_merge($result['reinserted'], $r['reinserted']);
            }
        } finally {
            $this->depth--;
            $this->flushOutbox();
        }
        return $result;
    }

    /** @param array<string,mixed> $bc */
    private function isDue(array $bc): bool
    {
        if ($bc['Status'] !== 'ACTIVE') {
            return false;
        }
        $level = (int) substr((string) $bc['CurrentLevel'], 1);
        return $level === 9 || (int) $bc['TotalPartnersUnder'] + 1 >= $this->level('L' . ($level + 1))['min'];
    }

    /**
     * Advance one BC as far as its partner count allows; reinsert at L9.
     * Idempotent: running it again on an up-to-date BC does nothing.
     * @return array{advanced:list<array<string,mixed>>,reinserted:list<array<string,int>>}
     */
    public function evaluate(int $bcId): array
    {
        $this->depth++;
        try {
            return $this->advanceAsFarAsAllowed($bcId);
        } finally {
            $this->depth--;
            $this->flushOutbox();
        }
    }

    /** @return array{advanced:list<array<string,mixed>>,reinserted:list<array<string,int>>} */
    private function advanceAsFarAsAllowed(int $bcId): array
    {
        $advanced = [];
        $reinserted = [];

        for ($step = 0; $step <= self::MAX_STEPS; $step++) {
            $bc = $this->load($bcId);
            if ($bc === null || $bc['Status'] !== 'ACTIVE') {
                break;
            }
            $level = (int) substr((string) $bc['CurrentLevel'], 1);

            if ($level === 9) {                       // reached L9 earlier (e.g. crash between advance and reinsertion)
                if (($new = $this->reinsert($bcId)) !== null) {
                    $reinserted[] = ['OldBcId' => $bcId, 'NewBcId' => $new];
                }
                break;
            }

            $next = 'L' . ($level + 1);
            $partners = (int) $bc['TotalPartnersUnder'] + 1;
            if ($partners < $this->level($next)['min']) {
                break;
            }

            try {
                $st = $this->pdo->prepare('CALL sp_AdvanceBoardLevel(?, ?)');
                $st->execute([$bcId, $next]);
                $st->closeCursor();
            } catch (PDOException $e) {
                if (self::isSignal($e, 'Invalid level transition')) {
                    continue;                         // another worker advanced it first: re-read and carry on
                }
                if (self::isSignal($e, 'not ACTIVE')) {
                    break;
                }
                throw $e;
            }

            $commissions = $this->commissions->onLevelAdvance($bcId, $next);
            $payout = $this->payoutFor($bcId, $next);
            $advanced[] = [
                'BcId' => $bcId, 'From' => 'L' . $level, 'To' => $next,
                'PayoutLedgerId' => $payout === null ? null : (int) $payout['Id'],
                'GrossAmount' => $payout === null ? '0.00' : $payout['GrossAmount'],
                'NetAmount' => $payout === null ? '0.00' : $payout['NetAmount'],
                'Commissions' => $commissions,
            ];
            $this->notifyGraduated($bc, $next, $payout);

            if ($next === 'L9') {
                if (($new = $this->reinsert($bcId)) !== null) {
                    $reinserted[] = ['OldBcId' => $bcId, 'NewBcId' => $new];
                }
                break;
            }
        }
        return ['advanced' => $advanced, 'reinserted' => $reinserted];
    }

    /**
     * Manual level advance (Phase 5, POST /admin/board-contributions/{id}/force-advance): exactly one step
     * through sp_AdvanceBoardLevel — same payout amounts, ledger row and LEVEL_ADVANCED audit as an automatic
     * advance — without the partner-count check. Reaching L9 triggers reinsertion as usual.
     * Throws PDOException (SQLSTATE 45000) when the procedure refuses (not ACTIVE / not the next level).
     * @return array{PayoutLedgerId:?int,GrossAmount:string,NetAmount:string,ReinsertedToBcId:?int}
     */
    public function forceAdvance(int $bcId, string $next): array
    {
        $this->depth++;
        try {
            $bc = $this->load($bcId);
            $st = $this->pdo->prepare('CALL sp_AdvanceBoardLevel(?, ?)');
            $st->execute([$bcId, $next]);
            $st->closeCursor();
            $this->commissions->onLevelAdvance($bcId, $next);
            $payout = $this->payoutFor($bcId, $next);
            if ($bc !== null) {
                $this->notifyGraduated($bc, $next, $payout);
            }
            $newId = $next === 'L9' ? $this->reinsert($bcId) : null;
            return [
                'PayoutLedgerId' => $payout === null ? null : (int) $payout['Id'],
                'GrossAmount' => $payout === null ? '0.00' : (string) $payout['GrossAmount'],
                'NetAmount' => $payout === null ? '0.00' : (string) $payout['NetAmount'],
                'ReinsertedToBcId' => $newId,
            ];
        } finally {
            $this->depth--;
            $this->flushOutbox();
        }
    }

    /**
     * REQ-RI-001..006 / Domain Rules §7 via ReinsertionService (sp_ProcessReinsertion + PlacementService).
     * The placed new BC is a partner of its new uplines, so they are re-evaluated like after any placement.
     * @return int|null new BC id (null if already reinserted)
     */
    public function reinsert(int $bcId): ?int
    {
        $r = $this->reinsertions->process($bcId);
        if ($r === null) {
            return null;                              // lost a race / replay: nothing to do
        }
        $newId = $r['NewBcId'];
        $this->notifyReinserted($bcId, $newId);
        $this->flushOutbox();
        if ($r['Placement'] !== null && $r['Placement']->placementParentBcId !== null) {
            $this->onPlaced($newId);
        }
        return $newId;
    }

    /**
     * Recovery sweep: evaluate every ACTIVE BC that is due (eligible for its next level, or sitting at L9).
     * @return array{evaluated:int,advanced:int,reinserted:int,commissions_resolved:int,reinsertions_placed:int}
     */
    public function sweep(): array
    {
        $ids = $this->pdo->query(
            "SELECT Id FROM board_contribution
              WHERE Status = 'ACTIVE' AND DeletedAt IS NULL
                AND (CurrentLevel = 'L9'
                     OR TotalPartnersUnder + 1 >= fn_GetMinPartnersForLevel(CONCAT('L', CAST(SUBSTRING(CurrentLevel, 2) AS UNSIGNED) + 1)))
              ORDER BY TotalPartnersUnder ASC, Id ASC"
        )->fetchAll(PDO::FETCH_COLUMN);

        $stats = ['evaluated' => 0, 'advanced' => 0, 'reinserted' => 0,
            'commissions_resolved' => $this->commissions->resolvePending(), 'reinsertions_placed' => 0];
        foreach ($this->reinsertions->placePending() as $placedId) {      // a crash between reinsertion and placement
            $stats['reinsertions_placed']++;
            $this->onPlaced($placedId);
        }
        foreach ($ids as $id) {
            $r = $this->evaluate((int) $id);
            $stats['evaluated']++;
            $stats['advanced'] += count($r['advanced']);
            $stats['reinserted'] += count($r['reinserted']);
        }
        return $stats;
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string,mixed>|null */
    private function load(int $id): ?array
    {
        $q = $this->pdo->prepare(
            'SELECT b.Id, b.Uuid, b.PersonalIdentityId, b.CurrentLevel, b.Status, b.TotalPartnersUnder, b.ReferralCode,
                    p.FullName, p.Email
               FROM board_contribution b JOIN personal_identity p ON p.Id = b.PersonalIdentityId
              WHERE b.Id = ? AND b.DeletedAt IS NULL'
        );
        $q->execute([$id]);
        return $q->fetch() ?: null;
    }

    /** @return array{min:int,board:string} PRD §4.2 functions, read once per service instance. */
    private function level(string $level): array
    {
        if ($this->levels === null) {
            $this->levels = [];
            $rows = $this->pdo->query(
                "SELECT CONCAT('L', n) AS Level, fn_GetMinPartnersForLevel(CONCAT('L', n)) AS MinPartners, fn_GetBoardName(CONCAT('L', n)) AS BoardName
                   FROM (SELECT 1 n UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5
                         UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) t"
            )->fetchAll();
            foreach ($rows as $r) {
                $this->levels[$r['Level']] = ['min' => (int) $r['MinPartners'], 'board' => (string) $r['BoardName']];
            }
        }
        return $this->levels[$level] ?? throw new \LogicException("Unknown level $level");
    }

    /** Queue the collected notifications in one transaction (each email would otherwise be its own commit). */
    private function flushOutbox(): void
    {
        if ($this->depth > 0 || $this->outbox === []) {
            return;
        }
        $batch = $this->outbox;
        $this->outbox = [];
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            foreach ($batch as [$piId, $message, $summary]) {
                $this->notifier->queue($piId, $message, $summary);
            }
            if ($own) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<string,mixed>|null */
    private function payoutFor(int $bcId, string $level): ?array
    {
        // The BC's own payout only (a REFERRAL_BONUS_FALLBACK row it received for another BC has SourceBcId set).
        $q = $this->pdo->prepare('SELECT Id, GrossAmount, NetAmount FROM payout_ledger WHERE BoardContributionId = ? AND Level = ? AND SourceBcId IS NULL ORDER BY Id DESC LIMIT 1');
        $q->execute([$bcId, $level]);
        return $q->fetch() ?: null;
    }

    private static function isSignal(PDOException $e, string $fragment): bool
    {
        return ($e->errorInfo[0] ?? '') === '45000' && str_contains((string) ($e->errorInfo[2] ?? $e->getMessage()), $fragment);
    }

    /** @param array<string,mixed> $bc @param array<string,mixed>|null $payout */
    private function notifyGraduated(array $bc, string $level, ?array $payout): void
    {
        if (empty($bc['Email'])) {
            return;
        }
        $boardName = $this->level($level)['board'];
        $net = $payout === null ? 0.0 : (float) $payout['NetAmount'];
        $this->outbox[] = [(int) $bc['PersonalIdentityId'], new NotificationMessage(
            channel: 'email',
            to: (string) $bc['Email'],
            templateKey: 'board.graduated',
            templateData: [
                'FullName' => $bc['FullName'],
                'BoardName' => $boardName,
                'Level' => $level,
                'PayoutAmount' => $net,
                'ReferralCode' => $bc['ReferralCode'],
                'Subject' => 'You have advanced to ' . $boardName,
            ],
            subject: 'You have advanced to ' . $boardName,
            meta: ['bc_id' => (int) $bc['Id']],
        ), sprintf('Board Contribution advanced to %s (%s).', $level, $boardName)];
    }

    private function notifyReinserted(int $oldBcId, int $newBcId): void
    {
        $q = $this->pdo->prepare(
            'SELECT rl.GrossPayout, rl.FeeAmount, rl.NetPayout, rl.CycleNumber, nb.ReferralCode AS NewReferralCode,
                    p.Id AS PiId, p.FullName, p.Email
               FROM reinsertion_log rl
               JOIN board_contribution nb ON nb.Id = rl.NewBcId
               JOIN personal_identity p ON p.Id = rl.PersonalIdentityId
              WHERE rl.OldBcId = ? AND rl.NewBcId = ?'
        );
        $q->execute([$oldBcId, $newBcId]);
        $r = $q->fetch();
        if (!$r || empty($r['Email'])) {
            return;
        }
        $this->outbox[] = [(int) $r['PiId'], new NotificationMessage(
            channel: 'email',
            to: (string) $r['Email'],
            templateKey: 'reinsertion.completed',
            templateData: [
                'FullName' => $r['FullName'],
                'GrossPayout' => (float) $r['GrossPayout'],
                'ReinsertionFee' => (float) $r['FeeAmount'],
                'NetPayout' => (float) $r['NetPayout'],
                'NewCycleNumber' => (int) $r['CycleNumber'],
                'NewReferralCode' => $r['NewReferralCode'],
                'Subject' => 'Platinum completed — you have been reinserted',
            ],
            subject: 'Platinum completed — you have been reinserted',
            priority: 'high',
            meta: ['old_bc_id' => $oldBcId, 'new_bc_id' => $newBcId],
        ), 'Platinum-1 completed; net payout credited and new Bronze-3 Board Contribution created.'];
    }
}
