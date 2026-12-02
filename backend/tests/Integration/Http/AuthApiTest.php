<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Infrastructure\RateLimit\DatabaseRateLimiter;
use Adashe\Tests\Support\ApiTestCase;

/**
 * Phase 2 — auth endpoints over the real HTTP stack + MySQL.
 * Required by PROGRESS Phase 2: register OK, duplicate phone, login OK/fail,
 * refresh rotation, forgot flow. Plus the security edge cases around them.
 */
final class AuthApiTest extends ApiTestCase
{
    // ============================================================ register

    public function testRegisterCreatesPendingIdentityAndReturnsTokens(): void
    {
        $input = self::registration(['NextOfKinName' => 'Chinedu Okonkwo', 'NextOfKinPhone' => '+2348098765432']);
        $r = $this->call('POST', '/api/v1/auth/register', $input);

        $this->assertSame(201, $r['status']);
        $data = $r['json']['data'];
        $this->assertSame(['PersonalIdentity', 'AccessToken', 'RefreshToken', 'ExpiresIn'], array_keys($data));
        $this->assertSame(['Uuid', 'FullName', 'Phone', 'KycStatus', 'AccountStatus'], array_keys($data['PersonalIdentity']));
        $this->assertSame('PENDING', $data['PersonalIdentity']['KycStatus']);
        $this->assertSame('ACTIVE', $data['PersonalIdentity']['AccountStatus']);
        $this->assertSame($input['Phone'], $data['PersonalIdentity']['Phone']);
        $this->assertSame(900, $data['ExpiresIn']);
        $this->assertCount(3, explode('.', $data['AccessToken']));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $data['RefreshToken']);

