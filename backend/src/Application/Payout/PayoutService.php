<?php
declare(strict_types=1);

namespace Adashe\Application\Payout;

use Adashe\Application\Admin\AdminContext;
use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Notifications\NotificationMessage;
use Adashe\Notifications\Notifier;
use PDO;
use PDOException;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Payout engine — admin side (Detailed Endpoints PRD §7, REQ-PAY-002/003, REQ-API-PAY-01).
 *
 * Status flow:  CALCULATED (sp_AdvanceBoardLevel) → READY (batch-run) → PAID (mark-paid)
 * L9 rows are settled by reinsertion (sp_ProcessReinsertion marks them PAID and
 * credits the net 370000), so batch-run never moves an L9 row to READY.
 */
final class PayoutService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * GET /admin/payouts — Query: status (CALCULATED|READY|PAID|FAILED), level, page, per_page
     * (+ from/to on CreatedAt for the Admin Web "export for a date range").
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function list(array $query): array
    {
        $q = new \Adashe\Application\Admin\ListQuery($query);
        [$page, $per] = $q->page();
        $status = $q->enum('status', ['CALCULATED', 'READY', 'PAID', 'FAILED']);
        $level = $q->enum('level', ['L2', 'L3', 'L4', 'L5', 'L6', 'L7', 'L8', 'L9']);
        $from = $q->date('from');
        $to = $q->date('to', true);
        $q->check();
        $where = ['1=1'];
        $args = [];
        foreach ([['pl.Status = ?', $status], ['pl.Level = ?', $level], ['pl.CreatedAt >= ?', $from], ['pl.CreatedAt <= ?', $to]] as [$sql, $v]) {
            if ($v !== null) {
                $where[] = $sql;
                $args[] = $v;
            }
        }
        $w = implode(' AND ', $where);
        $c = $this->pdo->prepare("SELECT COUNT(*) FROM payout_ledger pl WHERE $w");
        $c->execute($args);
        $st = $this->pdo->prepare(
            "SELECT pl.*, b.Uuid AS BoardContributionUuid, p.Uuid AS PersonalIdentityUuid, p.FullName, p.Email
               FROM payout_ledger pl
               JOIN board_contribution b ON b.Id = pl.BoardContributionId
               JOIN personal_identity p ON p.Id = pl.PersonalIdentityId
              WHERE $w ORDER BY pl.Id DESC LIMIT $per OFFSET " . (($page - 1) * $per)
        );
        $st->execute($args);
        $data = array_map(fn($r) => self::view($r) + ['MemberName' => $r['FullName']], $st->fetchAll());
        return ['data' => $data, 'meta' => \Adashe\Application\Admin\ListQuery::meta($page, $per, (int) $c->fetchColumn())];
    }

    /**
     * POST /admin/payouts/batch-run — "Moves all CALCULATED payouts to READY for the current weekly cycle".
     * Running it again moves nothing (idempotent by state).
     * @return array{MovedToReady:int,TotalNetAmount:float}
     */
    public function batchRun(AdminContext $admin, ?string $ip, ?string $userAgent): array
    {
        $this->pdo->beginTransaction();
        try {
            $q = $this->pdo->query(
                "SELECT Id, NetAmount FROM payout_ledger WHERE Status = 'CALCULATED' AND Level <> 'L9' ORDER BY Id FOR UPDATE"
            );
            $ids = array_map(fn($r) => (int) $r['Id'], $q->fetchAll());
            // Exact DECIMAL sum in MySQL (no float rounding).
            $total = (string) $this->pdo->query(
                "SELECT COALESCE(SUM(NetAmount), 0.00) FROM payout_ledger WHERE Status = 'CALCULATED' AND Level <> 'L9'"
            )->fetchColumn();
            if ($ids !== []) {
                $now = DbTime::format($this->clock->now());
                foreach (array_chunk($ids, 1000) as $chunk) {
                    $in = implode(',', array_fill(0, count($chunk), '?'));
                    $this->pdo->prepare("UPDATE payout_ledger SET Status = 'READY', UpdatedAt = ? WHERE Id IN ($in) AND Status = 'CALCULATED'")
                        ->execute([$now, ...$chunk]);
                }
            }
            $this->audit->log('ADMIN', $admin->adminUserId, 'PAYOUT_BATCH_RUN', 'payout_ledger', null, null,
                ['MovedToReady' => count($ids), 'TotalNetAmount' => $total, 'PayoutLedgerIds' => $ids], $ip, $userAgent);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return ['MovedToReady' => count($ids), 'TotalNetAmount' => (float) $total];
    }

    /**
     * POST /admin/payouts/{id}/mark-paid — calls sp_RecordPayoutPaid (credits the wallet), audits the admin,
     * queues payout.credited.
     *   READY                         → 200, wallet + NetAmount, PAID
     *   PAID with the same reference  → 200 replay, nothing changes (Idempotent-Replayed)
     *   PAID with another reference   → 409
     *   CALCULATED / FAILED / any L9  → 422 BUSINESS_RULE_VIOLATION
     * @param array<string,mixed> $in
     * @return array{payout:array<string,mixed>,replayed:bool}
     */
    public function markPaid(AdminContext $admin, string $payoutUuid, array $in, ?string $ip, ?string $userAgent): array
    {
        $ref = is_string($in['PaymentReference'] ?? null) ? trim($in['PaymentReference']) : '';
        if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9 ._/\-]{2,99}$#', $ref)) {
            throw ApiException::validation(['PaymentReference' => ['The PaymentReference is required (3–100 letters, digits, spaces or . _ / -).']]);
        }

        $row = $this->find($payoutUuid) ?? throw ApiException::notFound('Payout not found.');
        if ($row['Status'] === 'READY') {
            try {
                $st = $this->pdo->prepare('CALL sp_RecordPayoutPaid(?, ?)');
                $st->execute([(int) $row['Id'], $ref]);
                $st->closeCursor();
            } catch (PDOException $e) {
                if (($e->errorInfo[0] ?? '') !== '45000') {
                    throw $e;
                }
                // Lost a race with a concurrent mark-paid: fall through to the replay rules below.
                $row = $this->find($payoutUuid);
                return $this->replayOrReject($row, $ref);
            }

            $paid = $this->find($payoutUuid);
            $this->audit->log('ADMIN', $admin->adminUserId, 'PAYOUT_MARKED_PAID', 'payout_ledger', (int) $paid['Id'],
                ['Status' => 'READY'],
                ['Status' => 'PAID', 'NetAmount' => $paid['NetAmount'], 'PaymentReference' => $ref, 'PersonalIdentityId' => (int) $paid['PersonalIdentityId']],
                $ip, $userAgent);
            $this->notifyCredited($paid);
            return ['payout' => self::view($paid), 'replayed' => false];
        }
        return $this->replayOrReject($row, $ref);
    }

    /** @param array<string,mixed> $row @return array{payout:array<string,mixed>,replayed:bool} */
    private function replayOrReject(array $row, string $ref): array
    {
        if ($row['Level'] === 'L9') {   // settled by sp_ProcessReinsertion, never by a Treasurer
            throw new ApiException(422, 'BUSINESS_RULE_VIOLATION', 'L9 payouts are settled by reinsertion and cannot be marked paid.',
                ['Level' => ['L9 net 370000 is credited to the wallet automatically when the BC is reinserted.']]);
        }
        if ($row['Status'] === 'PAID') {
            if (hash_equals((string) $row['PaymentReference'], $ref)) {
                return ['payout' => self::view($row), 'replayed' => true];   // safe replay: nothing credited again
            }
            throw ApiException::conflict(['PaymentReference' => ['This payout is already PAID with a different PaymentReference.']],
                'Payout already paid.');
        }
        throw new ApiException(422, 'BUSINESS_RULE_VIOLATION', 'Payout is not READY (current status: ' . $row['Status'] . ').',
            ['Status' => ['Only READY payouts can be marked paid. Run the payout batch first.']]);
    }

    /** @return array<string,mixed>|null */
    private function find(string $uuid): ?array
    {
        if (!preg_match('/^[0-9a-fA-F-]{36}$/', $uuid)) {
            return null;
        }
        $q = $this->pdo->prepare(
            'SELECT pl.*, b.Uuid AS BoardContributionUuid, p.Uuid AS PersonalIdentityUuid, p.FullName, p.Email
               FROM payout_ledger pl
               JOIN board_contribution b ON b.Id = pl.BoardContributionId
               JOIN personal_identity p ON p.Id = pl.PersonalIdentityId
              WHERE pl.Uuid = ?'
        );
        $q->execute([strtolower($uuid)]);
        return $q->fetch() ?: null;
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    public static function view(array $r): array
    {
        return [
            'Uuid' => $r['Uuid'],
            'BoardContributionUuid' => $r['BoardContributionUuid'],
            'PersonalIdentityUuid' => $r['PersonalIdentityUuid'],
            'Level' => $r['Level'],
            'BoardName' => $r['BoardName'],
            'GrossAmount' => (float) $r['GrossAmount'],
            'ReinsertionFee' => (float) $r['ReinsertionFee'],
            'NetAmount' => (float) $r['NetAmount'],
            'IsReferralBonus' => (bool) $r['IsReferralBonus'],
            'Status' => $r['Status'],
            'PaidAt' => DbTime::iso($r['PaidAt']),
            'PaymentReference' => $r['PaymentReference'],
            'CreatedAt' => DbTime::iso($r['CreatedAt']),
        ];
    }

    /** @param array<string,mixed> $paid */
    private function notifyCredited(array $paid): void
    {
        if (empty($paid['Email'])) {
            return;
        }
        $this->notifier->queue((int) $paid['PersonalIdentityId'], new NotificationMessage(
            channel: 'email',
            to: (string) $paid['Email'],
            templateKey: 'payout.credited',
            templateData: [
                'FullName' => $paid['FullName'],
                'Amount' => (float) $paid['NetAmount'],
                'Level' => $paid['Level'],
                'BoardName' => $paid['BoardName'],
                'IsReferralBonus' => (bool) $paid['IsReferralBonus'],
                'Subject' => 'Payout credited to your wallet',
            ],
            subject: 'Payout credited to your wallet',
            meta: ['payout_ledger_id' => (int) $paid['Id']],
        ), sprintf('Payout for %s credited to wallet.', $paid['Level']));
    }
}

