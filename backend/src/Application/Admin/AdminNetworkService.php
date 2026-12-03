<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

use Adashe\Application\Board\ProgressionService;
use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use PDO;
use PDOException;
use Psr\Clock\ClockInterface;

/**
 * Detailed Endpoints PRD §6 — Admin: Network & Boards (dashboard, board contributions, matrices, force-advance).
 */
final class AdminNetworkService
{
    use Transactional;

    public const LEVELS = ['L1', 'L2', 'L3', 'L4', 'L5', 'L6', 'L7', 'L8', 'L9'];
    public const BC_STATUSES = ['PENDING_PAYMENT', 'ACTIVE', 'CYCLED_OUT', 'REINSERTED', 'SUSPENDED'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
        private readonly ProgressionService $progression,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * GET /admin/dashboard — the PRD payload, plus "ActionRequired" and "RecentAuditEvents"
     * (Admin Web PRD §4 widgets: KYC pending, payouts READY, open risk claims, open incidents, last 10 audit events).
     * @return array<string,mixed>
     */
    public function dashboard(): array
    {
        $one = fn(string $sql) => $this->pdo->query($sql)->fetchColumn();
        $recent = $this->pdo->query(
            "SELECT a.Id, a.ActorType, a.ActorId, a.Action, a.EntityType, a.EntityId, a.CreatedAt,
                    CASE a.ActorType WHEN 'ADMIN' THEN au.FullName WHEN 'MEMBER' THEN pi.FullName ELSE NULL END AS ActorName
               FROM audit_log a
               LEFT JOIN admin_user au ON a.ActorType = 'ADMIN' AND au.Id = a.ActorId
               LEFT JOIN personal_identity pi ON a.ActorType = 'MEMBER' AND pi.Id = a.ActorId
              ORDER BY a.Id DESC LIMIT 10"
        )->fetchAll();

        return [
            'TotalIdentities' => (int) $one('SELECT COUNT(*) FROM personal_identity WHERE DeletedAt IS NULL'),
            'VerifiedIdentities' => (int) $one("SELECT COUNT(*) FROM personal_identity WHERE DeletedAt IS NULL AND KycStatus = 'VERIFIED'"),
            'ActiveBoardContributions' => (int) $one("SELECT COUNT(*) FROM board_contribution WHERE DeletedAt IS NULL AND Status = 'ACTIVE'"),
            'OpenMatrices' => (int) $one("SELECT COUNT(*) FROM board_matrix WHERE Status = 'OPEN'"),
            // Owed but not yet paid: CALCULATED + READY (net).
            'PendingPayouts' => (float) $one("SELECT COALESCE(SUM(NetAmount), 0) FROM payout_ledger WHERE Status IN ('CALCULATED','READY')"),
            'RiskFundBalance' => (float) $one('SELECT COALESCE((SELECT BalanceAfter FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1), 0)'),
            'OpenIncidents' => (int) $one("SELECT COUNT(*) FROM security_incident WHERE Status IN ('OPEN','INVESTIGATING')"),
            'ActionRequired' => [
                'PendingKyc' => (int) $one("SELECT COUNT(*) FROM personal_identity WHERE DeletedAt IS NULL AND KycStatus = 'PENDING'"),
                'ReadyPayouts' => (int) $one("SELECT COUNT(*) FROM payout_ledger WHERE Status = 'READY'"),
                'OpenRiskClaims' => (int) $one("SELECT COUNT(*) FROM risk_claim WHERE Status IN ('SUBMITTED','UNDER_REVIEW','APPROVED')"),
                'OpenIncidents' => (int) $one("SELECT COUNT(*) FROM security_incident WHERE Status IN ('OPEN','INVESTIGATING')"),
            ],
            'RecentAuditEvents' => array_map(fn($r) => [
                'Id' => (int) $r['Id'], 'ActorType' => $r['ActorType'], 'ActorId' => $r['ActorId'] === null ? null : (int) $r['ActorId'],
                'ActorName' => $r['ActorName'], 'Action' => $r['Action'], 'EntityType' => $r['EntityType'],
                'EntityId' => $r['EntityId'] === null ? null : (int) $r['EntityId'], 'CreatedAt' => DbTime::iso($r['CreatedAt']),
            ], $recent),
        ];
    }

    /**
     * GET /admin/board-contributions — Query: level, status, personal_identity_id (Id or Uuid), page, per_page
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function listBcs(array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $level = $q->enum('level', self::LEVELS);
        $status = $q->enum('status', self::BC_STATUSES);
        $pi = $q->string('personal_identity_id', 36);
        $search = $q->string('search', 50);
        $q->check();

        $where = ['b.DeletedAt IS NULL'];
        $args = [];
        if ($level !== null) {
            $where[] = 'b.CurrentLevel = ?';
            $args[] = $level;
        }
        if ($status !== null) {
            $where[] = 'b.Status = ?';
            $args[] = $status;
        }
        if ($pi !== null) {
            $where[] = ctype_digit($pi) ? 'p.Id = ?' : 'p.Uuid = ?';
            $args[] = ctype_digit($pi) ? (int) $pi : strtolower($pi);
        }
        if ($search !== null) {
            $where[] = '(b.ReferralCode LIKE ? OR p.FullName LIKE ?)';
            array_push($args, ListQuery::like(strtoupper($search)), ListQuery::like($search));
        }
        $w = implode(' AND ', $where);
        $from = 'FROM board_contribution b JOIN personal_identity p ON p.Id = b.PersonalIdentityId';
        $c = $this->pdo->prepare("SELECT COUNT(*) $from WHERE $w");
        $c->execute($args);
        $st = $this->pdo->prepare("SELECT b.*, p.Uuid AS PiUuid, p.FullName $from WHERE $w ORDER BY b.Id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        return ['data' => array_map([$this, 'bcRow'], $st->fetchAll()), 'meta' => ListQuery::meta($page, $per, (int) $c->fetchColumn())];
    }

    /** GET /admin/board-contributions/{uuid} — status, tree (depth 2), payouts, reinsertion, level history. @return array<string,mixed> */
    public function bcDetail(string $uuid): array
    {
        $bc = $this->findBc($uuid);
        $id = (int) $bc['Id'];
        $payouts = $this->pdo->prepare('SELECT Uuid, Level, BoardName, GrossAmount, ReinsertionFee, NetAmount, IsReferralBonus, Status, PaidAt, PaymentReference, CreatedAt
                                          FROM payout_ledger WHERE BoardContributionId = ? ORDER BY Id');
        $payouts->execute([$id]);
        $re = $this->pdo->prepare('SELECT rl.*, o.Uuid AS OldUuid, n.Uuid AS NewUuid FROM reinsertion_log rl
                                     JOIN board_contribution o ON o.Id = rl.OldBcId JOIN board_contribution n ON n.Id = rl.NewBcId
                                    WHERE rl.OldBcId = ? OR rl.NewBcId = ? ORDER BY rl.Id');
        $re->execute([$id, $id]);
        $hist = $this->pdo->prepare("SELECT Action, ActorType, ActorId, OldValues, NewValues, CreatedAt FROM audit_log
                                      WHERE EntityType = 'board_contribution' AND EntityId = ? ORDER BY Id");
        $hist->execute([$id]);

        return $this->bcRow($bc) + [
            'ContributionStatus' => $bc['ContributionStatus'],
            'ContributionAmount' => (float) $bc['ContributionAmount'],
            'HasReferred' => (bool) $bc['HasReferred'],
            'ReferralBonusPaid' => (bool) $bc['ReferralBonusPaid'],
            'Tree' => $this->tree($id, 2),
            'Payouts' => array_map(fn($p) => [
                'Uuid' => $p['Uuid'], 'Level' => $p['Level'], 'BoardName' => $p['BoardName'],
                'GrossAmount' => (float) $p['GrossAmount'], 'ReinsertionFee' => (float) $p['ReinsertionFee'], 'NetAmount' => (float) $p['NetAmount'],
                'IsReferralBonus' => (bool) $p['IsReferralBonus'], 'Status' => $p['Status'], 'PaidAt' => DbTime::iso($p['PaidAt']),
                'PaymentReference' => $p['PaymentReference'], 'CreatedAt' => DbTime::iso($p['CreatedAt']),
            ], $payouts->fetchAll()),
            'Reinsertions' => array_map(fn($r) => [
                'OldBcUuid' => $r['OldUuid'], 'NewBcUuid' => $r['NewUuid'], 'CycleNumber' => (int) $r['CycleNumber'],
                'GrossPayout' => (float) $r['GrossPayout'], 'FeeAmount' => (float) $r['FeeAmount'], 'NetPayout' => (float) $r['NetPayout'],
                'CreatedAt' => DbTime::iso($r['CreatedAt']),
            ], $re->fetchAll()),
            'History' => array_map(fn($h) => [
                'Action' => $h['Action'], 'ActorType' => $h['ActorType'], 'ActorId' => $h['ActorId'] === null ? null : (int) $h['ActorId'],
                'OldValues' => $h['OldValues'] === null ? null : json_decode((string) $h['OldValues'], true),
                'NewValues' => $h['NewValues'] === null ? null : json_decode((string) $h['NewValues'], true),
                'CreatedAt' => DbTime::iso($h['CreatedAt']),
            ], $hist->fetchAll()),
        ];
    }

    /**
     * GET /admin/matrices — Query: board_type, status, page, per_page
     * board_matrix rows are written by board splits (REQ-BP-003), which are not implemented yet: the list is
     * empty until they are (PHASE5_NOTES §6).
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function listMatrices(array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $type = $q->enum('board_type', ['Bronze', 'Silver', 'Gold', 'Platinum']);
        $status = $q->enum('status', ['OPEN', 'COMPLETED', 'SPLIT']);
        $q->check();
        $where = ['1=1'];
        $args = [];
        if ($type !== null) {
            $where[] = 'm.BoardType = ?';
            $args[] = $type;
        }
        if ($status !== null) {
            $where[] = 'm.Status = ?';
            $args[] = $status;
        }
        $w = implode(' AND ', $where);
        $c = $this->pdo->prepare("SELECT COUNT(*) FROM board_matrix m WHERE $w");
        $c->execute($args);
        $st = $this->pdo->prepare(
            "SELECT m.*, b.Uuid AS RootBcUuid, b.CurrentLevel AS RootLevel, b.TotalPartnersUnder, p.FullName AS RootMemberName
               FROM board_matrix m JOIN board_contribution b ON b.Id = m.RootBcId JOIN personal_identity p ON p.Id = b.PersonalIdentityId
              WHERE $w ORDER BY m.Id DESC LIMIT $per OFFSET " . (($page - 1) * $per)
        );
        $st->execute($args);
        return ['data' => array_map([$this, 'matrixRow'], $st->fetchAll()), 'meta' => ListQuery::meta($page, $per, (int) $c->fetchColumn())];
    }

    /** GET /admin/matrices/{uuid} — "Full matrix tree for inspection": root + log2(MatrixSize) generations. @return array<string,mixed> */
    public function matrixDetail(string $uuid): array
    {
        $q = $this->pdo->prepare(
            "SELECT m.*, b.Uuid AS RootBcUuid, b.CurrentLevel AS RootLevel, b.TotalPartnersUnder, p.FullName AS RootMemberName,
                    pm.Uuid AS ParentMatrixUuid
               FROM board_matrix m JOIN board_contribution b ON b.Id = m.RootBcId JOIN personal_identity p ON p.Id = b.PersonalIdentityId
               LEFT JOIN board_matrix pm ON pm.Id = m.ParentMatrixId
              WHERE m.Uuid = ?"
        );
        $q->execute([strtolower($uuid)]);
        $m = $q->fetch() ?: throw ApiException::notFound('Matrix not found.');
        $depth = max(1, (int) round(log((int) $m['MatrixSize'], 2)));
        return $this->matrixRow($m) + [
            'ParentMatrixUuid' => $m['ParentMatrixUuid'],
            'CompletedAt' => DbTime::iso($m['CompletedAt']),
            'Tree' => $this->tree((int) $m['RootBcId'], $depth),
        ];
    }

    /**
     * POST /admin/board-contributions/{uuid}/force-advance — { NewLevel, Reason }
     * "Manual level advance — strictly audit-logged. Only SUPER_ADMIN or NETWORK_ADMIN."
     * NewLevel must be the next level (sp_AdvanceBoardLevel allows one step at a time).
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function forceAdvance(AdminContext $admin, string $uuid, array $in, ?string $ip, ?string $ua): array
    {
        $b = new BodyInput($in);
        $new = $b->enum('NewLevel', true, array_slice(self::LEVELS, 1));
        $reason = $b->string('Reason', true, 500, 10);
        $b->check();

        $lock = $this->pdo->query("SELECT GET_LOCK('adashe.bc_placement', 10)")->fetchColumn();   // no placement runs meanwhile
        if ((int) $lock !== 1) {
            throw new ApiException(503, 'SERVICE_UNAVAILABLE', 'The network is busy; try again.');
        }
        try {
            $before = $this->findBc($uuid);
            $current = (string) $before['CurrentLevel'];
            $expected = 'L' . ((int) substr($current, 1) + 1);
            if ($before['Status'] !== 'ACTIVE') {
                throw BodyInput::rule('Only ACTIVE board contributions can be advanced (status: ' . $before['Status'] . ').', 'NewLevel');
            }
            if ($new !== $expected) {
                throw BodyInput::rule("NewLevel must be the next level ($expected); the board contribution is at $current.", 'NewLevel');
            }
            try {
                $result = $this->progression->forceAdvance((int) $before['Id'], $new);
            } catch (PDOException $e) {
                if (($e->errorInfo[0] ?? '') === '45000') {
                    throw BodyInput::rule('The board contribution cannot be advanced: ' . ($e->errorInfo[2] ?? 'rule violation') . '.', 'NewLevel');
                }
                throw $e;
            }
            $after = $this->findBc($uuid);
            $this->audit->log('ADMIN', $admin->adminUserId, 'FORCE_ADVANCED', 'board_contribution', (int) $before['Id'],
                self::auditView($before),
                self::auditView($after) + ['Reason' => $reason, 'PayoutLedgerId' => $result['PayoutLedgerId'],
                    'GrossAmount' => $result['GrossAmount'], 'NetAmount' => $result['NetAmount'], 'ReinsertedToBcId' => $result['ReinsertedToBcId']],
                $ip, $ua);
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('adashe.bc_placement')")->fetchColumn();
        }

        return $this->bcRow($after) + [
            'PreviousLevel' => $current,
            'Payout' => $result['PayoutLedgerId'] === null ? null
                : ['GrossAmount' => (float) $result['GrossAmount'], 'NetAmount' => (float) $result['NetAmount'], 'Status' => 'CALCULATED'],
            'Reason' => $reason,
        ];
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string,mixed> */
    private function findBc(string $uuid): array
    {
        $q = $this->pdo->prepare('SELECT b.*, p.Uuid AS PiUuid, p.FullName FROM board_contribution b
                                    JOIN personal_identity p ON p.Id = b.PersonalIdentityId
                                   WHERE b.Uuid = ? AND b.DeletedAt IS NULL');
        $q->execute([strtolower($uuid)]);
        return $q->fetch() ?: throw ApiException::notFound('Board Contribution not found.');
    }

    /** @param array<string,mixed> $b @return array<string,mixed> */
    private function bcRow(array $b): array
    {
        return [
            'Id' => (int) $b['Id'], 'Uuid' => $b['Uuid'], 'ReferralCode' => $b['ReferralCode'],
            'PersonalIdentityUuid' => $b['PiUuid'], 'MemberName' => $b['FullName'],
            'CycleNumber' => (int) $b['CycleNumber'], 'CurrentLevel' => $b['CurrentLevel'], 'BoardName' => $b['BoardName'],
            'Status' => $b['Status'], 'TotalPartnersUnder' => (int) $b['TotalPartnersUnder'], 'CreatedAt' => DbTime::iso($b['CreatedAt']),
        ];
    }

    /** @param array<string,mixed> $m @return array<string,mixed> */
    private function matrixRow(array $m): array
    {
        return [
            'Id' => (int) $m['Id'], 'Uuid' => $m['Uuid'], 'BoardType' => $m['BoardType'], 'MatrixSize' => (int) $m['MatrixSize'],
            'Status' => $m['Status'], 'RootBcUuid' => $m['RootBcUuid'], 'RootMemberName' => $m['RootMemberName'],
            'RootLevel' => $m['RootLevel'], 'TotalPartnersUnder' => (int) $m['TotalPartnersUnder'], 'CreatedAt' => DbTime::iso($m['CreatedAt']),
        ];
    }

    /** @param array<string,mixed> $b @return array<string,mixed> */
    private static function auditView(array $b): array
    {
        return ['CurrentLevel' => $b['CurrentLevel'], 'BoardName' => $b['BoardName'], 'Status' => $b['Status'],
            'TotalPartnersUnder' => (int) $b['TotalPartnersUnder'], 'ReferralBonusPaid' => (int) $b['ReferralBonusPaid']];
    }

    /**
     * Binary downline of $rootId, $depth generations, as nested { Uuid, ReferralCode, MemberName, CurrentLevel, Status, Children[] }.
     * @return array<string,mixed>
     */
    public function tree(int $rootId, int $depth): array
    {
        $st = $this->pdo->prepare(
            'WITH RECURSIVE t (Id, Gen) AS (
                 SELECT Id, 0 FROM board_contribution WHERE Id = ?
                 UNION ALL
                 SELECT b.Id, t.Gen + 1 FROM board_contribution b JOIN t ON b.UplineBcId = t.Id WHERE t.Gen < ?
             )
             SELECT b.Id, b.Uuid, b.ReferralCode, b.CurrentLevel, b.BoardName, b.Status, b.TotalPartnersUnder,
                    b.LeftChildBcId, b.RightChildBcId, p.FullName
               FROM t JOIN board_contribution b ON b.Id = t.Id JOIN personal_identity p ON p.Id = b.PersonalIdentityId'
        );
        $st->execute([$rootId, $depth]);
        $nodes = [];
        foreach ($st->fetchAll() as $r) {
            $nodes[(int) $r['Id']] = $r;
        }
        $build = function (int $id) use (&$build, $nodes): array {
            $r = $nodes[$id];
            $children = [];
            foreach ([$r['LeftChildBcId'], $r['RightChildBcId']] as $c) {
                if ($c !== null && isset($nodes[(int) $c])) {
                    $children[] = $build((int) $c);
                }
            }
            return ['Uuid' => $r['Uuid'], 'ReferralCode' => $r['ReferralCode'], 'MemberName' => $r['FullName'],
                'CurrentLevel' => $r['CurrentLevel'], 'BoardName' => $r['BoardName'], 'Status' => $r['Status'],
                'TotalPartnersUnder' => (int) $r['TotalPartnersUnder'], 'Children' => $children];
        };
        return isset($nodes[$rootId]) ? $build($rootId) : [];
    }
}