        $row = $this->row('SELECT * FROM personal_identity WHERE Uuid = ?', [$data['PersonalIdentity']['Uuid']]);
        $this->assertStringStartsWith('$argon2id$', $row['PasswordHash']);
        $this->assertSame('Chinedu Okonkwo', $row['NextOfKinName']);
        $this->assertSame('+2348098765432', $row['NextOfKinPhone']);
        $this->assertSame(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM audit_log WHERE Action = 'MEMBER_REGISTERED' AND EntityId = ? AND ActorType = 'MEMBER' AND IpAddress = '203.0.113.10'",
            [$row['Id']]));
    }

    public function testRegisterResponseNeverContainsSecrets(): void
    {
        $r = $this->call('POST', '/api/v1/auth/register', self::registration());
        $raw = (string) $r['response']->getBody();
        foreach (['Password', 'SecurePass1!', 'argon2', 'GovIdNumber', 'PasswordHash'] as $needle) {
            $this->assertStringNotContainsString($needle, $raw);
        }
    }

    public function testRegisterIgnoresKycAndStatusFieldsInBody(): void
    {
        $r = $this->call('POST', '/api/v1/auth/register', self::registration([
            'KycStatus' => 'VERIFIED', 'AccountStatus' => 'SUSPENDED', 'WalletBalance' => 999999,
        ]));
        $this->assertSame(201, $r['status']);
        $row = $this->row('SELECT KycStatus, AccountStatus, WalletBalance FROM personal_identity WHERE Uuid = ?',
            [$r['json']['data']['PersonalIdentity']['Uuid']]);
        $this->assertSame(['KycStatus' => 'PENDING', 'AccountStatus' => 'ACTIVE', 'WalletBalance' => '0.00'], $row);
    }

    public function testRegisterRejectsMarkupInNames(): void
    {
        $r = $this->call('POST', '/api/v1/auth/register', self::registration(['FullName' => 'Ngozi <b>Eze</b>']));
        $this->assertSame(422, $r['status']);
        $this->assertArrayHasKey('FullName', $r['json']['error']['details']);
    }

    public function testWelcomeEmailIsQueuedSentAndLogged(): void
    {
        $m = $this->registerMember();
        $this->assertCount(1, $this->mails);
        $mail = $this->mails[0];
        $this->assertSame($m['input']['Email'], $mail['to']);
        $this->assertStringContainsString('Content-type: text/html; charset=UTF-8', $mail['headers']);
        $this->assertStringContainsString('<!DOCTYPE html>', $mail['html']);
        $this->assertStringContainsString('Adaobi Okonkwo', $mail['html']);
        $this->assertStringContainsString('PENDING', $mail['html']);

        $n = $this->row("SELECT * FROM notification WHERE PersonalIdentityId = ? AND TemplateKey = 'auth.welcome'",
            [$this->identityId($m['data']['PersonalIdentity']['Uuid'])]);
        $this->assertSame('EMAIL', $n['Channel']);
        $this->assertSame('SENT', $n['Status']);
        $this->assertSame(1, (int) $n['Attempts']);
        $this->assertNotNull($n['SentAt']);
        $this->assertNotNull($n['ProviderMessageId']);
    }

    public function testFailedMailIsRecordedAndDoesNotBreakRegistration(): void
    {
        $this->mailSucceeds = false;
        $m = $this->registerMember();
        $n = $this->row("SELECT Status, ErrorMessage FROM notification WHERE PersonalIdentityId = ? AND TemplateKey = 'auth.welcome'",
            [$this->identityId($m['data']['PersonalIdentity']['Uuid'])]);
        $this->assertSame(['Status' => 'FAILED', 'ErrorMessage' => 'mail() returned false'], $n);
    }

    public function testRegisterWithoutEmailSendsNoWelcome(): void
    {
        $input = self::registration();
        unset($input['Email']);
        $r = $this->call('POST', '/api/v1/auth/register', $input);
        $this->assertSame(201, $r['status']);
        $this->assertSame([], $this->mails);
    }

    public function testDuplicatePhoneReturns409(): void
    {
        $first = $this->registerMember();
        $r = $this->call('POST', '/api/v1/auth/register', self::registration(['Phone' => $first['input']['Phone']]));
        $this->assertSame(409, $r['status']);
        $this->assertSame('CONFLICT', $r['json']['error']['code']);
        $this->assertSame(['Phone'], array_keys($r['json']['error']['details']));
    }

    public function testDuplicatePhoneIsDetectedAfterNormalisation(): void
    {
        $first = $this->registerMember();
        $spaced = substr($first['input']['Phone'], 0, 4) . ' ' . substr($first['input']['Phone'], 4, 3) . '-' . substr($first['input']['Phone'], 7);
        $r = $this->call('POST', '/api/v1/auth/register', self::registration(['Phone' => $spaced]));
        $this->assertSame(409, $r['status']);
    }

    public function testDuplicateGovIdNumberReturns409(): void
    {
        $first = $this->registerMember(['GovIdType' => 'Passport', 'GovIdNumber' => 'a' . random_int(10000000, 99999999)]);
        $r = $this->call('POST', '/api/v1/auth/register', self::registration([
            'GovIdType' => 'Passport', 'GovIdNumber' => strtoupper($first['input']['GovIdNumber']),
        ]));
        $this->assertSame(409, $r['status']);
        $this->assertSame(['GovIdNumber'], array_keys($r['json']['error']['details']));
    }

    public function testRegisterValidationErrorsReturn422PerField(): void
    {
        $r = $this->call('POST', '/api/v1/auth/register', [
            'FullName' => 'A', 'Phone' => '08012345678', 'Email' => 'not-an-email', 'GovIdType' => 'BVN',
            'GovIdNumber' => '1', 'Password' => 'short', 'PasswordConfirmation' => 'short',
        ]);
        $this->assertSame(422, $r['status']);
        $this->assertSame('VALIDATION_ERROR', $r['json']['error']['code']);
        foreach (['FullName', 'Phone', 'Email', 'GovIdType', 'GovIdNumber', 'Password'] as $field) {
            $this->assertArrayHasKey($field, $r['json']['error']['details'], $field);
        }
    }

    public function testPasswordConfirmationMustMatch(): void
    {
        $r = $this->call('POST', '/api/v1/auth/register', self::registration(['PasswordConfirmation' => 'SecurePass2!']));
        $this->assertSame(422, $r['status']);
        $this->assertArrayHasKey('PasswordConfirmation', $r['json']['error']['details']);
    }

    public function testMalformedJsonReturns400(): void
    {
        $r = $this->call('POST', '/api/v1/auth/register', '{"FullName": ');
        $this->assertSame(400, $r['status']);
        $r = $this->call('POST', '/api/v1/auth/register', '["a list"]');
        $this->assertSame(400, $r['status']);
    }

    // =============================================================== login

    public function testLoginSucceeds(): void
    {
        $m = $this->registerMember();
        $r = $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'SecurePass1!']);
        $this->assertSame(200, $r['status']);
        $d = $r['json']['data'];
        $this->assertSame(['AccessToken', 'RefreshToken', 'ExpiresIn', 'PersonalIdentity'], array_keys($d));
        $this->assertSame(['Uuid', 'FullName', 'KycStatus'], array_keys($d['PersonalIdentity']));
        $this->assertSame(900, $d['ExpiresIn']);
        $this->assertNotSame($m['data']['RefreshToken'], $d['RefreshToken']);
        $this->assertSame(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM audit_log WHERE Action = 'LOGIN_SUCCEEDED' AND EntityId = ?",
            [$this->identityId($d['PersonalIdentity']['Uuid'])]));
    }

    public function testLoginFailsWithWrongPasswordAndUnknownPhoneIdentically(): void
    {
        $m = $this->registerMember();
        $wrong = $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'WrongPass1!']);
        $unknown = $this->call('POST', '/api/v1/auth/login', ['Phone' => self::uniquePhone(), 'Password' => 'WrongPass1!']);

        $this->assertSame(401, $wrong['status']);
        $this->assertSame(401, $unknown['status']);
        $this->assertSame($wrong['json'], $unknown['json']);   // no account enumeration
        $this->assertSame('UNAUTHENTICATED', $wrong['json']['error']['code']);
        $this->assertSame('Bearer', $wrong['response']->getHeaderLine('WWW-Authenticate'));
    }

    public function testSuspendedAccountGets403OnlyWithCorrectPassword(): void
    {
        $m = $this->registerMember();
        self::$pdo->prepare("UPDATE personal_identity SET AccountStatus = 'SUSPENDED' WHERE Uuid = ?")
            ->execute([$m['data']['PersonalIdentity']['Uuid']]);

        $bad = $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'WrongPass1!']);
        $this->assertSame(401, $bad['status']);
        $good = $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'SecurePass1!']);
        $this->assertSame(403, $good['status']);
        $this->assertSame('FORBIDDEN', $good['json']['error']['code']);

        // Existing access tokens stop working too.
        $me = $this->call('GET', '/api/v1/auth/me', null, self::bearer($m['data']['AccessToken']));
        $this->assertSame(403, $me['status']);
    }

    // ============================================================ refresh

    public function testRefreshRotatesTokens(): void
    {
        $m = $this->registerMember();
        $this->clock->advance('+60 seconds');
        $r = $this->call('POST', '/api/v1/auth/refresh', ['RefreshToken' => $m['data']['RefreshToken']]);

        $this->assertSame(200, $r['status']);
        $this->assertSame(['AccessToken', 'RefreshToken', 'ExpiresIn'], array_keys($r['json']['data']));
        $this->assertNotSame($m['data']['RefreshToken'], $r['json']['data']['RefreshToken']);
        $this->assertNotSame($m['data']['AccessToken'], $r['json']['data']['AccessToken']);
        $this->assertSame(200, $this->call('GET', '/api/v1/auth/me', null, self::bearer($r['json']['data']['AccessToken']))['status']);

        // New token works once more; only hashes are stored.
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM refresh_token WHERE TokenHash = ?', [$r['json']['data']['RefreshToken']]));
        $r2 = $this->call('POST', '/api/v1/auth/refresh', ['RefreshToken' => $r['json']['data']['RefreshToken']]);
        $this->assertSame(200, $r2['status']);
    }

    public function testReusedRefreshTokenRevokesTheWholeSession(): void
    {
        $m = $this->registerMember();
        $rotated = $this->call('POST', '/api/v1/auth/refresh', ['RefreshToken' => $m['data']['RefreshToken']])['json']['data'];

        // Attacker replays the old token.
        $replay = $this->call('POST', '/api/v1/auth/refresh', ['RefreshToken' => $m['data']['RefreshToken']]);
        $this->assertSame(401, $replay['status']);

        // Legitimate holder is logged out too: new refresh + access tokens are dead.
        $this->assertSame(401, $this->call('POST', '/api/v1/auth/refresh', ['RefreshToken' => $rotated['RefreshToken']])['status']);
        $this->assertSame(401, $this->call('GET', '/api/v1/auth/me', null, self::bearer($rotated['AccessToken']))['status']);
        $this->assertSame(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM audit_log WHERE Action = 'REFRESH_TOKEN_REUSE_DETECTED' AND CAST(JSON_EXTRACT(NewValues, '$.PersonalIdentityId') AS UNSIGNED) = ?",
            [$this->identityId($m['data']['PersonalIdentity']['Uuid'])]));
    }

    public function testRefreshTokenExpiresAfter30Days(): void
    {
        $m = $this->registerMember();
        $this->clock->advance('+2592001 seconds');
        $this->assertSame(401, $this->call('POST', '/api/v1/auth/refresh', ['RefreshToken' => $m['data']['RefreshToken']])['status']);
    }

    public function testUnknownRefreshTokenIs401(): void
    {
        $r = $this->call('POST', '/api/v1/auth/refresh', ['RefreshToken' => str_repeat('A', 43)]);
        $this->assertSame(401, $r['status']);
        $this->assertSame(422, $this->call('POST', '/api/v1/auth/refresh', [])['status']);
    }

    // ============================================================ access / me

    public function testMeReturnsIdentitySummary(): void
    {
        $m = $this->registerMember();
        $r = $this->call('GET', '/api/v1/auth/me', null, self::bearer($m['data']['AccessToken']));
        $this->assertSame(200, $r['status']);
        $this->assertSame([
            'Uuid' => $m['data']['PersonalIdentity']['Uuid'],
            'FullName' => 'Adaobi Okonkwo',
            'Phone' => $m['input']['Phone'],
            'Email' => $m['input']['Email'],
            'KycStatus' => 'PENDING',
            'AccountStatus' => 'ACTIVE',
            'WalletBalance' => 0.0,          // money is a JSON number, as in the PRD examples
            'TotalContributed' => 0.0,
            'TotalPayoutReceived' => 0.0,
            'BoardContributionCount' => 0,
        ], $r['json']['data']);
    }

    public function testMeRequiresAValidBearerToken(): void
    {
        $m = $this->registerMember();
        $this->assertSame(401, $this->call('GET', '/api/v1/auth/me')['status']);
        $this->assertSame(401, $this->call('GET', '/api/v1/auth/me', null, ['Authorization' => 'Basic abc'])['status']);

        [$h, $p, $s] = explode('.', $m['data']['AccessToken']);
        $claims = json_decode(base64_decode(strtr($p, '-_', '+/')), true);
        $claims['sub'] = '00000000-0000-4000-8000-000000000000';
        $forged = $h . '.' . rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=') . '.' . $s;
        $this->assertSame(401, $this->call('GET', '/api/v1/auth/me', null, self::bearer($forged))['status']);

        $none = rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=') . '.' . $p . '.';
        $this->assertSame(401, $this->call('GET', '/api/v1/auth/me', null, self::bearer($none))['status']);
    }

    public function testAccessTokenExpiresAfter15Minutes(): void
    {
        $m = $this->registerMember();
        $this->clock->advance('+899 seconds');
        $this->assertSame(200, $this->call('GET', '/api/v1/auth/me', null, self::bearer($m['data']['AccessToken']))['status']);
        $this->clock->advance('+2 seconds');
        $this->assertSame(401, $this->call('GET', '/api/v1/auth/me', null, self::bearer($m['data']['AccessToken']))['status']);
    }

    // ============================================================== logout

    public function testLogoutRevokesRefreshAndAccessTokens(): void
    {
        $m = $this->registerMember();
        $r = $this->call('POST', '/api/v1/auth/logout', null, self::bearer($m['data']['AccessToken']));
        $this->assertSame(204, $r['status']);
        $this->assertSame('', (string) $r['response']->getBody());

        $this->assertSame(401, $this->call('POST', '/api/v1/auth/refresh', ['RefreshToken' => $m['data']['RefreshToken']])['status']);
        $this->assertSame(401, $this->call('GET', '/api/v1/auth/me', null, self::bearer($m['data']['AccessToken']))['status']);
        $this->assertSame(401, $this->call('POST', '/api/v1/auth/logout')['status']);
    }

    public function testLogoutOnlyEndsTheCurrentSession(): void
    {
        $m = $this->registerMember();
        $other = $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'SecurePass1!'])['json']['data'];
        $this->call('POST', '/api/v1/auth/logout', null, self::bearer($m['data']['AccessToken']));
        $this->assertSame(200, $this->call('GET', '/api/v1/auth/me', null, self::bearer($other['AccessToken']))['status']);
    }

    // ================================================== forgot / reset flow

    public function testForgotAndResetPasswordFlow(): void
    {
        $m = $this->registerMember();
        $this->mails = [];
        $piId = $this->identityId($m['data']['PersonalIdentity']['Uuid']);

        $f = $this->call('POST', '/api/v1/auth/password/forgot', ['Phone' => $m['input']['Phone']]);
        $this->assertSame(200, $f['status']);
        $this->assertSame(['Message' => 'If the account exists, a reset link has been sent.'], $f['json']['data']);

        // Email sent via PhpMailAdapter with the auth.password_reset template
        $this->assertCount(1, $this->mails);
        $this->assertSame($m['input']['Email'], $this->mails[0]['to']);
        $this->assertStringContainsString('http://localhost:4200/reset-password#token=', $this->mails[0]['html']);
        $token = $this->tokenFromLastMail();
        $this->assertSame('SENT', $this->scalar(
            "SELECT Status FROM notification WHERE PersonalIdentityId = ? AND TemplateKey = 'auth.password_reset'", [$piId]));
        // Raw token is never stored, and never in the notification body.
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM password_reset_token WHERE TokenHash = ?', [$token]));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM password_reset_token WHERE TokenHash = ?', [hash('sha256', $token)]));
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM notification WHERE Body LIKE ?', ['%' . $token . '%']));
        $this->assertSame(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM audit_log WHERE Action = 'PASSWORD_RESET_REQUESTED' AND EntityId = ?", [$piId]));

        $reset = $this->call('POST', '/api/v1/auth/password/reset', [
            'Token' => $token, 'Password' => 'NewSecurePass1!', 'PasswordConfirmation' => 'NewSecurePass1!',
        ]);
        $this->assertSame(200, $reset['status']);
        $this->assertSame(['Message' => 'Password updated successfully.'], $reset['json']['data']);
        $this->assertSame(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM audit_log WHERE Action = 'PASSWORD_RESET_COMPLETED' AND EntityId = ?", [$piId]));

        // Old password fails, new works; old sessions are revoked.
        $this->assertSame(401, $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'SecurePass1!'])['status']);
        $this->assertSame(200, $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'NewSecurePass1!'])['status']);
        $this->assertSame(401, $this->call('GET', '/api/v1/auth/me', null, self::bearer($m['data']['AccessToken']))['status']);
        $this->assertSame(401, $this->call('POST', '/api/v1/auth/refresh', ['RefreshToken' => $m['data']['RefreshToken']])['status']);

        // Single use.
        $again = $this->call('POST', '/api/v1/auth/password/reset', [
            'Token' => $token, 'Password' => 'Another1Pass!', 'PasswordConfirmation' => 'Another1Pass!',
        ]);
        $this->assertSame(422, $again['status']);
        $this->assertArrayHasKey('Token', $again['json']['error']['details']);
    }

    public function testForgotForUnknownPhoneLooksIdenticalAndSendsNothing(): void
    {
        $this->mails = [];
        $r = $this->call('POST', '/api/v1/auth/password/forgot', ['Phone' => self::uniquePhone()]);
        $this->assertSame(200, $r['status']);
        $this->assertSame(['Message' => 'If the account exists, a reset link has been sent.'], $r['json']['data']);
        $this->assertSame([], $this->mails);
    }

    public function testResetTokenExpiresAfter60Minutes(): void
    {
        $m = $this->registerMember();
        $this->call('POST', '/api/v1/auth/password/forgot', ['Phone' => $m['input']['Phone']]);
        $token = $this->tokenFromLastMail();
        $this->clock->advance('+61 minutes');
        $r = $this->call('POST', '/api/v1/auth/password/reset', [
            'Token' => $token, 'Password' => 'NewSecurePass1!', 'PasswordConfirmation' => 'NewSecurePass1!',
        ]);
        $this->assertSame(422, $r['status']);
    }

    public function testNewForgotRequestInvalidatesThePreviousToken(): void
    {
        $m = $this->registerMember();
        $this->call('POST', '/api/v1/auth/password/forgot', ['Phone' => $m['input']['Phone']]);
        $first = $this->tokenFromLastMail();
        $this->call('POST', '/api/v1/auth/password/forgot', ['Phone' => $m['input']['Phone']]);
        $second = $this->tokenFromLastMail();
        $this->assertNotSame($first, $second);

        $body = fn(string $t) => ['Token' => $t, 'Password' => 'NewSecurePass1!', 'PasswordConfirmation' => 'NewSecurePass1!'];
        $this->assertSame(422, $this->call('POST', '/api/v1/auth/password/reset', $body($first))['status']);
        $this->assertSame(200, $this->call('POST', '/api/v1/auth/password/reset', $body($second))['status']);
    }

    // ========================================================= rate limits

    public function testLoginIsRateLimitedTo10PerMinutePerIp(): void
    {
        self::$pdo->exec('DELETE FROM rate_limit');
        $this->boot(new DatabaseRateLimiter(self::$pdo, $this->clock));   // the production limiter
        $ip = '198.51.100.' . random_int(1, 254);

        for ($i = 1; $i <= 10; $i++) {
            $r = $this->call('POST', '/api/v1/auth/login', ['Phone' => self::uniquePhone(), 'Password' => 'x'], [], $ip);
            $this->assertSame(401, $r['status'], "attempt $i");
        }
        $r = $this->call('POST', '/api/v1/auth/login', ['Phone' => self::uniquePhone(), 'Password' => 'x'], [], $ip);
        $this->assertSame(429, $r['status']);
        $this->assertSame('RATE_LIMITED', $r['json']['error']['code']);
        $this->assertGreaterThan(0, (int) $r['response']->getHeaderLine('Retry-After'));

        // Another IP is unaffected; the window resets after a minute.
        $this->assertSame(401, $this->call('POST', '/api/v1/auth/login', ['Phone' => self::uniquePhone(), 'Password' => 'x'], [], '192.0.2.1')['status']);
        $this->clock->advance('+60 seconds');
        $this->assertSame(401, $this->call('POST', '/api/v1/auth/login', ['Phone' => self::uniquePhone(), 'Password' => 'x'], [], $ip)['status']);

        // Raw IPs are not stored.
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM rate_limit WHERE BucketKey LIKE ?', ['%198.51%']));
    }

    public function testLoginIsAlsoRateLimitedPerPhoneAcrossIps(): void
    {
        $m = $this->registerMember();
        for ($i = 1; $i <= 10; $i++) {
            $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'Wrong1!xx'], [], "192.0.2.$i");
        }
        $r = $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'SecurePass1!'], [], '192.0.2.99');
        $this->assertSame(429, $r['status']);
    }

    public function testRegisterAndForgotAreRateLimited(): void
    {
        $ip = '198.51.100.200';
        for ($i = 1; $i <= 10; $i++) {
            $this->call('POST', '/api/v1/auth/password/forgot', ['Phone' => self::uniquePhone()], [], $ip);
            $this->call('POST', '/api/v1/auth/register', ['FullName' => 'x'], [], $ip);
        }
        $this->assertSame(429, $this->call('POST', '/api/v1/auth/password/forgot', ['Phone' => self::uniquePhone()], [], $ip)['status']);
        $this->assertSame(429, $this->call('POST', '/api/v1/auth/register', self::registration(), [], $ip)['status']);
    }

    // ============================================================ envelope

    public function testResponsesCarryRequestIdAndSecurityHeaders(): void
    {
        $id = '0b6e4f00-1111-4222-8333-444455556666';
        $r = $this->call('POST', '/api/v1/auth/login', ['Phone' => self::uniquePhone(), 'Password' => 'x'], ['X-Request-Id' => $id]);
        $res = $r['response'];
        $this->assertSame($id, $res->getHeaderLine('X-Request-Id'));
        $this->assertSame('application/json; charset=utf-8', $res->getHeaderLine('Content-Type'));
        $this->assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        $this->assertSame('nosniff', $res->getHeaderLine('X-Content-Type-Options'));

        // Non-UUID ids are replaced, never echoed (CR/LF is already rejected by PSR-7 itself).
        $bad = $this->call('GET', '/api/v1/auth/me', null, ['X-Request-Id' => '<script>alert(1)</script>']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $bad['response']->getHeaderLine('X-Request-Id'));
    }

    public function testUnknownRouteAndWrongMethod(): void
    {
        $this->assertSame(404, $this->call('GET', '/api/v1/nope')['status']);
        $r = $this->call('GET', '/api/v1/auth/login');
        $this->assertSame(405, $r['status']);
        $this->assertSame('POST', $r['response']->getHeaderLine('Allow'));
    }

    public function testOpenApiFragmentDocumentsExactlyTheRegisteredRoutes(): void
    {
        $yaml = (string) file_get_contents(dirname(__DIR__, 3) . '/openapi/fragments/auth.yaml');
        preg_match_all('#^  (/api/v1/[^:]+):\n    (get|post|put|patch|delete):#m', $yaml, $m, PREG_SET_ORDER);
        $documented = array_map(fn($x) => strtoupper($x[2]) . ' ' . $x[1], $m);
        $routed = array_map(fn($r) => $r['method'] . ' ' . $r['path'], $this->app->router->routeList());
        sort($documented);
        sort($routed);
        $this->assertSame($routed, $documented);
        $this->assertCount(7, $routed);
    }

    public function testNoMemberRouteCanChangeKycStatus(): void
    {
        $paths = array_column($this->app->router->routeList(), 'path');
        foreach ($paths as $p) {
            $this->assertStringNotContainsStringIgnoringCase('kyc', $p);
        }
    }
}
