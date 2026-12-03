<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Notifications\NotificationMessage;
use Adashe\Notifications\Notifier;
use PDO;
use Psr\Clock\ClockInterface;

/**
 * Detailed Endpoints PRD §5 — Admin: Identity & KYC.
 *
 * KYC transitions (PHASE5_NOTES §4):   PENDING → VERIFIED | REJECTED,  REJECTED → VERIFIED
 *   (a VERIFIED identity is not "un-verified" here — use the account status to suspend it).
 * Account status:                      ACTIVE ⇄ SUSPENDED,  ACTIVE | SUSPENDED → CLOSED (final).
 *   Suspending or closing revokes every member session at once.
 */
final class AdminIdentityService
{
    use Transactional;

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * GET /admin/personal-identities — Query: kyc_status, account_status, search (name/phone), page, per_page
     * (+ from/to on CreatedAt — Admin Web §5.1 "date range"; oldest first when kyc_status=PENDING, the KYC queue).
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function list(array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $kyc = $q->enum('kyc_status', ['PENDING', 'VERIFIED', 'REJECTED']);
        $account = $q->enum('account_status', ['ACTIVE', 'SUSPENDED', 'CLOSED']);
        $search = $q->string('search', 100);
        $from = $q->date('from');
        $to = $q->date('to', true);
        $q->check();

        $where = ['DeletedAt IS NULL'];
        $args = [];
        if ($kyc !== null) {
            $where[] = 'KycStatus = ?';
            $args[] = $kyc;
        }
        if ($account !== null) {
            $where[] = 'AccountStatus = ?';
            $args[] = $account;
        }
        if ($search !== null) {
            $where[] = '(FullName LIKE ? OR Phone LIKE ?)';
            array_push($args, ListQuery::like($search), ListQuery::like($search));
        }
        if ($from !== null) {
            $where[] = 'CreatedAt >= ?';
            $args[] = $from;
        }
        if ($to !== null) {
            $where[] = 'CreatedAt <= ?';
            $args[] = $to;
        }
        $w = implode(' AND ', $where);
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM personal_identity WHERE $w");
        $count->execute($args);
        $order = $kyc === 'PENDING' ? 'CreatedAt ASC, Id ASC' : 'CreatedAt DESC, Id DESC';
        $st = $this->pdo->prepare(
            "SELECT Id, Uuid, FullName, Phone, Email, KycStatus, AccountStatus, WalletBalance, CreatedAt
               FROM personal_identity WHERE $w ORDER BY $order LIMIT $per OFFSET " . (($page - 1) * $per)
        );
        $st->execute($args);
        $data = array_map(fn(array $r) => [
            'Id' => (int) $r['Id'], 'Uuid' => $r['Uuid'], 'FullName' => $r['FullName'], 'Phone' => $r['Phone'],
            'Email' => $r['Email'], 'KycStatus' => $r['KycStatus'], 'AccountStatus' => $r['AccountStatus'],
            'WalletBalance' => (float) $r['WalletBalance'], 'CreatedAt' => DbTime::iso($r['CreatedAt']),
        ], $st->fetchAll());
        return ['data' => $data, 'meta' => ListQuery::meta($page, $per, (int) $count->fetchColumn())];
    }

