<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use PDO;

/**
 * GET /admin/reports/{type} — type = contributions | payouts | reinsertions | referrals | risk | security
 * Query: from, to (ISO dates, inclusive), format=json|csv. Detailed Endpoints PRD §7; Admin Web PRD §7.3.
 *
 * Permission per type (PHASE5_NOTES §3): finance reports report.finance (CEO, TREASURER, SUPER_ADMIN),
 * risk report.risk (+ RISK_MANAGER), security report.security (CEO, SUPER_ADMIN).
 * At most 50 000 rows per report; Summary totals are always computed over the whole range.
 */
final class ReportService
{
    public const TYPES = [
        'contributions' => 'report.finance',
        'payouts' => 'report.finance',
        'reinsertions' => 'report.finance',
        'referrals' => 'report.finance',
        'risk' => 'report.risk',
        'security' => 'report.security',
    ];
    private const MAX_ROWS = 50000;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string,mixed> $query
     * @return array{Type:string,Format:string,From:?string,To:?string,Summary:array<string,mixed>,Columns:list<string>,Rows:list<array<string,mixed>>}
     */
    public function run(AdminContext $admin, string $type, array $query): array
    {
        $permission = self::TYPES[$type] ?? throw ApiException::notFound('Unknown report type. Use one of: ' . implode(', ', array_keys(self::TYPES)) . '.');
        if (!$admin->can($permission)) {
            throw ApiException::forbidden('Your role is not allowed to view this report.');
        }
        $q = new ListQuery($query);
        $format = $q->enum('format', ['json', 'csv']) ?? 'json';
        $from = $q->date('from');
        $to = $q->date('to', true);
        $q->check();

        [$sql, $summarySql, $map] = $this->definition($type);
        $where = [];
        $args = [];
        if ($from !== null) {
            $where[] = 'x.CreatedAt >= ?';
            $args[] = $from;
        }
        if ($to !== null) {
            $where[] = 'x.CreatedAt <= ?';
            $args[] = $to;
        }
        $w = $where === [] ? '1=1' : implode(' AND ', $where);
        $st = $this->pdo->prepare("$sql WHERE $w ORDER BY x.Id LIMIT " . self::MAX_ROWS);
        $st->execute($args);
        $rows = array_map($map, $st->fetchAll());
        $sum = $this->pdo->prepare("$summarySql WHERE $w");
        $sum->execute($args);
        $summary = array_map(fn($v) => is_numeric($v) ? (str_contains((string) $v, '.') ? (float) $v : (int) $v) : $v, $sum->fetch() ?: []);

        return [
            'Type' => $type, 'Format' => $format,
            'From' => $from === null ? null : substr($from, 0, 10), 'To' => $to === null ? null : substr($to, 0, 10),
            'Summary' => $summary,
            'Columns' => $rows === [] ? [] : array_keys($rows[0]),
            'Rows' => $rows,
        ];
    }

