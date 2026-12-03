<?php
declare(strict_types=1);

namespace Adashe\Application\Member;

use Adashe\Application\Admin\Transactional;
use Adashe\Application\Auth\AuthContext;
use Adashe\Application\Auth\AuthValidator;
use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Persistence\PersonalIdentityRepository;
use Adashe\Infrastructure\Security\PasswordHasher;
use PDO;
use PDOException;
use Psr\Clock\ClockInterface;

/**
 * Phase 7 (additive to api-v1.0) — the member's own profile.
 *   GET   /me           API-First PRD §4 catalogue; fields = Me + next of kin + bank details + GovId (Web PRD §7.9)
 *   PATCH /me           editable: Email, next of kin, bank details (Web PRD §7.9). Audited PROFILE_UPDATED.
 *   POST  /me/password  current + new password; other sessions end (mirrors POST /admin/auth/password). Audited.
 */
final class ProfileService
{
    use Transactional;

    private const EDITABLE = ['Email', 'NextOfKinName', 'NextOfKinPhone', 'NextOfKinRelation', 'BankName', 'BankAccountNumber', 'BankAccountName'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly PersonalIdentityRepository $identities,
        private readonly PasswordHasher $hasher,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @return array<string,mixed> */
    public function get(AuthContext $auth): array
    {
        $p = $this->identities->findById($auth->personalIdentityId) ?? throw ApiException::unauthenticated();
        return [
            'Uuid' => $p['Uuid'],
            'FullName' => $p['FullName'],
            'Phone' => $p['Phone'],
            'Email' => $p['Email'],
            'GovIdType' => $p['GovIdType'],
            // The full number is never sent back: the last 4 characters are enough to recognise it.
            'GovIdNumberLast4' => substr((string) $p['GovIdNumber'], -4),
            'KycStatus' => $p['KycStatus'],
            'KycVerifiedAt' => DbTime::iso($p['KycVerifiedAt']),
            'AccountStatus' => $p['AccountStatus'],
            'NextOfKinName' => $p['NextOfKinName'],
            'NextOfKinPhone' => $p['NextOfKinPhone'],
            'NextOfKinRelation' => $p['NextOfKinRelation'],
            'BankName' => $p['BankName'],
            'BankAccountNumber' => $p['BankAccountNumber'],
            'BankAccountName' => $p['BankAccountName'],
            'WalletBalance' => (float) $p['WalletBalance'],
            'TotalContributed' => (float) $p['TotalContributed'],
            'TotalPayoutReceived' => (float) $p['TotalPayoutReceived'],
            'BoardContributionCount' => $this->identities->countBoardContributions($auth->personalIdentityId),
            'CreatedAt' => DbTime::iso($p['CreatedAt']),
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function update(AuthContext $auth, array $input, ?string $ip, ?string $userAgent): array
    {
        $in = AuthValidator::profile($input);

        if (isset($in['Email'])) {
            $taken = $this->pdo->prepare('SELECT 1 FROM personal_identity WHERE Email = ? AND Id <> ?');
            $taken->execute([$in['Email'], $auth->personalIdentityId]);
            if ($taken->fetchColumn()) {
                throw ApiException::conflict(['Email' => ['This email address is already in use.']], 'A Personal Identity with these details already exists.');
            }
        }

        try {
            $this->transaction(function () use ($auth, $in, $ip, $userAgent): void {
                $q = $this->pdo->prepare('SELECT ' . implode(', ', self::EDITABLE) . ' FROM personal_identity WHERE Id = ? FOR UPDATE');
                $q->execute([$auth->personalIdentityId]);
                $before = $q->fetch() ?: throw ApiException::unauthenticated();

                $changed = array_filter($in, fn(?string $v, string $k) => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH);
                if ($changed === []) {
                    return;   // nothing to write, nothing to audit
                }
                $set = implode(', ', array_map(fn(string $k) => "$k = ?", array_keys($changed)));
                $this->pdo->prepare("UPDATE personal_identity SET $set, UpdatedAt = ? WHERE Id = ?")
                    ->execute([...array_values($changed), $this->now(), $auth->personalIdentityId]);

                $old = array_intersect_key($before, $changed);
                $this->audit->log('MEMBER', $auth->personalIdentityId, 'PROFILE_UPDATED', 'personal_identity', $auth->personalIdentityId,
                    self::forAudit($old), self::forAudit($changed), $ip, $userAgent);
            });
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), 'uq_pi_email')) {   // lost a race with another registration
                throw ApiException::conflict(['Email' => ['This email address is already in use.']], 'A Personal Identity with these details already exists.');
            }
            throw $e;
        }
        return $this->get($auth);
    }

    /** @param array<string,mixed> $input */
    public function changePassword(AuthContext $auth, array $input, ?string $ip, ?string $userAgent): void
    {
        $in = AuthValidator::changePassword($input);
        $p = $this->identities->findById($auth->personalIdentityId) ?? throw ApiException::unauthenticated();
        if (!$this->hasher->verify($in['CurrentPassword'], (string) $p['PasswordHash'])) {
            $this->audit->log('MEMBER', $auth->personalIdentityId, 'PASSWORD_CHANGE_FAILED', 'personal_identity', $auth->personalIdentityId,
                null, null, $ip, $userAgent);
            throw ApiException::validation(['CurrentPassword' => ['The current password is incorrect.']]);
        }
        $hash = $this->hasher->hash($in['Password']);
        $this->transaction(function () use ($auth, $hash, $ip, $userAgent): void {
            $now = $this->now();
            $this->identities->updatePasswordHash($auth->personalIdentityId, $hash);
            // Every other session of this member ends (their refresh tokens stop working); the current one stays.
            $st = $this->pdo->prepare("UPDATE auth_session SET RevokedAt = ?, RevokedReason = 'PASSWORD_CHANGED'
                                        WHERE PersonalIdentityId = ? AND Id <> ? AND RevokedAt IS NULL");
            $st->execute([$now, $auth->personalIdentityId, $auth->sessionId]);
            $this->audit->log('MEMBER', $auth->personalIdentityId, 'PASSWORD_CHANGED', 'personal_identity', $auth->personalIdentityId,
                null, ['OtherSessionsRevoked' => $st->rowCount()], $ip, $userAgent);
        });
    }

    /**
     * Audit values with the bank account number masked to its last 4 digits.
     * @param array<string,mixed> $v
     * @return array<string,mixed>
     */
    private static function forAudit(array $v): array
    {
        if (isset($v['BankAccountNumber']) && is_string($v['BankAccountNumber'])) {
            $v['BankAccountNumber'] = '******' . substr($v['BankAccountNumber'], -4);
        }
        return $v;
    }
}
