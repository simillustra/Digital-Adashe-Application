<?php
declare(strict_types=1);

namespace Adashe\Application\Member;

use Adashe\Application\Admin\ListQuery;
use Adashe\Application\Admin\Transactional;
use Adashe\Application\Auth\AuthContext;
use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Persistence\BoardContributionRepository;
use PDO;
use Psr\Clock\ClockInterface;

/**
 * Phase 7 (additive to api-v1.0) — member read endpoints of the Detailed Endpoints PRD §3–§4 that no earlier phase
 * delivered (PHASE5_NOTES "Member read endpoints"), plus marking notifications read.
 * Every query is scoped to the authenticated member: another member's BC answers exactly like a missing one (404).
 * Nothing here computes money: amounts are read from payout_ledger / wallet_transaction / personal_identity as stored.
 */
final class MemberReadService
{
    use Transactional;

    public const TRANSACTION_TYPES = ['PAYOUT_CREDIT', 'WITHDRAWAL', 'BENEFIT_DEBIT', 'ADJUSTMENT'];   // Schema PRD wallet_transaction.Type
    public const PAYOUT_STATUSES = ['CALCULATED', 'READY', 'PAID', 'FAILED'];                        // Schema PRD payout_ledger.Status
    public const TREE_DEPTH_DEFAULT = 2;   // Detailed Endpoints PRD §4: depth=2 (default 2, max 4)
    public const TREE_DEPTH_MAX = 4;

