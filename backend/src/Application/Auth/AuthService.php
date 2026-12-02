<?php
declare(strict_types=1);

namespace Adashe\Application\Auth;

use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Persistence\AuthSessionRepository;
use Adashe\Infrastructure\Persistence\PasswordResetTokenRepository;
use Adashe\Infrastructure\Persistence\PersonalIdentityRepository;
use Adashe\Infrastructure\Security\JwtService;
use Adashe\Infrastructure\Security\PasswordHasher;
use Adashe\Infrastructure\Security\Random;
use Adashe\Notifications\NotificationMessage;
use Adashe\Notifications\Notifier;
use PDO;
use PDOException;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Phase 2 auth use cases — Detailed Endpoints PRD §2.
 *
 *   register  -> 201, KycStatus PENDING, tokens, audit, auth.welcome
 *   login     -> 200 / 401 invalid credentials / 403 SUSPENDED|CLOSED
 *   refresh   -> 200 with a NEW refresh token (rotation); reuse of an old one revokes the session
 *   logout    -> 204, revokes the current session (refresh + access)
 *   forgot    -> always 200 (no enumeration); auth.password_reset email if the account exists
 *   reset     -> single-use token; revokes every session of the member
 *   me        -> identity summary
 */
final class AuthService
{
    public const ROLE_MEMBER = 'MEMBER';
    public const FORGOT_MESSAGE = 'If the account exists, a reset link has been sent.';
    public const RESET_MESSAGE = 'Password updated successfully.';

    public function __construct(
        private readonly PDO $pdo,
        private readonly PersonalIdentityRepository $identities,
        private readonly AuthSessionRepository $sessions,
        private readonly PasswordResetTokenRepository $resetTokens,
        private readonly AuditLogger $audit,
        private readonly PasswordHasher $hasher,
        private readonly JwtService $jwt,
        private readonly Notifier $notifier,
        private readonly ClockInterface $clock,
        private readonly int $refreshTtlSeconds,
        private readonly int $resetTtlMinutes,
        private readonly string $passwordResetUrl,
    ) {
    }

    // ------------------------------------------------------------- register

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function register(array $input, ?string $ip, ?string $userAgent): array
    {
        $in = AuthValidator::register($input);

        $taken = $this->identities->findConflicts($in['Phone'], $in['GovIdNumber'], $in['Email']);
        if ($taken !== []) {
            throw $this->conflictFor($taken);
        }

        try {
            $created = $this->identities->create(
                $in['FullName'], $in['Phone'], $in['Email'], $in['GovIdType'], $in['GovIdNumber'],
                $this->hasher->hash($in['Password'])
            );
        } catch (PDOException $e) {
            // Unique-key race between the pre-check and the insert.
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw $this->conflictFor([$this->columnFromDuplicateKey($e->getMessage())]);
            }
            throw $e;
        }

        $tokens = $this->transaction(function () use ($in, $created, $ip, $userAgent): array {
            $this->identities->setNextOfKin($created['Id'], $in['NextOfKinName'], $in['NextOfKinPhone']);
            $this->audit->log('MEMBER', $created['Id'], 'MEMBER_REGISTERED', 'personal_identity', $created['Id'], null,
                ['KycStatus' => 'PENDING', 'AccountStatus' => 'ACTIVE', 'GovIdType' => $in['GovIdType'],
                 'HasEmail' => $in['Email'] !== null], $ip, $userAgent);
            $tokens = $this->issueTokens($created['Id'], $created['Uuid'], $ip, $userAgent);

            if ($in['Email'] !== null) {
                $this->notifier->queue($created['Id'], new NotificationMessage(
                    channel: 'email',
                    to: $in['Email'],
                    templateKey: 'auth.welcome',
                    templateData: ['FullName' => $in['FullName'], 'KycStatus' => 'PENDING', 'Subject' => 'Welcome to Digital Adashe'],
                    subject: 'Welcome to Digital Adashe',
                    meta: ['personal_identity_id' => $created['Id']],
                ), 'Welcome email for new Personal Identity.');
            }
            return $tokens;
        });

