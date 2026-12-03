<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Security\JwtService;
use Adashe\Infrastructure\Security\PasswordHasher;
use Adashe\Infrastructure\Security\Random;
use PDO;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Staff authentication (Admin Web PRD: "Auth: JWT + Role claims, same backend").
 *
 *  login     {Email, Password}  → 15-min access token (admin audience) + 30-day refresh token
 *  refresh   {RefreshToken}     → rotated pair; a reused token revokes the whole session (as for members)
 *  logout                       → revokes the session (204)
 *  password  {CurrentPassword, Password, PasswordConfirmation} → clears MustChangePassword,
 *                                 revokes the staff member's other sessions
 *  me                           → profile + effective permissions (the UI hides what the role lacks)
 *
 * Tokens use a SEPARATE audience (JWT_ADMIN_AUDIENCE): member tokens never work on admin routes and
 * admin tokens never work on member routes. The role is read from admin_user on every request.
 */
final class AdminAuthService
{
    public const PASSWORD_MIN = 12;
    public const PASSWORD_MAX = 128;

    public function __construct(
        private readonly PDO $pdo,
        private readonly PasswordHasher $hasher,
        private readonly JwtService $adminJwt,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
        private readonly int $refreshTtlSeconds = 2592000,   // 30 days
    ) {
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function login(array $in, ?string $ip, ?string $userAgent): array
    {
        $email = is_string($in['Email'] ?? null) ? strtolower(trim($in['Email'])) : '';
        $password = is_string($in['Password'] ?? null) ? $in['Password'] : '';
        $errors = [];
        if ($email === '' || strlen($email) > 150) {
            $errors['Email'] = ['The Email field is required.'];
        }
        if ($password === '' || strlen($password) > self::PASSWORD_MAX) {
            $errors['Password'] = ['The Password field is required.'];
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }

        $q = $this->pdo->prepare('SELECT * FROM admin_user WHERE Email = ?');
        $q->execute([$email]);
        $admin = $q->fetch() ?: null;

        if ($admin === null) {
            $this->hasher->verifyDummy($password);
            $this->audit->log('SYSTEM', null, 'ADMIN_LOGIN_FAILED', 'admin_user', null, null, ['Reason' => 'UNKNOWN_ACCOUNT'], $ip, $userAgent);
            throw ApiException::unauthenticated('Invalid credentials.');
        }
        $id = (int) $admin['Id'];
        if (!$this->hasher->verify($password, (string) $admin['PasswordHash'])) {
            $this->audit->log('ADMIN', $id, 'ADMIN_LOGIN_FAILED', 'admin_user', $id, null, ['Reason' => 'BAD_PASSWORD'], $ip, $userAgent);
            throw ApiException::unauthenticated('Invalid credentials.');
        }
        if ((int) $admin['IsActive'] !== 1) {   // revealed only after the password is proven
            $this->audit->log('ADMIN', $id, 'ADMIN_LOGIN_FAILED', 'admin_user', $id, null, ['Reason' => 'INACTIVE'], $ip, $userAgent);
            throw ApiException::forbidden('Account is deactivated.');
        }

        $now = $this->now();
        $sessionUuid = Random::uuid();
        $refresh = Random::token();
        $this->transaction(function () use ($admin, $id, $password, $sessionUuid, $refresh, $now, $ip, $userAgent): void {
            $this->pdo->prepare(
                'INSERT INTO admin_session (Uuid, AdminUserId, IpAddress, UserAgent, ExpiresAt, CreatedAt) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$sessionUuid, $id, $ip === null ? null : substr($ip, 0, 45), $userAgent === null ? null : mb_substr($userAgent, 0, 255),
                $this->refreshExpiry(), $now]);
            $sessionId = (int) $this->pdo->lastInsertId();
            $this->createRefreshToken($sessionId, $refresh, $now);
            if ($this->hasher->needsRehash((string) $admin['PasswordHash'])) {
                $this->pdo->prepare('UPDATE admin_user SET PasswordHash = ? WHERE Id = ?')->execute([$this->hasher->hash($password), $id]);
            }
            $this->pdo->prepare('UPDATE admin_user SET LastLoginAt = ? WHERE Id = ?')->execute([$now, $id]);
            $this->audit->log('ADMIN', $id, 'ADMIN_LOGIN_SUCCEEDED', 'admin_user', $id, null, ['Role' => $admin['Role']], $ip, $userAgent);
        });

        return [
            'AccessToken' => $this->adminJwt->issueAccessToken((string) $admin['Uuid'], $sessionUuid, (string) $admin['Role']),
            'RefreshToken' => $refresh,
            'ExpiresIn' => $this->adminJwt->accessTtl(),
            'AdminUser' => [
                'Uuid' => $admin['Uuid'], 'FullName' => $admin['FullName'], 'Role' => $admin['Role'],
                'MustChangePassword' => (bool) $admin['MustChangePassword'],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $in
     * @return array{AccessToken:string,RefreshToken:string,ExpiresIn:int}
     */
    public function refresh(array $in, ?string $ip, ?string $userAgent): array
    {
        $presented = is_string($in['RefreshToken'] ?? null) ? trim($in['RefreshToken']) : '';
        if ($presented === '' || strlen($presented) > 200) {
            throw ApiException::validation(['RefreshToken' => ['The RefreshToken field is required.']]);
        }
        $reuse = false;
        $result = $this->transaction(function () use ($presented, $ip, $userAgent, &$reuse): ?array {
            $q = $this->pdo->prepare(
                'SELECT t.*, s.Uuid AS SessionUuid, s.RevokedAt AS SessionRevokedAt, s.ExpiresAt AS SessionExpiresAt,
                        a.Id AS AdminId, a.Uuid AS AdminUuid, a.Role, a.IsActive
                   FROM admin_refresh_token t
                   JOIN admin_session s ON s.Id = t.AdminSessionId
                   JOIN admin_user a ON a.Id = s.AdminUserId
                  WHERE t.TokenHash = ? FOR UPDATE'
            );
            $q->execute([Random::hash($presented)]);
            $row = $q->fetch();
            if (!$row || $row['SessionRevokedAt'] !== null) {
                return null;
            }
            $now = $this->now();
            if ($row['UsedAt'] !== null) {     // a rotated-out token came back: assume theft
                $this->revokeSession((int) $row['AdminSessionId'], 'TOKEN_REUSE', $now);
                $this->audit->log('SYSTEM', null, 'ADMIN_REFRESH_TOKEN_REUSE_DETECTED', 'admin_session', (int) $row['AdminSessionId'],
                    null, ['AdminUserId' => (int) $row['AdminId']], $ip, $userAgent);
                $reuse = true;
                return null;
            }
            if ($row['ExpiresAt'] <= $now || $row['SessionExpiresAt'] <= $now) {
                return null;
            }
            if ((int) $row['IsActive'] !== 1) {
                $this->revokeSession((int) $row['AdminSessionId'], 'DEACTIVATED', $now);
                return ['forbidden' => true];
            }
            $new = Random::token();
            $newId = $this->createRefreshToken((int) $row['AdminSessionId'], $new, $now);
            $this->pdo->prepare('UPDATE admin_refresh_token SET UsedAt = ?, ReplacedById = ? WHERE Id = ?')->execute([$now, $newId, (int) $row['Id']]);
            $this->audit->log('ADMIN', (int) $row['AdminId'], 'ADMIN_TOKEN_REFRESHED', 'admin_session', (int) $row['AdminSessionId'], null, null, $ip, $userAgent);
            return [
                'AccessToken' => $this->adminJwt->issueAccessToken((string) $row['AdminUuid'], (string) $row['SessionUuid'], (string) $row['Role']),
                'RefreshToken' => $new,
                'ExpiresIn' => $this->adminJwt->accessTtl(),
            ];
        });
        if ($result === null) {
            throw ApiException::unauthenticated($reuse ? 'Refresh token reuse detected; session revoked.' : 'Invalid or expired refresh token.');
        }
        if (isset($result['forbidden'])) {
            throw ApiException::forbidden('Account is deactivated.');
        }
        return $result;
    }

    public function logout(AdminContext $admin, ?string $ip, ?string $userAgent): void
    {
        $this->transaction(function () use ($admin, $ip, $userAgent): void {
            $this->revokeSession($admin->sessionId, 'LOGOUT', $this->now());
            $this->audit->log('ADMIN', $admin->adminUserId, 'ADMIN_LOGOUT', 'admin_session', $admin->sessionId, null, null, $ip, $userAgent);
        });
    }

    /** @param array<string,mixed> $in */
    public function changePassword(AdminContext $admin, array $in, ?string $ip, ?string $userAgent): void
    {
        $current = is_string($in['CurrentPassword'] ?? null) ? $in['CurrentPassword'] : '';
        $new = is_string($in['Password'] ?? null) ? $in['Password'] : '';
        $confirm = is_string($in['PasswordConfirmation'] ?? null) ? $in['PasswordConfirmation'] : '';
        $errors = [];
        if ($current === '') {
            $errors['CurrentPassword'] = ['The CurrentPassword field is required.'];
        }
        $errors += self::passwordErrors($new, $confirm);
        if ($errors === [] && hash_equals($current, $new)) {
            $errors['Password'] = ['The new password must be different from the current one.'];
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
        $row = $this->pdo->prepare('SELECT PasswordHash FROM admin_user WHERE Id = ?');
        $row->execute([$admin->adminUserId]);
        if (!$this->hasher->verify($current, (string) $row->fetchColumn())) {
            $this->audit->log('ADMIN', $admin->adminUserId, 'ADMIN_PASSWORD_CHANGE_FAILED', 'admin_user', $admin->adminUserId, null, null, $ip, $userAgent);
            throw ApiException::validation(['CurrentPassword' => ['The current password is incorrect.']]);
        }
        $this->transaction(function () use ($admin, $new, $ip, $userAgent): void {
            $now = $this->now();
            $this->pdo->prepare('UPDATE admin_user SET PasswordHash = ?, MustChangePassword = 0 WHERE Id = ?')
                ->execute([$this->hasher->hash($new), $admin->adminUserId]);
            // Every other session of this staff member ends; the current one stays.
            $this->pdo->prepare("UPDATE admin_session SET RevokedAt = ?, RevokedReason = 'PASSWORD_CHANGED'
                                  WHERE AdminUserId = ? AND Id <> ? AND RevokedAt IS NULL")
                ->execute([$now, $admin->adminUserId, $admin->sessionId]);
            $this->audit->log('ADMIN', $admin->adminUserId, 'ADMIN_PASSWORD_CHANGED', 'admin_user', $admin->adminUserId, null, null, $ip, $userAgent);
        });
    }

    /** @return array<string,mixed> */
    public function me(AdminContext $admin): array
    {
        $q = $this->pdo->prepare('SELECT Uuid, FullName, Email, Phone, Role, MustChangePassword, LastLoginAt FROM admin_user WHERE Id = ?');
        $q->execute([$admin->adminUserId]);
        $a = $q->fetch();
        return [
            'Uuid' => $a['Uuid'], 'FullName' => $a['FullName'], 'Email' => $a['Email'], 'Phone' => $a['Phone'],
            'Role' => $a['Role'], 'MustChangePassword' => (bool) $a['MustChangePassword'],
            'LastLoginAt' => DbTime::iso($a['LastLoginAt']),
            'Permissions' => Permissions::forRole((string) $a['Role']),
        ];
    }

    /** @return array<string,list<string>> */
    public static function passwordErrors(string $password, string $confirmation, string $field = 'Password'): array
    {
        $len = mb_strlen($password);
        if ($password === '') {
            return [$field => ["The $field field is required."]];
        }
        if ($len < self::PASSWORD_MIN || $len > self::PASSWORD_MAX) {
            return [$field => [sprintf('The %s must be %d–%d characters.', $field, self::PASSWORD_MIN, self::PASSWORD_MAX)]];
        }
        if (trim($password) === '') {
            return [$field => ["The $field may not be only whitespace."]];
        }
        if (!hash_equals($password, $confirmation)) {
            return [$field . 'Confirmation' => ["The {$field}Confirmation does not match."]];
        }
        return [];
    }

    // ---------------------------------------------------------------- helpers

    private function createRefreshToken(int $sessionId, string $token, string $now): int
    {
        $this->pdo->prepare('INSERT INTO admin_refresh_token (AdminSessionId, TokenHash, ExpiresAt, CreatedAt) VALUES (?, ?, ?, ?)')
            ->execute([$sessionId, Random::hash($token), $this->refreshExpiry(), $now]);
        return (int) $this->pdo->lastInsertId();
    }

    private function revokeSession(int $sessionId, string $reason, string $now): void
    {
        $this->pdo->prepare('UPDATE admin_session SET RevokedAt = ?, RevokedReason = ? WHERE Id = ? AND RevokedAt IS NULL')
            ->execute([$now, $reason, $sessionId]);
    }

    private function now(): string
    {
        return DbTime::format($this->clock->now());
    }

    private function refreshExpiry(): string
    {
        return DbTime::format($this->clock->now()->modify('+' . $this->refreshTtlSeconds . ' seconds'));
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $r = $fn();
            $this->pdo->commit();
            return $r;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