    /** GET /admin/personal-identities/{uuid} — full record incl. bank details and next-of-kin. @return array<string,mixed> */
    public function detail(string $uuid): array
    {
        $p = $this->find($uuid);
        $bcs = $this->pdo->prepare(
            'SELECT Uuid, ReferralCode, CycleNumber, CurrentLevel, BoardName, Status, TotalPartnersUnder, CreatedAt
               FROM board_contribution WHERE PersonalIdentityId = ? AND DeletedAt IS NULL ORDER BY Id DESC LIMIT 100'
        );
        $bcs->execute([$p['Id']]);
        $wt = $this->pdo->prepare('SELECT Uuid, Type, Amount, BalanceAfter, Description, CreatedAt FROM wallet_transaction
                                    WHERE PersonalIdentityId = ? ORDER BY Id DESC LIMIT 20');
        $wt->execute([$p['Id']]);
        $nt = $this->pdo->prepare('SELECT Id, Channel, TemplateKey, Title, Status, CreatedAt FROM notification
                                    WHERE PersonalIdentityId = ? ORDER BY Id DESC LIMIT 20');
        $nt->execute([$p['Id']]);

        return [
            'Id' => (int) $p['Id'], 'Uuid' => $p['Uuid'], 'FullName' => $p['FullName'], 'Phone' => $p['Phone'], 'Email' => $p['Email'],
            'GovIdType' => $p['GovIdType'], 'GovIdNumber' => $p['GovIdNumber'],
            'DateOfBirth' => $p['DateOfBirth'], 'Gender' => $p['Gender'], 'Address' => $p['Address'], 'StateOfResidence' => $p['StateOfResidence'],
            'NextOfKinName' => $p['NextOfKinName'], 'NextOfKinPhone' => $p['NextOfKinPhone'], 'NextOfKinRelation' => $p['NextOfKinRelation'],
            'BankName' => $p['BankName'], 'BankAccountNumber' => $p['BankAccountNumber'], 'BankAccountName' => $p['BankAccountName'],
            'KycStatus' => $p['KycStatus'], 'KycVerifiedAt' => DbTime::iso($p['KycVerifiedAt']),
            'AccountStatus' => $p['AccountStatus'],
            'TotalContributed' => (float) $p['TotalContributed'], 'TotalPayoutReceived' => (float) $p['TotalPayoutReceived'],
            'WalletBalance' => (float) $p['WalletBalance'],
            'CreatedAt' => DbTime::iso($p['CreatedAt']), 'UpdatedAt' => DbTime::iso($p['UpdatedAt']),
            'BoardContributions' => array_map(fn($b) => [
                'Uuid' => $b['Uuid'], 'ReferralCode' => $b['ReferralCode'], 'CycleNumber' => (int) $b['CycleNumber'],
                'CurrentLevel' => $b['CurrentLevel'], 'BoardName' => $b['BoardName'], 'Status' => $b['Status'],
                'TotalPartnersUnder' => (int) $b['TotalPartnersUnder'], 'CreatedAt' => DbTime::iso($b['CreatedAt']),
            ], $bcs->fetchAll()),
            'RecentWalletTransactions' => array_map(fn($t) => [
                'Uuid' => $t['Uuid'], 'Type' => $t['Type'], 'Amount' => (float) $t['Amount'], 'BalanceAfter' => (float) $t['BalanceAfter'],
                'Description' => $t['Description'], 'CreatedAt' => DbTime::iso($t['CreatedAt']),
            ], $wt->fetchAll()),
            'RecentNotifications' => array_map(fn($n) => [
                'Id' => (int) $n['Id'], 'Channel' => $n['Channel'], 'TemplateKey' => $n['TemplateKey'], 'Title' => $n['Title'],
                'Status' => $n['Status'], 'CreatedAt' => DbTime::iso($n['CreatedAt']),
            ], $nt->fetchAll()),
        ];
    }

    /**
     * PATCH /admin/personal-identities/{uuid}/kyc — { KycStatus: VERIFIED|REJECTED, Reason (required when REJECTED) }
     * REQ-API-ADM-KYC-01: triggers kyc.verified / kyc.rejected.
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function setKyc(AdminContext $admin, string $uuid, array $in, ?string $ip, ?string $ua): array
    {
        $b = new BodyInput($in);
        $status = $b->enum('KycStatus', true, ['VERIFIED', 'REJECTED']);
        $reason = $b->string('Reason', $status === 'REJECTED', 500, $status === 'REJECTED' ? 3 : 1);
        $b->check();

        $p = $this->transaction(function () use ($admin, $uuid, $status, $reason, $ip, $ua): array {
            $p = $this->find($uuid, true);
            $from = (string) $p['KycStatus'];
            $allowed = ['PENDING' => ['VERIFIED', 'REJECTED'], 'REJECTED' => ['VERIFIED'], 'VERIFIED' => []][$from] ?? [];
            if (!in_array($status, $allowed, true)) {
                throw BodyInput::rule("KYC cannot change from $from to $status.", 'KycStatus');
            }
            $now = $this->now();
            if ($status === 'VERIFIED') {
                $this->pdo->prepare('UPDATE personal_identity SET KycStatus = ?, KycVerifiedAt = ?, KycVerifiedBy = ? WHERE Id = ?')
                    ->execute([$status, $now, $admin->adminUserId, $p['Id']]);
            } else {
                $this->pdo->prepare('UPDATE personal_identity SET KycStatus = ?, KycVerifiedAt = NULL, KycVerifiedBy = NULL WHERE Id = ?')
                    ->execute([$status, $p['Id']]);
            }
            $this->audit->log('ADMIN', $admin->adminUserId, $status === 'VERIFIED' ? 'KYC_VERIFIED' : 'KYC_REJECTED', 'personal_identity', (int) $p['Id'],
                ['KycStatus' => $from], ['KycStatus' => $status, 'Reason' => $reason], $ip, $ua);
            return $p;
        });

        if (!empty($p['Email'])) {
            $key = $status === 'VERIFIED' ? 'kyc.verified' : 'kyc.rejected';
            $subject = $status === 'VERIFIED' ? 'Your identity has been verified' : 'Your identity verification was not approved';
            $this->notifier->queue((int) $p['Id'], new NotificationMessage(
                channel: 'email', to: (string) $p['Email'], templateKey: $key,
                templateData: ['FullName' => $p['FullName'], 'Reason' => $reason, 'Subject' => $subject],
                subject: $subject, meta: ['personal_identity_id' => (int) $p['Id']],
            ), $status === 'VERIFIED' ? 'KYC verified.' : 'KYC rejected: ' . $reason);
        }
        return $this->summary($uuid);
    }

    /**
     * PATCH /admin/personal-identities/{uuid}/status — { AccountStatus: ACTIVE|SUSPENDED|CLOSED, Reason }
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function setStatus(AdminContext $admin, string $uuid, array $in, ?string $ip, ?string $ua): array
    {
        $b = new BodyInput($in);
        $status = $b->enum('AccountStatus', true, ['ACTIVE', 'SUSPENDED', 'CLOSED']);
        $reason = $b->string('Reason', true, 500, 3);
        $b->check();

        $this->transaction(function () use ($admin, $uuid, $status, $reason, $ip, $ua): void {
            $p = $this->find($uuid, true);
            $from = (string) $p['AccountStatus'];
            $allowed = ['ACTIVE' => ['SUSPENDED', 'CLOSED'], 'SUSPENDED' => ['ACTIVE', 'CLOSED'], 'CLOSED' => []][$from] ?? [];
            if (!in_array($status, $allowed, true)) {
                throw BodyInput::rule("Account status cannot change from $from to $status.", 'AccountStatus');
            }
            $now = $this->now();
            $this->pdo->prepare('UPDATE personal_identity SET AccountStatus = ? WHERE Id = ?')->execute([$status, $p['Id']]);
            $revoked = 0;
            if ($status !== 'ACTIVE') {
                $st = $this->pdo->prepare('UPDATE auth_session SET RevokedAt = ?, RevokedReason = ? WHERE PersonalIdentityId = ? AND RevokedAt IS NULL');
                $st->execute([$now, 'ACCOUNT_STATUS', $p['Id']]);   // ck_as_reason value; the new status is in the audit row
                $revoked = $st->rowCount();
            }
            $this->audit->log('ADMIN', $admin->adminUserId, 'ACCOUNT_STATUS_CHANGED', 'personal_identity', (int) $p['Id'],
                ['AccountStatus' => $from], ['AccountStatus' => $status, 'Reason' => $reason, 'SessionsRevoked' => $revoked], $ip, $ua);
        });
        return $this->summary($uuid);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string,mixed> */
    private function summary(string $uuid): array
    {
        $p = $this->find($uuid);
        return [
            'Id' => (int) $p['Id'], 'Uuid' => $p['Uuid'], 'FullName' => $p['FullName'], 'Phone' => $p['Phone'],
            'KycStatus' => $p['KycStatus'], 'KycVerifiedAt' => DbTime::iso($p['KycVerifiedAt']),
            'AccountStatus' => $p['AccountStatus'], 'UpdatedAt' => DbTime::iso($p['UpdatedAt']),
        ];
    }

    /** @return array<string,mixed> */
    private function find(string $uuid, bool $lock = false): array
    {
        $q = $this->pdo->prepare('SELECT * FROM personal_identity WHERE Uuid = ? AND DeletedAt IS NULL' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([strtolower($uuid)]);
        return $q->fetch() ?: throw ApiException::notFound('Personal identity not found.');
    }
}
