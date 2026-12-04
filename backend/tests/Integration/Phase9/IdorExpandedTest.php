<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Phase9;

use Adashe\Infrastructure\Security\JwtService;
use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;
use Adashe\Tests\Support\Phase9Evidence;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Builder;

/**
 * Phase 9 deliverable 2 — expanded IDOR / object-level authorisation suite (extends Phase 5 IdorTest).
 *
 * Every member route that takes an object id is called with ANOTHER member's object, and every list is checked
 * for leakage; plus mass assignment on PATCH /me, token confusion (member ↔ admin, refresh-as-access) and forged
 * tokens (alg none, wrong key, wrong audience, expired, swapped subject).
 */
final class IdorExpandedTest extends ApiTestCase
{
    use AdminFixtures;

    private const SUITE = 'security-idor';
    private const GHOST = '00000000-0000-4000-8000-00000000abcd';

    public static function tearDownAfterClass(): void
    {
        Phase9Evidence::flush(self::SUITE);
        parent::tearDownAfterClass();
    }

    public function testEveryBcScopedMemberRouteRefusesAnotherMembersBcExactlyLikeAMissingOne(): void
    {
        $a = $this->memberWithBc();
        $b = $this->memberWithBc($a['code']);       // B sits in A's downline: visible in A's tree, still not A's object
        $c = $this->memberWithBc();                 // C is unrelated
        $checked = [];
        foreach (['', '/status', '/tree', '/history', '/referrals'] as $suffix) {
            $own = $this->call('GET', "/api/v1/board-contributions/{$a['bcUuid']}$suffix", null, self::bearer($a['token']));
            $this->assertSame(200, $own['status'], "own$suffix");
            $ghost = $this->call('GET', '/api/v1/board-contributions/' . self::GHOST . $suffix, null, self::bearer($a['token']));
            $this->assertSame(404, $ghost['status']);
            foreach (['downline' => $b, 'unrelated' => $c] as $who => $other) {
                $r = $this->call('GET', "/api/v1/board-contributions/{$other['bcUuid']}$suffix", null, self::bearer($a['token']));
                $this->assertSame(404, $r['status'], "A → $who BC$suffix");
                $this->assertSame($ghost['json'], $r['json'], 'indistinguishable from a missing BC');
                $checked[] = "GET /board-contributions/{{$who}}$suffix → 404";
            }
        }
        Phase9Evidence::record(self::SUITE, 'BC-scoped routes with another member\'s BC', ['checks' => $checked]);
    }

    public function testListsOnlyEverContainTheCallersOwnRecords(): void
    {
        $a = $this->memberWithBc();
        $b = $this->memberWithBc($a['code']);
        for ($i = 0; $i < 2; $i++) {
            $this->memberWithBc($a['code']);          // A reaches L2 with HasReferred → A has a payout; B gets placed
        }
        $bPi = $b['piId'];
        $bWallet = (string) $this->scalar('SELECT Uuid FROM personal_identity WHERE Id = ?', [$bPi]);
        $lists = ['/api/v1/me/board-contributions', '/api/v1/me/payouts', '/api/v1/me/wallet/transactions', '/api/v1/me/notifications',
            '/api/v1/me/benefit-claims', '/api/v1/me', '/api/v1/me/wallet', '/api/v1/auth/me'];
        foreach ($lists as $path) {
            $r = $this->call('GET', $path, null, self::bearer($a['token']));
            $this->assertSame(200, $r['status'], $path);
            $body = json_encode($r['json']);
            $this->assertStringNotContainsString($b['bcUuid'], $body, "$path leaks B's BC");
            $this->assertStringNotContainsString($b['email'], $body, "$path leaks B's email");
            $this->assertStringNotContainsString($bWallet, $body, "$path leaks B's identity");
        }
        // payouts belong to A only
        foreach ($this->call('GET', '/api/v1/me/payouts', null, self::bearer($a['token']))['json']['data'] as $p) {
            $this->assertSame($a['bcUuid'], $p['BoardContributionUuid']);
        }
        Phase9Evidence::record(self::SUITE, 'Own-only lists', ['lists' => $lists]);
    }