        $identity = $this->identities->findById($created['Id']);
        return [
            'PersonalIdentity' => [
                'Uuid' => $identity['Uuid'],
                'FullName' => $identity['FullName'],
                'Phone' => $identity['Phone'],
                'KycStatus' => $identity['KycStatus'],
                'AccountStatus' => $identity['AccountStatus'],
            ],
        ] + $tokens;
    }

    // ---------------------------------------------------------------- login

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function login(array $input, ?string $ip, ?string $userAgent): array
    {
        $in = AuthValidator::login($input);
        $identity = $this->identities->findByPhone($in['Phone']);

        if ($identity === null) {
            $this->hasher->verifyDummy($in['Password']);   // equalise timing
            $this->audit->log('SYSTEM', null, 'LOGIN_FAILED', 'personal_identity', null, null,
                ['Reason' => 'UNKNOWN_ACCOUNT'], $ip, $userAgent);
            throw ApiException::unauthenticated('Invalid credentials.');
        }

        $id = (int) $identity['Id'];
        if (!$this->hasher->verify($in['Password'], (string) $identity['PasswordHash'])) {
            $this->audit->log('MEMBER', $id, 'LOGIN_FAILED', 'personal_identity', $id, null,
                ['Reason' => 'BAD_PASSWORD'], $ip, $userAgent);
            throw ApiException::unauthenticated('Invalid credentials.');
        }

        // Status is only revealed after the password is proven (no enumeration).
        if ($identity['AccountStatus'] !== 'ACTIVE') {
            $this->audit->log('MEMBER', $id, 'LOGIN_FAILED', 'personal_identity', $id, null,
                ['Reason' => 'ACCOUNT_' . $identity['AccountStatus']], $ip, $userAgent);
            throw ApiException::forbidden('Account is ' . strtolower((string) $identity['AccountStatus']) . '.');
        }

        $tokens = $this->transaction(function () use ($identity, $id, $in, $ip, $userAgent): array {
            if ($this->hasher->needsRehash((string) $identity['PasswordHash'])) {
                $this->identities->updatePasswordHash($id, $this->hasher->hash($in['Password']));
            }
            $this->identities->touchLastLogin($id, $this->now());
            $tokens = $this->issueTokens($id, (string) $identity['Uuid'], $ip, $userAgent);
            $this->audit->log('MEMBER', $id, 'LOGIN_SUCCEEDED', 'personal_identity', $id, null, null, $ip, $userAgent);
            return $tokens;
        });

        return $tokens + [
            'PersonalIdentity' => [
                'Uuid' => $identity['Uuid'],
                'FullName' => $identity['FullName'],
                'KycStatus' => $identity['KycStatus'],
            ],
        ];
    }

    // -------------------------------------------------------------- refresh

    /**
     * @param array<string,mixed> $input
     * @return array{AccessToken:string,RefreshToken:string,ExpiresIn:int}
     */
    public function refresh(array $input, ?string $ip, ?string $userAgent): array
    {
        $presented = AuthValidator::refresh($input);
        $hash = Random::hash($presented);
        $reuseDetected = false;

        $result = $this->transaction(function () use ($hash, $ip, $userAgent, &$reuseDetected): ?array {
            $row = $this->sessions->findRefreshTokenForUpdate($hash);
            if ($row === null || $row['SessionRevokedAt'] !== null) {
                return null;
            }
            $now = $this->now();
            $piId = (int) $row['PersonalIdentityId'];

            if ($row['UsedAt'] !== null) {
                // A rotated-out token came back: assume theft, kill the whole session.
                $this->sessions->revokeSession((int) $row['SessionId'], 'TOKEN_REUSE', $now);
                $this->audit->log('SYSTEM', null, 'REFRESH_TOKEN_REUSE_DETECTED', 'auth_session', (int) $row['SessionId'],
                    null, ['PersonalIdentityId' => $piId], $ip, $userAgent);
                $reuseDetected = true;
                return null;
            }
            if ($row['ExpiresAt'] <= $now) {
                return null;
            }

            $identity = $this->identities->findById($piId);
            if ($identity === null || $identity['AccountStatus'] !== 'ACTIVE') {
                $this->sessions->revokeSession((int) $row['SessionId'], 'ACCOUNT_STATUS', $now);
                return ['forbidden' => true];
            }

            $newRefresh = Random::token();
            $newId = $this->sessions->createRefreshToken((int) $row['SessionId'], Random::hash($newRefresh), $this->refreshExpiry(), $now);
            $this->sessions->markRefreshTokenUsed((int) $row['Id'], $newId, $now);
            $this->sessions->touchSession((int) $row['SessionId'], $now);
            $this->audit->log('MEMBER', $piId, 'TOKEN_REFRESHED', 'auth_session', (int) $row['SessionId'], null, null, $ip, $userAgent);

            return [
                'AccessToken' => $this->jwt->issueAccessToken((string) $identity['Uuid'], (string) $row['SessionUuid'], self::ROLE_MEMBER),
                'RefreshToken' => $newRefresh,
                'ExpiresIn' => $this->jwt->accessTtl(),
            ];
        });

        if ($result === null) {
            throw ApiException::unauthenticated($reuseDetected ? 'Refresh token reuse detected; session revoked.' : 'Invalid or expired refresh token.');
        }
        if (isset($result['forbidden'])) {
            throw ApiException::forbidden('Account is not active.');
        }
        return $result;
    }

    // --------------------------------------------------------------- logout

    public function logout(AuthContext $auth, ?string $ip, ?string $userAgent): void
    {
        $this->transaction(function () use ($auth, $ip, $userAgent): void {
            $this->sessions->revokeSession($auth->sessionId, 'LOGOUT', $this->now());
            $this->audit->log('MEMBER', $auth->personalIdentityId, 'LOGOUT', 'auth_session', $auth->sessionId, null, null, $ip, $userAgent);
        });
    }

    // --------------------------------------------------------------- forgot

    /** @param array<string,mixed> $input */
    public function forgotPassword(array $input, ?string $ip, ?string $userAgent): string
    {
        $phone = AuthValidator::forgot($input);
        $identity = $this->identities->findByPhone($phone);

        if ($identity !== null && $identity['AccountStatus'] === 'ACTIVE') {
            $id = (int) $identity['Id'];
            $email = $identity['Email'];
            $this->transaction(function () use ($id, $identity, $email, $ip, $userAgent): void {
                $now = $this->now();
                if ($email === null || $email === '') {
                    // Only the email channel exists in the MVP (PRD §2.4); nothing to deliver to.
                    $this->audit->log('MEMBER', $id, 'PASSWORD_RESET_REQUESTED', 'personal_identity', $id, null,
                        ['Delivered' => false, 'Reason' => 'NO_EMAIL_ON_FILE'], $ip, $userAgent);
                    return;
                }
                $token = Random::token();
                $this->resetTokens->invalidateOpen($id, $now);
                $this->resetTokens->create($id, Random::hash($token), $this->resetExpiry(), $ip, $now);
                $this->audit->log('MEMBER', $id, 'PASSWORD_RESET_REQUESTED', 'personal_identity', $id, null,
                    ['Delivered' => true, 'Channel' => 'email'], $ip, $userAgent);

                $this->notifier->queue($id, new NotificationMessage(
                    channel: 'email',
                    to: (string) $email,
                    templateKey: 'auth.password_reset',
                    templateData: [
                        'FullName' => $identity['FullName'],
                        'ResetUrl' => $this->passwordResetUrl . '#token=' . $token,
                        'ExpiresInMinutes' => $this->resetTtlMinutes,
                        'Subject' => 'Reset your Digital Adashe password',
                    ],
                    subject: 'Reset your Digital Adashe password',
                    priority: 'high',
                    meta: ['personal_identity_id' => $id],
                ), 'Password reset link issued.');
            });
        }

        return self::FORGOT_MESSAGE;
    }

    // ---------------------------------------------------------------- reset

    /** @param array<string,mixed> $input */
    public function resetPassword(array $input, ?string $ip, ?string $userAgent): string
    {
        $in = AuthValidator::reset($input);
        $newHash = $this->hasher->hash($in['Password']);

        $ok = $this->transaction(function () use ($in, $newHash, $ip, $userAgent): bool {
            $now = $this->now();
            $row = $this->resetTokens->findUsableForUpdate(Random::hash($in['Token']), $now);
            if ($row === null) {
                return false;
            }
            $id = (int) $row['PersonalIdentityId'];
            $this->identities->updatePasswordHash($id, $newHash);
            $this->resetTokens->markUsed((int) $row['Id'], $now);
            $revoked = $this->sessions->revokeAllForIdentity($id, 'PASSWORD_RESET', $now);
            $this->audit->log('MEMBER', $id, 'PASSWORD_RESET_COMPLETED', 'personal_identity', $id, null,
                ['SessionsRevoked' => $revoked], $ip, $userAgent);
            return true;
        });

        if (!$ok) {
            throw ApiException::validation(['Token' => ['The reset token is invalid or has expired.']]);
        }
        return self::RESET_MESSAGE;
    }

    // ------------------------------------------------------------------- me

    /** @return array<string,mixed> */
    public function me(AuthContext $auth): array
    {
        $identity = $this->identities->findById($auth->personalIdentityId) ?? throw ApiException::unauthenticated();
        return [
            'Uuid' => $identity['Uuid'],
            'FullName' => $identity['FullName'],
            'Phone' => $identity['Phone'],
            'Email' => $identity['Email'],
            'KycStatus' => $identity['KycStatus'],
            'AccountStatus' => $identity['AccountStatus'],
            'WalletBalance' => (float) $identity['WalletBalance'],
            'TotalContributed' => (float) $identity['TotalContributed'],
            'TotalPayoutReceived' => (float) $identity['TotalPayoutReceived'],
            'BoardContributionCount' => $this->identities->countBoardContributions($auth->personalIdentityId),
        ];
    }

    // -------------------------------------------------------------- helpers

    /** @return array{AccessToken:string,RefreshToken:string,ExpiresIn:int} */
    private function issueTokens(int $personalIdentityId, string $personalIdentityUuid, ?string $ip, ?string $userAgent): array
    {
        $now = $this->now();
        $sessionUuid = Random::uuid();
        $sessionId = $this->sessions->createSession($sessionUuid, $personalIdentityId, $ip, $userAgent, $now);
        $refresh = Random::token();
        $this->sessions->createRefreshToken($sessionId, Random::hash($refresh), $this->refreshExpiry(), $now);

        return [
            'AccessToken' => $this->jwt->issueAccessToken($personalIdentityUuid, $sessionUuid, self::ROLE_MEMBER),
            'RefreshToken' => $refresh,
            'ExpiresIn' => $this->jwt->accessTtl(),
        ];
    }

    /** @param list<string> $columns */
    private function conflictFor(array $columns): ApiException
    {
        $details = [];
        foreach ($columns as $c) {
            $details[$c] = [match ($c) {
                'Phone' => 'The phone has already been taken.',
                'GovIdNumber' => 'The government ID number has already been registered.',
                'Email' => 'The email has already been taken.',
                default => 'The value has already been taken.',
            }];
        }
        return ApiException::conflict($details, 'A Personal Identity with these details already exists.');
    }

    private function columnFromDuplicateKey(string $message): string
    {
        return match (true) {
            str_contains($message, 'uq_pi_govid') => 'GovIdNumber',
            str_contains($message, 'uq_pi_email') => 'Email',
            default => 'Phone',
        };
    }

    private function now(): string
    {
        return DbTime::format($this->clock->now());
    }

    private function refreshExpiry(): string
    {
        return DbTime::format($this->clock->now()->modify('+' . $this->refreshTtlSeconds . ' seconds'));
    }

    private function resetExpiry(): string
    {
        return DbTime::format($this->clock->now()->modify('+' . $this->resetTtlMinutes . ' minutes'));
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
            $result = $fn();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