    public function __construct(
        private readonly PDO $pdo,
        private readonly BoardContributionRepository $bcs,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    // ================================================================ wallet

    /** GET /me/wallet. TotalCredited = sum of credits; TotalWithdrawn = sum of debits (as a positive number). @return array<string,mixed> */
    public function wallet(AuthContext $auth): array
    {
        $q = $this->pdo->prepare(
            'SELECT p.WalletBalance,
                    (SELECT COALESCE(SUM(Amount), 0) FROM wallet_transaction WHERE PersonalIdentityId = p.Id AND Amount > 0) AS Credited,
                    (SELECT COALESCE(-SUM(Amount), 0) FROM wallet_transaction WHERE PersonalIdentityId = p.Id AND Amount < 0) AS Debited
               FROM personal_identity p WHERE p.Id = ?'
        );
        $q->execute([$auth->personalIdentityId]);
        $r = $q->fetch() ?: throw ApiException::unauthenticated();
        return ['Balance' => (float) $r['WalletBalance'], 'Currency' => 'NGN',
            'TotalCredited' => (float) $r['Credited'], 'TotalWithdrawn' => (float) $r['Debited']];
    }

    /**
     * GET /me/wallet/transactions — Query: type, page, per_page (newest first).
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function transactions(AuthContext $auth, array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $type = $q->enum('type', self::TRANSACTION_TYPES);
        $q->check();
        $where = 'w.PersonalIdentityId = ?' . ($type !== null ? ' AND w.Type = ?' : '');
        $args = $type !== null ? [$auth->personalIdentityId, $type] : [$auth->personalIdentityId];
        $rows = $this->page("SELECT w.Uuid, w.Type, w.Amount, w.BalanceAfter, w.Reference, w.Description, w.CreatedAt,
                                    b.Uuid AS BcUuid
                               FROM wallet_transaction w LEFT JOIN board_contribution b ON b.Id = w.RelatedBcId
                              WHERE $where ORDER BY w.Id DESC", "SELECT COUNT(*) FROM wallet_transaction w WHERE $where", $args, $page, $per);
        return ['data' => array_map(fn(array $r) => [
            'Uuid' => $r['Uuid'],
            'Type' => $r['Type'],
            'Amount' => (float) $r['Amount'],
            'BalanceAfter' => (float) $r['BalanceAfter'],
            'Reference' => $r['Reference'],
            'Description' => $r['Description'],
            'BoardContributionUuid' => $r['BcUuid'],
            'CreatedAt' => DbTime::iso($r['CreatedAt']),
        ], $rows['rows']), 'meta' => ListQuery::meta($page, $per, $rows['total'])];
    }

    // ================================================================ payouts

    /**
     * GET /me/payouts — Query: status, page, per_page (newest first).
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function payouts(AuthContext $auth, array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $status = $q->enum('status', self::PAYOUT_STATUSES);
        $q->check();
        $where = 'pl.PersonalIdentityId = ?' . ($status !== null ? ' AND pl.Status = ?' : '');
        $args = $status !== null ? [$auth->personalIdentityId, $status] : [$auth->personalIdentityId];
        $rows = $this->page("SELECT pl.*, b.Uuid AS BcUuid FROM payout_ledger pl JOIN board_contribution b ON b.Id = pl.BoardContributionId
                              WHERE $where ORDER BY pl.Id DESC", "SELECT COUNT(*) FROM payout_ledger pl WHERE $where", $args, $page, $per);
        return ['data' => array_map([self::class, 'payoutView'], $rows['rows']), 'meta' => ListQuery::meta($page, $per, $rows['total'])];
    }

    // ================================================================ notifications

    /**
     * GET /me/notifications — Query: unread_only, page, per_page (newest first). meta.unread = unread count (bell badge).
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function notifications(AuthContext $auth, array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $unreadOnly = $q->bool('unread_only') ?? false;
        $q->check();
        $where = 'PersonalIdentityId = ?' . ($unreadOnly ? ' AND IsRead = 0' : '');
        $rows = $this->page("SELECT Id, Channel, TemplateKey, Title, Body, IsRead, CreatedAt FROM notification WHERE $where ORDER BY Id DESC",
            "SELECT COUNT(*) FROM notification WHERE $where", [$auth->personalIdentityId], $page, $per);
        $unread = $this->pdo->prepare('SELECT COUNT(*) FROM notification WHERE PersonalIdentityId = ? AND IsRead = 0');
        $unread->execute([$auth->personalIdentityId]);
        return [
            'data' => array_map(fn(array $n) => [
                'Id' => (int) $n['Id'],
                'Channel' => $n['Channel'],
                'TemplateKey' => $n['TemplateKey'],
                'Title' => $n['Title'],
                'Body' => $n['Body'],
                'IsRead' => (bool) $n['IsRead'],
                'CreatedAt' => DbTime::iso($n['CreatedAt']),
            ], $rows['rows']),
            'meta' => ListQuery::meta($page, $per, $rows['total']) + ['unread' => (int) $unread->fetchColumn()],
        ];
    }

    /** POST /me/notifications/{id}/read — idempotent; audited when it changes. @return array{Id:int,IsRead:bool} */
    public function markRead(AuthContext $auth, int $id, ?string $ip, ?string $userAgent): array
    {
        $this->transaction(function () use ($auth, $id, $ip, $userAgent): void {
            $q = $this->pdo->prepare('SELECT IsRead FROM notification WHERE Id = ? AND PersonalIdentityId = ? FOR UPDATE');
            $q->execute([$id, $auth->personalIdentityId]);
            $isRead = $q->fetchColumn();
            if ($isRead === false) {
                throw ApiException::notFound('Notification not found.');   // missing or another member's
            }
            if ((int) $isRead === 0) {
                $this->pdo->prepare('UPDATE notification SET IsRead = 1, UpdatedAt = ? WHERE Id = ?')->execute([$this->now(), $id]);
                $this->audit->log('MEMBER', $auth->personalIdentityId, 'NOTIFICATION_READ', 'notification', $id,
                    ['IsRead' => false], ['IsRead' => true], $ip, $userAgent);
            }
        });
        return ['Id' => $id, 'IsRead' => true];
    }

    /** POST /me/notifications/read-all (Web PRD §7.8 "mark all read"). @return array{Updated:int} */
    public function markAllRead(AuthContext $auth, ?string $ip, ?string $userAgent): array
    {
        return $this->transaction(function () use ($auth, $ip, $userAgent): array {
            $st = $this->pdo->prepare('UPDATE notification SET IsRead = 1, UpdatedAt = ? WHERE PersonalIdentityId = ? AND IsRead = 0');
            $st->execute([$this->now(), $auth->personalIdentityId]);
            $n = $st->rowCount();
            if ($n > 0) {
                $this->audit->log('MEMBER', $auth->personalIdentityId, 'NOTIFICATIONS_READ_ALL', 'personal_identity', $auth->personalIdentityId,
                    null, ['Updated' => $n], $ip, $userAgent);
            }
            return ['Updated' => $n];
        });
    }

    // ================================================================ board contribution: tree / history / referrals

    /**
     * GET /board-contributions/{uuid}/tree?depth=n — the binary downline under one of the member's BCs.
     * Nodes: the PRD's Uuid, ReferralCode, CurrentLevel, Children, plus (additive) MemberName, BoardName, Status,
     * ContributionStatus, ReinsertionStatus, TotalPartnersUnder, Side (LEFT|RIGHT, null for the root) and IsYou
     * (the node belongs to the caller — "highlight current user", Web PRD §6.2).
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public function tree(AuthContext $auth, string $uuid, array $query): array
    {
        $q = new ListQuery($query);
        $depth = $q->int('depth', self::TREE_DEPTH_DEFAULT, 1, self::TREE_DEPTH_MAX);
        $q->check();
        $root = $this->ownedOr404($auth, $uuid);

        $st = $this->pdo->prepare(
            'WITH RECURSIVE t (Id, Gen) AS (
                 SELECT Id, 0 FROM board_contribution WHERE Id = ?
                 UNION ALL
                 SELECT b.Id, t.Gen + 1 FROM board_contribution b JOIN t ON b.UplineBcId = t.Id WHERE t.Gen < ? AND b.DeletedAt IS NULL
             )
             SELECT b.Id, b.Uuid, b.ReferralCode, b.CurrentLevel, b.BoardName, b.Status, b.ContributionStatus, b.TotalPartnersUnder,
                    b.PersonalIdentityId, b.LeftChildBcId, b.RightChildBcId, p.FullName, v.ReinsertionStatus
               FROM t JOIN board_contribution b ON b.Id = t.Id
               JOIN personal_identity p ON p.Id = b.PersonalIdentityId
               JOIN v_board_contribution_status v ON v.BoardContributionId = b.Id'
        );
        $st->execute([(int) $root['Id'], $depth]);
        $nodes = [];
        foreach ($st->fetchAll() as $r) {
            $nodes[(int) $r['Id']] = $r;
        }
        $me = $auth->personalIdentityId;
        $build = function (int $id, ?string $side) use (&$build, $nodes, $me): array {
            $r = $nodes[$id];
            $children = [];
            foreach (['LEFT' => $r['LeftChildBcId'], 'RIGHT' => $r['RightChildBcId']] as $s => $c) {
                if ($c !== null && isset($nodes[(int) $c])) {
                    $children[] = $build((int) $c, $s);
                }
            }
            return [
                'Uuid' => $r['Uuid'],
                'ReferralCode' => $r['ReferralCode'],
                'CurrentLevel' => $r['CurrentLevel'],
                'MemberName' => $r['FullName'],
                'BoardName' => $r['BoardName'],
                'Status' => $r['Status'],
                'ContributionStatus' => $r['ContributionStatus'],
                'ReinsertionStatus' => $r['ReinsertionStatus'],
                'TotalPartnersUnder' => (int) $r['TotalPartnersUnder'],
                'Side' => $side,
                'IsYou' => (int) $r['PersonalIdentityId'] === $me,
                'Children' => $children,
            ];
        };
        return $build((int) $root['Id'], null);
    }

    /**
     * GET /board-contributions/{uuid}/history — oldest first. Events: CREATED, LEVEL_ADVANCED {From, To},
     * PAYOUT_CALCULATED / PAYOUT_PAID {Level, GrossAmount, ReinsertionFee, NetAmount, PayoutUuid}, REINSERTED {ReinsertedToBcUuid}.
     * Sources: board_contribution, audit_log LEVEL_ADVANCED (written by sp_AdvanceBoardLevel), payout_ledger, reinsertion_log.
     * @return list<array<string,mixed>>
     */
    public function history(AuthContext $auth, string $uuid): array
    {
        $bc = $this->ownedOr404($auth, $uuid);
        $id = (int) $bc['Id'];
        $events = [];
        $add = function (string $event, ?string $at, int $order, array $fields, ?string $sortAt = null) use (&$events): void {
            if ($at !== null) {
                $events[] = ['sort' => [$sortAt ?? $at, $order, count($events)], 'row' => ['Event' => $event, 'At' => DbTime::iso($at)] + $fields];
            }
        };
        $add('CREATED', $bc['CreatedAt'], 0, ['Level' => 'L1']);

        $adv = $this->pdo->prepare("SELECT OldValues, NewValues, CreatedAt FROM audit_log
                                     WHERE EntityType = 'board_contribution' AND EntityId = ? AND Action = 'LEVEL_ADVANCED' ORDER BY Id");
        $adv->execute([$id]);
        $createdBy = [];   // payout_ledger.Id => time of the LEVEL_ADVANCED that created it (the procedure inserts the row first)
        foreach ($adv->fetchAll() as $a) {
            $old = json_decode((string) $a['OldValues'], true) ?: [];
            $new = json_decode((string) $a['NewValues'], true) ?: [];
            $add('LEVEL_ADVANCED', $a['CreatedAt'], 1, ['From' => $old['Level'] ?? null, 'To' => $new['Level'] ?? null]);
            if (isset($new['PayoutLedgerId'])) {
                $createdBy[(int) $new['PayoutLedgerId']] = $a['CreatedAt'];
            }
        }

        $pay = $this->pdo->prepare('SELECT * FROM payout_ledger WHERE BoardContributionId = ? ORDER BY Id');
        $pay->execute([$id]);
        foreach ($pay->fetchAll() as $p) {
            $money = ['Level' => $p['Level'], 'GrossAmount' => (float) $p['GrossAmount'], 'ReinsertionFee' => (float) $p['ReinsertionFee'],
                'NetAmount' => (float) $p['NetAmount'], 'IsReferralBonus' => (bool) $p['IsReferralBonus'], 'PayoutUuid' => $p['Uuid']];
            // shown right after the level change that created it (same transaction, a few ms apart)
            $add('PAYOUT_CALCULATED', $p['CreatedAt'], 2, $money, max((string) $p['CreatedAt'], (string) ($createdBy[(int) $p['Id']] ?? '')));
            if ($p['Status'] === 'PAID') {
                $add('PAYOUT_PAID', $p['PaidAt'], 3, $money);
            }
        }

        $re = $this->pdo->prepare('SELECT rl.CreatedAt, n.Uuid AS NewUuid FROM reinsertion_log rl JOIN board_contribution n ON n.Id = rl.NewBcId
                                    WHERE rl.OldBcId = ?');
        $re->execute([$id]);
        foreach ($re->fetchAll() as $r) {
            $add('REINSERTED', $r['CreatedAt'], 4, ['ReinsertedToBcUuid' => $r['NewUuid']]);
        }

        usort($events, fn(array $a, array $b) => $a['sort'] <=> $b['sort']);
        return array_column($events, 'row');
    }

    /**
     * GET /board-contributions/{uuid}/referrals — members who joined with this BC's referral code (oldest first).
     * Items carry the PRD fields; BonusAmount / BonusPaid are the referral_event columns as stored (their lifecycle is
     * open question Q2 — see PHASE4_NOTES). The bonus actually earned is ONE L2 payout of 1250 per BC, only if
     * HasReferred = 1: meta.referral_bonus reports that payout row (null until it exists).
     * @return array{data:list<array<string,mixed>>,meta:array<string,mixed>}
     */
    public function referrals(AuthContext $auth, string $uuid): array
    {
        $bc = $this->ownedOr404($auth, $uuid);
        $st = $this->pdo->prepare(
            'SELECT re.BonusAmount, re.BonusPaid, re.CreatedAt, b.Uuid, b.CurrentLevel, b.BoardName, p.FullName
               FROM referral_event re JOIN board_contribution b ON b.Id = re.ReferredBcId
               JOIN personal_identity p ON p.Id = b.PersonalIdentityId
              WHERE re.ReferrerBcId = ? ORDER BY re.Id'
        );
        $st->execute([(int) $bc['Id']]);
        $rows = $st->fetchAll();

        $bonus = $this->pdo->prepare('SELECT * FROM payout_ledger WHERE BoardContributionId = ? AND IsReferralBonus = 1 AND SourceBcId IS NULL ORDER BY Id LIMIT 1');
        $bonus->execute([(int) $bc['Id']]);
        $b = $bonus->fetch();

        return [
            'data' => array_map(fn(array $r) => [
                'ReferredBcUuid' => $r['Uuid'],
                'ReferredMemberName' => $r['FullName'],
                'ReferredCurrentLevel' => $r['CurrentLevel'],
                'ReferredBoardName' => $r['BoardName'],
                'BonusAmount' => (float) $r['BonusAmount'],
                'BonusPaid' => (bool) $r['BonusPaid'],
                'CreatedAt' => DbTime::iso($r['CreatedAt']),
            ], $rows),
            'meta' => [
                'total' => count($rows),
                'has_referred' => (bool) $bc['HasReferred'],
                'referral_bonus' => $b === false ? null : self::payoutView($b + ['BcUuid' => $bc['Uuid']]),
            ],
        ];
    }

    // ================================================================ helpers

    /** @param array<string,mixed> $p @return array<string,mixed> */
    private static function payoutView(array $p): array
    {
        return [
            'Uuid' => $p['Uuid'],
            'Level' => $p['Level'],
            'BoardName' => $p['BoardName'],
            'GrossAmount' => (float) $p['GrossAmount'],
            'ReinsertionFee' => (float) $p['ReinsertionFee'],
            'NetAmount' => (float) $p['NetAmount'],
            'IsReferralBonus' => (bool) $p['IsReferralBonus'],
            'Status' => $p['Status'],
            'PaidAt' => DbTime::iso($p['PaidAt']),
            'BoardContributionUuid' => $p['BcUuid'],
            'CreatedAt' => DbTime::iso($p['CreatedAt']),
        ];
    }

    /** @return array<string,mixed> */
    private function ownedOr404(AuthContext $auth, string $uuid): array
    {
        $bc = preg_match('/^[0-9a-fA-F-]{36}$/', $uuid) ? $this->bcs->findByUuid(strtolower($uuid)) : null;
        if ($bc === null || (int) $bc['PersonalIdentityId'] !== $auth->personalIdentityId) {
            throw ApiException::notFound('Board Contribution not found.');   // same answer as BoardContributionService
        }
        return $bc;
    }

    /**
     * @param list<mixed> $args
     * @return array{rows:list<array<string,mixed>>,total:int}
     */
    private function page(string $sql, string $countSql, array $args, int $page, int $per): array
    {
        $c = $this->pdo->prepare($countSql);
        $c->execute($args);
        $st = $this->pdo->prepare($sql . ' LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per));
        $st->execute($args);
        return ['rows' => $st->fetchAll(), 'total' => (int) $c->fetchColumn()];
    }
}
