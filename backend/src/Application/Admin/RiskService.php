<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use PDO;
use PDOException;
use Psr\Clock\ClockInterface;

/**
 * Detailed Endpoints PRD §8 — Risk fund + risk claims.
 *
 * Every risk_fund_ledger write happens under one MySQL named lock ('adashe.risk_fund'), so BalanceAfter is
 * always the previous balance ± this movement and the new row can be identified safely.
 * Claim workflow (Admin Web PRD §8): SUBMITTED → UNDER_REVIEW → APPROVED | REJECTED, APPROVED → PAID.
 * PAID writes an OUTFLOW to the fund (cannot go below zero).
 */
final class RiskService
{
    use Transactional;

    public const CLAIM_STATUSES = ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED', 'REJECTED', 'PAID'];
    /** risk_fund_ledger.Category values that a claim can be paid under (schema CHECK minus the inflow categories). */
    public const OUTFLOW_CATEGORIES = ['MEMBER_DEFAULT', 'DEATH', 'FRAUD', 'LEGAL', 'SECURITY', 'DISASTER'];
    private const TRANSITIONS = [
        'SUBMITTED' => ['UNDER_REVIEW'],
        'UNDER_REVIEW' => ['APPROVED', 'REJECTED'],
        'APPROVED' => ['PAID'],
        'REJECTED' => [],
        'PAID' => [],
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /** GET /admin/risk-fund @return array<string,mixed> */
    public function fund(): array
    {
        $t = $this->pdo->query("SELECT COALESCE(SUM(CASE WHEN Type='INFLOW' THEN Amount END), 0) AS TotalInflow,
                                       COALESCE(SUM(CASE WHEN Type='OUTFLOW' THEN Amount END), 0) AS TotalOutflow
                                  FROM risk_fund_ledger")->fetch();
        $recent = $this->pdo->query(
            'SELECT l.*, c.Uuid AS ClaimUuid, a.FullName AS ApprovedByName FROM risk_fund_ledger l
               LEFT JOIN risk_claim c ON c.Id = l.RelatedClaimId LEFT JOIN admin_user a ON a.Id = l.ApprovedBy
              ORDER BY l.Id DESC LIMIT 20'
        )->fetchAll();
        return [
            'CurrentBalance' => $this->balance(),
            'TotalInflow' => (float) $t['TotalInflow'],
            'TotalOutflow' => (float) $t['TotalOutflow'],
            'RecentMovements' => array_map(fn($r) => [
                'Uuid' => $r['Uuid'], 'Type' => $r['Type'], 'Category' => $r['Category'], 'Amount' => (float) $r['Amount'],
                'BalanceAfter' => (float) $r['BalanceAfter'], 'Description' => $r['Description'], 'RelatedClaimUuid' => $r['ClaimUuid'],
                'ApprovedBy' => $r['ApprovedByName'], 'CreatedAt' => DbTime::iso($r['CreatedAt']),
            ], $recent),
        ];
    }

    /**
     * POST /admin/risk-fund/allocate — { Amount, Description } → sp_AllocateSurplusToRiskFund (INFLOW SURPLUS_ALLOCATION).
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function allocate(AdminContext $admin, array $in, ?string $ip, ?string $ua): array
    {
        $b = new BodyInput($in);
        $amount = $b->money('Amount', true);
        $description = $b->string('Description', true, 255, 3);
        $b->check();

        return $this->underFundLock(function () use ($admin, $amount, $description, $ip, $ua): array {
            try {
                $st = $this->pdo->prepare('CALL sp_AllocateSurplusToRiskFund(?, ?)');
                $st->execute([$amount, $description]);
                $st->closeCursor();
            } catch (PDOException $e) {
                if (($e->errorInfo[0] ?? '') === '45000') {
                    throw BodyInput::rule((string) ($e->errorInfo[2] ?? 'Allocation refused.'), 'Amount');
                }
                throw $e;
            }
            $row = $this->pdo->query('SELECT * FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1')->fetch();   // ours: written under the lock
            $this->pdo->prepare('UPDATE risk_fund_ledger SET ApprovedBy = ? WHERE Id = ?')->execute([$admin->adminUserId, $row['Id']]);
            $this->audit->log('ADMIN', $admin->adminUserId, 'RISK_FUND_ALLOCATION_RECORDED', 'risk_fund_ledger', (int) $row['Id'], null,
                ['Amount' => $amount, 'BalanceAfter' => $row['BalanceAfter'], 'Description' => $description], $ip, $ua);
            return ['Uuid' => $row['Uuid'], 'Type' => 'INFLOW', 'Category' => $row['Category'], 'Amount' => (float) $row['Amount'],
                'BalanceAfter' => (float) $row['BalanceAfter'], 'Description' => $row['Description'], 'CreatedAt' => DbTime::iso($row['CreatedAt'])];
        });
    }

    /**
     * GET /admin/risk-claims — Query: status, page, per_page
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function claims(array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $status = $q->enum('status', self::CLAIM_STATUSES);
        $q->check();
        $w = $status === null ? '1=1' : 'c.Status = ?';
        $args = $status === null ? [] : [$status];
        $cnt = $this->pdo->prepare("SELECT COUNT(*) FROM risk_claim c WHERE $w");
        $cnt->execute($args);
        $st = $this->pdo->prepare($this->claimSql() . " WHERE $w ORDER BY c.Id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        return ['data' => array_map([$this, 'claimView'], $st->fetchAll()), 'meta' => ListQuery::meta($page, $per, (int) $cnt->fetchColumn())];
    }

    /**
     * PATCH /admin/risk-claims/{uuid} — { Status, AmountApproved (required for APPROVED), Notes }
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function updateClaim(AdminContext $admin, string $uuid, array $in, ?string $ip, ?string $ua): array
    {
        $b = new BodyInput($in);
        $status = $b->enum('Status', true, ['UNDER_REVIEW', 'APPROVED', 'REJECTED', 'PAID']);
        $amount = $b->money('AmountApproved', $status === 'APPROVED');
        $notes = $b->string('Notes', $status === 'REJECTED', 255, $status === 'REJECTED' ? 3 : 1);
        $b->check();

        $work = function () use ($admin, $uuid, $status, $amount, $notes, $ip, $ua): void {
            $this->transaction(function () use ($admin, $uuid, $status, $amount, $notes, $ip, $ua): void {
                $q = $this->pdo->prepare('SELECT * FROM risk_claim WHERE Uuid = ? FOR UPDATE');
                $q->execute([strtolower($uuid)]);
                $c = $q->fetch() ?: throw ApiException::notFound('Risk claim not found.');
                $from = (string) $c['Status'];
                if (!in_array($status, self::TRANSITIONS[$from] ?? [], true)) {
                    throw BodyInput::rule("A risk claim cannot move from $from to $status.");
                }
                $now = $this->now();
                $set = ['Status = ?'];
                $args = [$status];
                if ($notes !== null) {
                    $set[] = 'Notes = ?';
                    $args[] = $notes;
                }
                if ($status === 'APPROVED') {
                    if ((float) $amount > (float) $c['AmountRequested']) {
                        throw BodyInput::rule('AmountApproved cannot exceed AmountRequested (' . $c['AmountRequested'] . ').', 'AmountApproved');
                    }
                    $set[] = 'AmountApproved = ?';
                    $args[] = $amount;
                }
                if (in_array($status, ['APPROVED', 'REJECTED'], true)) {
                    array_push($set, 'ReviewedBy = ?', 'ReviewedAt = ?');
                    array_push($args, $admin->adminUserId, $now);
                }
                $ledgerId = null;
                if ($status === 'PAID') {
                    if (!in_array($c['Category'], self::OUTFLOW_CATEGORIES, true)) {
                        throw BodyInput::rule('Claim category ' . $c['Category'] . ' is not a risk-fund outflow category ('
                            . implode(', ', self::OUTFLOW_CATEGORIES) . ').', 'Category');
                    }
                    $pay = (string) $c['AmountApproved'];
                    $balance = (string) $this->pdo->query('SELECT COALESCE((SELECT BalanceAfter FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1 FOR UPDATE), 0.00)')->fetchColumn();
                    $after = (string) $this->pdo->query('SELECT CAST(' . $this->pdo->quote($balance) . ' AS DECIMAL(15,2)) - CAST(' . $this->pdo->quote($pay) . ' AS DECIMAL(15,2))')->fetchColumn();
                    if ((float) $after < 0) {
                        throw BodyInput::rule("The risk fund balance ($balance) is lower than the approved amount ($pay).", 'AmountApproved');
                    }
                    $this->pdo->prepare("INSERT INTO risk_fund_ledger (Uuid, Type, Category, Amount, BalanceAfter, RelatedClaimId, Description, ApprovedBy, CreatedAt)
                                         VALUES (UUID(), 'OUTFLOW', ?, ?, ?, ?, ?, ?, ?)")
                        ->execute([$c['Category'], $pay, $after, $c['Id'], 'Risk claim ' . $c['Uuid'], $admin->adminUserId, $now]);
                    $ledgerId = (int) $this->pdo->lastInsertId();
                }
                $args[] = $c['Id'];
                $this->pdo->prepare('UPDATE risk_claim SET ' . implode(', ', $set) . ' WHERE Id = ?')->execute($args);
                $this->audit->log('ADMIN', $admin->adminUserId, 'RISK_CLAIM_' . $status, 'risk_claim', (int) $c['Id'],
                    ['Status' => $from, 'AmountApproved' => $c['AmountApproved']],
                    ['Status' => $status, 'AmountApproved' => $status === 'APPROVED' ? $amount : $c['AmountApproved'], 'Notes' => $notes, 'RiskFundLedgerId' => $ledgerId],
                    $ip, $ua);
            });
        };
        $status === 'PAID' ? $this->underFundLock($work) : $work();

        $st = $this->pdo->prepare($this->claimSql() . ' WHERE c.Uuid = ?');
        $st->execute([strtolower($uuid)]);
        return $this->claimView($st->fetch());
    }

    // ---------------------------------------------------------------- helpers

    public function balance(): float
    {
        return (float) $this->pdo->query('SELECT COALESCE((SELECT BalanceAfter FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1), 0)')->fetchColumn();
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function underFundLock(callable $fn): mixed
    {
        if ((int) $this->pdo->query("SELECT GET_LOCK('adashe.risk_fund', 10)")->fetchColumn() !== 1) {
            throw new ApiException(503, 'SERVICE_UNAVAILABLE', 'The risk fund is busy; try again.');
        }
        try {
            return $fn();
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('adashe.risk_fund')")->fetchColumn();
        }
    }

    private function claimSql(): string
    {
        return 'SELECT c.*, p.Uuid AS PiUuid, p.FullName AS MemberName, a.FullName AS ReviewedByName
                  FROM risk_claim c LEFT JOIN personal_identity p ON p.Id = c.PersonalIdentityId LEFT JOIN admin_user a ON a.Id = c.ReviewedBy';
    }

    /** @param array<string,mixed> $c @return array<string,mixed> */
    private function claimView(array $c): array
    {
        return [
            'Uuid' => $c['Uuid'], 'PersonalIdentityUuid' => $c['PiUuid'], 'MemberName' => $c['MemberName'],
            'Category' => $c['Category'], 'AmountRequested' => (float) $c['AmountRequested'],
            'AmountApproved' => $c['AmountApproved'] === null ? null : (float) $c['AmountApproved'],
            'Status' => $c['Status'], 'Description' => $c['Description'], 'Notes' => $c['Notes'],
            'ReviewedBy' => $c['ReviewedByName'], 'ReviewedAt' => DbTime::iso($c['ReviewedAt']),
            'CreatedAt' => DbTime::iso($c['CreatedAt']), 'UpdatedAt' => DbTime::iso($c['UpdatedAt']),
        ];
    }
}
