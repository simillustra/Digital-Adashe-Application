<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Infrastructure\Security\PasswordHasher;
use Adashe\Infrastructure\Security\Random;
use Adashe\Tests\Support\ApiTestCase;

/**
 * Phase 4 supporting tests: staff login, RBAC, batch-run contract + audit, mark-paid audit/notification,
 * per-level amounts (fn_GetPayoutAmount), and the progression sweep (recovery when the job did not run).
 */
final class AdminPayoutApiTest extends ApiTestCase
{
    private const PASSWORD = 'Admin-Pass-123!';

    // ---------------------------------------------------------------- admin login

    public function testAdminLoginReturnsTokenAndIsAudited(): void
    {
        [$email, $id] = $this->admin('TREASURER');
        $r = $this->call('POST', '/api/v1/admin/auth/login', ['Email' => strtoupper($email), 'Password' => self::PASSWORD]);
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $d = $r['json']['data'];
        $this->assertSame(['AccessToken', 'RefreshToken', 'ExpiresIn', 'AdminUser'], array_keys($d));
        $this->assertSame(900, $d['ExpiresIn']);
        $this->assertSame('TREASURER', $d['AdminUser']['Role']);
        $this->assertArrayNotHasKey('PasswordHash', $d['AdminUser']);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM admin_session WHERE AdminUserId = ? AND RevokedAt IS NULL", [$id]));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'ADMIN_LOGIN_SUCCEEDED' AND ActorType = 'ADMIN' AND ActorId = ?", [$id]));
        $this->assertNotNull($this->scalar('SELECT LastLoginAt FROM admin_user WHERE Id = ?', [$id]));
    }

    public function testAdminLoginFailures(): void
    {
        [$email, $id] = $this->admin('TREASURER');
        $bad = $this->call('POST', '/api/v1/admin/auth/login', ['Email' => $email, 'Password' => 'wrong-password-1']);
        $this->assertSame(401, $bad['status']);
        $unknown = $this->call('POST', '/api/v1/admin/auth/login', ['Email' => 'nobody@adashe.test', 'Password' => 'wrong-password-1']);
        $this->assertSame(401, $unknown['status']);
        $this->assertSame($bad['json']['error']['message'], $unknown['json']['error']['message'], 'No account enumeration.');
        $this->assertSame(422, $this->call('POST', '/api/v1/admin/auth/login', ['Email' => ''])['status']);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'ADMIN_LOGIN_FAILED' AND ActorId = ?", [$id]));

        self::$pdo->prepare('UPDATE admin_user SET IsActive = 0 WHERE Id = ?')->execute([$id]);
        $this->assertSame(403, $this->call('POST', '/api/v1/admin/auth/login', ['Email' => $email, 'Password' => self::PASSWORD])['status']);
    }

    public function testAdminLoginIsRateLimited(): void
    {
        [$email] = $this->admin('TREASURER');
        $statuses = [];
        for ($i = 0; $i < 12; $i++) {
            $statuses[] = $this->call('POST', '/api/v1/admin/auth/login', ['Email' => $email, 'Password' => 'wrong-password-1'])['status'];
        }
        $this->assertContains(429, $statuses);
    }

    public function testAdminTokensAndMemberTokensAreNotInterchangeable(): void
    {
        $member = $this->verifiedMember();
        $this->assertSame(401, $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($member['token']))['status']);
        $admin = $this->login('SUPER_ADMIN');
        $this->assertSame(401, $this->call('GET', '/api/v1/me/board-contributions', null, self::bearer($admin))['status'],
            'Admin audience is rejected on member routes.');
    }

    public function testRevokedSessionOrDeactivatedAdminIsRejectedImmediately(): void
    {
        [$email, $id] = $this->admin('SUPER_ADMIN');
        $token = $this->loginAs($email);
        $this->assertSame(200, $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($token))['status']);

        self::$pdo->prepare('UPDATE admin_user SET IsActive = 0 WHERE Id = ?')->execute([$id]);
        $this->assertSame(403, $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($token))['status']);
        self::$pdo->prepare('UPDATE admin_user SET IsActive = 1 WHERE Id = ?')->execute([$id]);

        self::$pdo->prepare("UPDATE admin_session SET RevokedAt = NOW(3) WHERE AdminUserId = ?")->execute([$id]);
        $this->assertSame(401, $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($token))['status']);

        $fresh = $this->loginAs($email);
        self::$pdo->prepare("UPDATE admin_user SET Role = 'MEMBER_WELFARE' WHERE Id = ?")->execute([$id]);
        $this->assertSame(403, $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($fresh))['status'],
            'Role is read from admin_user, not trusted from the token.');
    }

    public function testRoleMatrix(): void
    {
        $expect = [
            'SUPER_ADMIN' => [200, true], 'CEO' => [200, false], 'TREASURER' => [200, true],
            'NETWORK_ADMIN' => [403, false], 'IDENTITY_OFFICER' => [403, false], 'RISK_MANAGER' => [403, false], 'MEMBER_WELFARE' => [403, false],
        ];
        foreach ($expect as $role => [$batch, $canMarkPaid]) {
            $token = $this->login($role);
            $this->assertSame($batch, $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($token))['status'], "$role batch-run");
            $mp = $this->call('POST', '/api/v1/admin/payouts/00000000-0000-4000-8000-000000000000/mark-paid', ['PaymentReference' => 'X-123'], self::bearer($token));
            $this->assertSame($canMarkPaid ? 404 : 403, $mp['status'], "$role mark-paid");
        }
    }

    // ---------------------------------------------------------------- batch-run

    public function testBatchRunContractAuditAndIdempotency(): void
    {
        $a = $this->network(4);    // A at L2 with 1250 CALCULATED
        $admin = $this->login('TREASURER');
        $pending = (string) $this->scalar("SELECT COALESCE(SUM(NetAmount),0.00) FROM payout_ledger WHERE Status = 'CALCULATED' AND Level <> 'L9'");
        $count = (int) $this->scalar("SELECT COUNT(*) FROM payout_ledger WHERE Status = 'CALCULATED' AND Level <> 'L9'");

        $r = $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($admin));
        $this->assertSame(200, $r['status']);
        $this->assertSame(['MovedToReady', 'TotalNetAmount'], array_keys($r['json']['data']));
        $this->assertSame($count, $r['json']['data']['MovedToReady']);
        $this->assertEquals((float) $pending, $r['json']['data']['TotalNetAmount']);
        $this->assertSame('READY', $this->scalar("SELECT Status FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$a['bcId']]));
        $audit = $this->row("SELECT ActorType, CAST(JSON_EXTRACT(NewValues, '$.MovedToReady') AS UNSIGNED) AS Moved,
            JSON_UNQUOTE(JSON_EXTRACT(NewValues, '$.TotalNetAmount')) AS Total
            FROM audit_log WHERE Action = 'PAYOUT_BATCH_RUN' ORDER BY Id DESC LIMIT 1");
        $this->assertSame('ADMIN', $audit['ActorType']);
        $this->assertSame($count, (int) $audit['Moved']);
        $this->assertSame($pending, $audit['Total']);

        $again = $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($admin));
        $this->assertSame(['MovedToReady' => 0, 'TotalNetAmount' => 0.0], $again['json']['data']);
    }

    public function testMarkPaidAuditsAdminAndSendsPayoutCredited(): void
    {
        $a = $this->network(4);
        $admin = $this->login('TREASURER');
        $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($admin));
        $p = $this->row("SELECT * FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$a['bcId']]);
        $r = $this->call('POST', "/api/v1/admin/payouts/{$p['Uuid']}/mark-paid", ['PaymentReference' => 'BANK-REF-20261015-001'],
            self::bearer($admin), '203.0.113.77');
        $this->assertSame(200, $r['status']);
        $d = $r['json']['data'];
        $this->assertSame('PAID', $d['Status']);
        $this->assertSame('BANK-REF-20261015-001', $d['PaymentReference']);
        $this->assertSame(1250.0, (float) $d['NetAmount']);
        $this->assertTrue($d['IsReferralBonus']);

        $audit = $this->row("SELECT * FROM audit_log WHERE Action = 'PAYOUT_MARKED_PAID' AND EntityId = ?", [$p['Id']]);
        $this->assertSame('ADMIN', $audit['ActorType']);
        $this->assertSame('203.0.113.77', $audit['IpAddress']);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PAYOUT_PAID' AND EntityId = ?", [$p['Id']]),
            'sp_RecordPayoutPaid audit row is kept too.');
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM notification WHERE PersonalIdentityId = ? AND TemplateKey = 'payout.credited' AND Status = 'SENT'", [$a['piId']]));
    }

    // ---------------------------------------------------------------- amounts + engine

    public function testPayoutAmountsPerLevelAreExactlyThePrdValues(): void
    {
        $expected = ['L2' => '1250.00', 'L3' => '7500.00', 'L4' => '5000.00', 'L5' => '15000.00', 'L6' => '12500.00',
            'L7' => '62500.00', 'L8' => '62500.00', 'L9' => '375000.00'];
        foreach ($expected as $level => $amount) {
            $this->assertSame($amount, (string) $this->scalar('SELECT fn_GetPayoutAmount(?)', [$level]), $level);
        }
        $this->assertSame(['1', '4', '8', '16', '32', '64', '128', '256', '512'], array_map(
            fn($n) => (string) $this->scalar('SELECT fn_GetMinPartnersForLevel(?)', ["L$n"]), range(1, 9)));
    }

    public function testSweepRecoversAdvancesWhenTheProgressionJobDidNotRun(): void
    {
        $this->boot(null, 'deferred');   // jobs are queued but never run (simulated crash after commit)
        $a = $this->network(4);
        $this->assertSame('L1', $this->scalar('SELECT CurrentLevel FROM board_contribution WHERE Id = ?', [$a['bcId']]));

        $stats = $this->app->progression->sweep();
        $this->assertGreaterThanOrEqual(1, $stats['advanced']);
        $this->assertSame('L2', $this->scalar('SELECT CurrentLevel FROM board_contribution WHERE Id = ?', [$a['bcId']]));
        $this->assertSame('1250.00', (string) $this->scalar("SELECT NetAmount FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$a['bcId']]));

        // running the queued jobs afterwards, and the sweep again, changes nothing
        $this->app->runDeferredJobs();
        $this->app->progression->sweep();
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM payout_ledger WHERE BoardContributionId = ?', [$a['bcId']]));
    }

    public function testOrganicBcDoesNotTriggerTheEngineButReferralsDo(): void
    {
        $a = $this->network(2);
        $this->assertSame('L1', $this->scalar('SELECT CurrentLevel FROM board_contribution WHERE Id = ?', [$a['bcId']]));
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'LEVEL_ADVANCED' AND EntityId = ?", [$a['bcId']]));
    }

    // ================================================================ helpers

    /** @return array{0:string,1:int} */
    private function admin(string $role): array
    {
        $email = strtolower($role) . '.' . bin2hex(random_bytes(4)) . '@adashe.test';
        self::$pdo->prepare('INSERT INTO admin_user (Uuid, FullName, Email, PasswordHash, Role, IsActive) VALUES (?, ?, ?, ?, ?, 1)')
            ->execute([Random::uuid(), "Test $role", $email, (new PasswordHasher(8192, 1, 1))->hash(self::PASSWORD), $role]);
        return [$email, (int) self::$pdo->lastInsertId()];
    }

    private function loginAs(string $email): string
    {
        $r = $this->call('POST', '/api/v1/admin/auth/login', ['Email' => $email, 'Password' => self::PASSWORD], [], '198.51.100.' . random_int(1, 250));
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        return $r['json']['data']['AccessToken'];
    }

    private function login(string $role): string
    {
        return $this->loginAs($this->admin($role)[0]);
    }

    /** Heap-ordered network of $n BCs; returns the root. @return array{bcId:int,piId:int,token:string} */
    private function network(int $n): array
    {
        $codes = [];
        $root = null;
        for ($i = 1; $i <= $n; $i++) {
            $m = $this->verifiedMember([], 'VERIFIED');
            $body = ['PaymentMethod' => 'CASH'] + ($i === 1 ? [] : ['ReferralCode' => $codes[intdiv($i, 2)]]);
            $r = $this->call('POST', '/api/v1/board-contributions', $body,
                self::bearer($m['token']) + ['Idempotency-Key' => self::newKey()], '192.0.2.' . $i);
            $this->assertSame(201, $r['status'], json_encode($r['json']));
            $codes[$i] = $r['json']['data']['ReferralCode'];
            if ($i === 1) {
                $root = ['bcId' => (int) $this->scalar('SELECT Id FROM board_contribution WHERE Uuid = ?', [$r['json']['data']['Uuid']]),
                    'piId' => $m['id'], 'token' => $m['token']];
            }
        }
        return $root;
    }
}