    /** @return array{0:string,1:string,2:callable(array<string,mixed>):array<string,mixed>} */
    private function definition(string $type): array
    {
        $iso = fn($v) => DbTime::iso($v);
        return match ($type) {
            'contributions' => [
                'SELECT x.*, b.Uuid AS BcUuid, b.ReferralCode, p.FullName FROM contribution_payment x
                   JOIN board_contribution b ON b.Id = x.BoardContributionId JOIN personal_identity p ON p.Id = x.PersonalIdentityId',
                "SELECT COUNT(*) AS Count, COALESCE(SUM(CASE WHEN x.PaymentMethod <> 'REINSERTION_CREDIT' THEN x.Amount END), 0.00) AS TotalReceived,
                        COALESCE(SUM(CASE WHEN x.PaymentMethod = 'REINSERTION_CREDIT' THEN x.Amount END), 0.00) AS TotalReinsertionCredit
                   FROM contribution_payment x",
                fn($r) => ['CreatedAt' => $iso($r['CreatedAt']), 'PaymentUuid' => $r['Uuid'], 'BoardContributionUuid' => $r['BcUuid'],
                    'ReferralCode' => $r['ReferralCode'], 'MemberName' => $r['FullName'], 'PaymentMethod' => $r['PaymentMethod'],
                    'PaymentReference' => $r['PaymentReference'], 'Amount' => $r['Amount'], 'Status' => $r['Status']],
            ],
            'payouts' => [
                'SELECT x.*, b.Uuid AS BcUuid, p.FullName FROM payout_ledger x
                   JOIN board_contribution b ON b.Id = x.BoardContributionId JOIN personal_identity p ON p.Id = x.PersonalIdentityId',
                "SELECT COUNT(*) AS Count, COALESCE(SUM(x.GrossAmount), 0.00) AS TotalGross, COALESCE(SUM(x.ReinsertionFee), 0.00) AS TotalReinsertionFees,
                        COALESCE(SUM(x.NetAmount), 0.00) AS TotalNet, COALESCE(SUM(CASE WHEN x.Status = 'PAID' THEN x.NetAmount END), 0.00) AS TotalPaid
                   FROM payout_ledger x",
                fn($r) => ['CreatedAt' => $iso($r['CreatedAt']), 'PayoutUuid' => $r['Uuid'], 'BoardContributionUuid' => $r['BcUuid'],
                    'MemberName' => $r['FullName'], 'Level' => $r['Level'], 'BoardName' => $r['BoardName'], 'GrossAmount' => $r['GrossAmount'],
                    'ReinsertionFee' => $r['ReinsertionFee'], 'NetAmount' => $r['NetAmount'], 'IsReferralBonus' => (int) $r['IsReferralBonus'],
                    'Status' => $r['Status'], 'PaidAt' => $iso($r['PaidAt']), 'PaymentReference' => $r['PaymentReference']],
            ],
            'reinsertions' => [
                'SELECT x.*, o.Uuid AS OldUuid, n.Uuid AS NewUuid, p.FullName FROM reinsertion_log x
                   JOIN board_contribution o ON o.Id = x.OldBcId JOIN board_contribution n ON n.Id = x.NewBcId
                   JOIN personal_identity p ON p.Id = x.PersonalIdentityId',
                'SELECT COUNT(*) AS Count, COALESCE(SUM(x.GrossPayout), 0.00) AS TotalGross, COALESCE(SUM(x.FeeAmount), 0.00) AS TotalFees,
                        COALESCE(SUM(x.NetPayout), 0.00) AS TotalNet FROM reinsertion_log x',
                fn($r) => ['CreatedAt' => $iso($r['CreatedAt']), 'MemberName' => $r['FullName'], 'OldBcUuid' => $r['OldUuid'],
                    'NewBcUuid' => $r['NewUuid'], 'CycleNumber' => (int) $r['CycleNumber'], 'GrossPayout' => $r['GrossPayout'],
                    'FeeAmount' => $r['FeeAmount'], 'NetPayout' => $r['NetPayout']],
            ],
            'referrals' => [
                'SELECT x.*, rb.Uuid AS ReferrerUuid, rb.ReferralCode AS ReferrerCode, rp.FullName AS ReferrerName,
                        db.Uuid AS ReferredUuid, dp.FullName AS ReferredName
                   FROM referral_event x
                   JOIN board_contribution rb ON rb.Id = x.ReferrerBcId JOIN personal_identity rp ON rp.Id = rb.PersonalIdentityId
                   JOIN board_contribution db ON db.Id = x.ReferredBcId JOIN personal_identity dp ON dp.Id = db.PersonalIdentityId',
                'SELECT COUNT(*) AS Count, COUNT(DISTINCT x.ReferrerBcId) AS DistinctReferrers FROM referral_event x',
                fn($r) => ['CreatedAt' => $iso($r['CreatedAt']), 'ReferrerBcUuid' => $r['ReferrerUuid'], 'ReferrerCode' => $r['ReferrerCode'],
                    'ReferrerName' => $r['ReferrerName'], 'ReferredBcUuid' => $r['ReferredUuid'], 'ReferredName' => $r['ReferredName']],
            ],
            'risk' => [
                'SELECT x.*, c.Uuid AS ClaimUuid FROM risk_fund_ledger x LEFT JOIN risk_claim c ON c.Id = x.RelatedClaimId',
                "SELECT COUNT(*) AS Count, COALESCE(SUM(CASE WHEN x.Type = 'INFLOW' THEN x.Amount END), 0.00) AS TotalInflow,
                        COALESCE(SUM(CASE WHEN x.Type = 'OUTFLOW' THEN x.Amount END), 0.00) AS TotalOutflow FROM risk_fund_ledger x",
                fn($r) => ['CreatedAt' => $iso($r['CreatedAt']), 'Uuid' => $r['Uuid'], 'Type' => $r['Type'], 'Category' => $r['Category'],
                    'Amount' => $r['Amount'], 'BalanceAfter' => $r['BalanceAfter'], 'RelatedClaimUuid' => $r['ClaimUuid'], 'Description' => $r['Description']],
            ],
            'security' => [
                'SELECT x.* FROM security_incident x',
                "SELECT COUNT(*) AS Count, SUM(x.Severity = 'CRITICAL') AS Critical, SUM(x.Status IN ('OPEN','INVESTIGATING')) AS Open
                   FROM security_incident x",
                fn($r) => ['CreatedAt' => $iso($r['CreatedAt']), 'Uuid' => $r['Uuid'], 'Title' => $r['Title'], 'Category' => $r['Category'],
                    'Severity' => $r['Severity'], 'Status' => $r['Status'], 'AssignedTo' => $r['AssignedTo'], 'ResolvedAt' => $iso($r['ResolvedAt'])],
            ],
        };
    }
}