    public function testNetworkViewsShowNamesNotPersonalData(): void
    {
        $a = $this->memberWithBc();
        $b = $this->memberWithBc($a['code']);
        $bp = $this->row('SELECT Phone, Email, GovIdNumber, WalletBalance FROM personal_identity WHERE Id = ?', [$b['piId']]);
        self::$pdo->prepare("UPDATE personal_identity SET BankAccountNumber = '0123456789', BankName = 'Leak Bank' WHERE Id = ?")->execute([$b['piId']]);
        foreach (['/tree?depth=4', '/referrals'] as $suffix) {
            $r = $this->call('GET', "/api/v1/board-contributions/{$a['bcUuid']}$suffix", null, self::bearer($a['token']));
            $this->assertSame(200, $r['status']);
            $body = json_encode($r['json']);
            $this->assertStringContainsString('Adaobi', $body, "$suffix shows the downline member's name");
            foreach ([$bp['Phone'], $bp['Email'], $bp['GovIdNumber'], '0123456789', 'Leak Bank'] as $secret) {
                $this->assertStringNotContainsString((string) $secret, $body, "$suffix leaks $secret");
            }
            foreach (['Phone', 'Email', 'GovIdNumber', 'BankAccountNumber', 'WalletBalance', 'PersonalIdentityId'] as $field) {
                $this->assertStringNotContainsString("\"$field\"", $body, "$suffix exposes $field");
            }
        }
        Phase9Evidence::record(self::SUITE, 'Tree / referrals expose no personal data of other members', [
            'fields never present' => 'Phone, Email, GovIdNumber, BankAccountNumber, WalletBalance, PersonalIdentityId']);
    }

    public function testMarkingAnotherMembersNotificationReadIs404AndChangesNothing(): void
    {
        $a = $this->verifiedMember();
        $b = $this->verifiedMember();
        $bNote = (int) $this->scalar('SELECT Id FROM notification WHERE PersonalIdentityId = ? ORDER BY Id LIMIT 1', [$b['id']]);
        $this->assertGreaterThan(0, $bNote, 'B has a notification (welcome)');
        $r = $this->call('POST', "/api/v1/me/notifications/$bNote/read", null, self::bearer($a['token']));
        $this->assertSame(404, $r['status']);
        $this->assertSame(0, (int) $this->scalar('SELECT IsRead FROM notification WHERE Id = ?', [$bNote]));
        $missing = $this->call('POST', '/api/v1/me/notifications/999999999/read', null, self::bearer($a['token']));
        $this->assertSame($missing['json'], $r['json']);
        $this->call('POST', '/api/v1/me/notifications/read-all', null, self::bearer($a['token']));
        $this->assertSame(0, (int) $this->scalar('SELECT IsRead FROM notification WHERE Id = ?', [$bNote]), "read-all touches only A's");
        Phase9Evidence::record(self::SUITE, 'Notifications', ['other member\'s id' => '404, unchanged', 'read-all' => 'own rows only']);
    }

    public function testPatchMeCannotSetProtectedFields(): void
    {
        $m = $this->verifiedMember([], 'PENDING');
        $before = $this->row('SELECT KycStatus, AccountStatus, WalletBalance, TotalContributed, Phone, FullName, GovIdNumber, Uuid FROM personal_identity WHERE Id = ?', [$m['id']]);
        $r = $this->call('PATCH', '/api/v1/me', [
            'KycStatus' => 'VERIFIED', 'AccountStatus' => 'ACTIVE', 'WalletBalance' => 9999999, 'TotalContributed' => 1,
            'Phone' => '+2348000000001', 'FullName' => 'Someone Else', 'GovIdNumber' => '12345678901', 'Uuid' => self::GHOST,
            'Id' => 1, 'PersonalIdentityId' => 1, 'Role' => 'SUPER_ADMIN', 'NextOfKinName' => 'Real Edit',
        ], self::bearer($m['token']));
        $this->assertContains($r['status'], [200, 422]);
        $after = $this->row('SELECT KycStatus, AccountStatus, WalletBalance, TotalContributed, Phone, FullName, GovIdNumber, Uuid FROM personal_identity WHERE Id = ?', [$m['id']]);
        $this->assertSame($before, $after, 'no protected field changed');
        Phase9Evidence::record(self::SUITE, 'PATCH /me mass assignment', ['status' => $r['status'],
            'unchanged' => 'KycStatus, AccountStatus, WalletBalance, TotalContributed, Phone, FullName, GovIdNumber, Uuid']);
    }

    public function testTokenConfusionAndForgedTokensAre401(): void
    {
        $m = $this->memberWithBc();
        $admin = $this->adminLogin('SUPER_ADMIN');
        $login = $this->call('POST', '/api/v1/auth/login', ['Phone' => $this->scalar('SELECT Phone FROM personal_identity WHERE Id = ?', [$m['piId']]), 'Password' => 'SecurePass1!']);
        $refresh = $login['json']['data']['RefreshToken'];
        $piUuid = (string) $this->scalar('SELECT Uuid FROM personal_identity WHERE Id = ?', [$m['piId']]);
        $other = $this->verifiedMember();
        $sid = (string) $this->scalar('SELECT s.Uuid FROM auth_session s WHERE s.PersonalIdentityId = ? AND s.RevokedAt IS NULL ORDER BY s.Id DESC LIMIT 1', [$m['piId']]);
        $cfg = self::config();
        $now = $this->clock->now();
        $forge = function (string $secret, string $aud, string $sub, string $sid, string $exp) use ($cfg, $now): string {
            return (new Builder(new JoseEncoder(), ChainedFormatter::default()))
                ->issuedBy($cfg->string('APP_URL'))->permittedFor($aud)->relatedTo($sub)->identifiedBy(bin2hex(random_bytes(8)))
                ->issuedAt($now)->canOnlyBeUsedAfter($now)->expiresAt($now->modify($exp))
                ->withClaim('Role', 'MEMBER')->withClaim('sid', $sid)
                ->getToken(new Sha256(), InMemory::plainText($secret))->toString();
        };
        $secret = $cfg->string('JWT_SECRET');
        $header = rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=');
        $payload = rtrim(strtr(base64_encode(json_encode(['sub' => $piUuid, 'sid' => $sid, 'Role' => 'MEMBER', 'aud' => 'digital-adashe-api',
            'iss' => $cfg->string('APP_URL'), 'exp' => $now->getTimestamp() + 600])), '+/', '-_'), '=');
        $cases = [
            'admin token on a member route' => $admin['token'],
            'refresh token used as access token' => $refresh,
            'alg=none' => "$header.$payload.",
            'signed with another key' => $forge(str_repeat('x', 48), 'digital-adashe-api', $piUuid, $sid, '+10 minutes'),
            'admin audience' => $forge($secret, 'digital-adashe-admin', $piUuid, $sid, '+10 minutes'),
            'expired' => $forge($secret, 'digital-adashe-api', $piUuid, $sid, '-1 minute'),
            'subject swapped to another member (valid key, own session)' => $forge($secret, 'digital-adashe-api', $other['uuid'], $sid, '+10 minutes'),
            'garbage' => 'not.a.jwt',
        ];
        $control = $forge($secret, 'digital-adashe-api', $piUuid, $sid, '+10 minutes');
        $this->assertSame(200, $this->call('GET', '/api/v1/me/wallet', null, self::bearer($control))['status'], 'control: a correctly signed token works');
        $results = [];
        foreach ($cases as $label => $token) {
            $r = $this->call('GET', "/api/v1/board-contributions/{$m['bcUuid']}", null, self::bearer($token));
            $this->assertSame(401, $r['status'], $label);
            $results[$label] = 401;
        }
        // member token on EVERY admin route
        $adminRoutes = 0;
        foreach ($this->app->router->routeList() as $route) {
            if ($route['auth'] !== 'admin') {
                continue;
            }
            $path = str_replace(['{uuid:[0-9a-fA-F-]{36}}', '{type:[a-z]+}', '{key:[A-Za-z0-9_]{1,100}}'], [self::GHOST, 'payouts', 'WEEKLY_PAYOUT_DAY'], $route['path']);
            $this->assertStringNotContainsString('{', $path);
            $this->assertSame(401, $this->call($route['method'], $path, $route['method'] === 'GET' ? null : [], self::bearer($m['token']))['status'], "member → {$route['method']} $path");
            $adminRoutes++;
        }
        $results["member token on all $adminRoutes admin routes"] = 401;
        Phase9Evidence::record(self::SUITE, 'Token confusion and forged tokens', $results);
    }

    public function testSuspendedMembersTokenStopsWorkingImmediately(): void
    {
        $m = $this->memberWithBc();
        $io = $this->adminToken('IDENTITY_OFFICER');
        $piUuid = (string) $this->scalar('SELECT Uuid FROM personal_identity WHERE Id = ?', [$m['piId']]);
        $this->assertSame(200, $this->call('PATCH', "/api/v1/admin/personal-identities/$piUuid/status",
            ['AccountStatus' => 'SUSPENDED', 'Reason' => 'Phase 9 IDOR suite'], self::bearer($io))['status']);
        $r = $this->call('GET', "/api/v1/board-contributions/{$m['bcUuid']}", null, self::bearer($m['token']));
        $this->assertContains($r['status'], [401, 403]);
        $this->assertSame(403 === $r['status'] ? 403 : 401, $this->createBc($m['token'])['status']);
        Phase9Evidence::record(self::SUITE, 'Suspended member', ['existing token' => (string) $r['status']]);
    }
}
