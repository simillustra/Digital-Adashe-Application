<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Phase9;

use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;
use Adashe\Tests\Support\Phase9Evidence;

/**
 * Phase 9 deliverable 4 — role matrix verified BY EFFECT for the sensitive actions:
 * KYC, mark-paid, force-advance, settings (+ staff role changes, deliverable 5's "role changes").
 *
 * For each of the 7 roles the real request is sent against a real target:
 *   allowed → 2xx and the state changes (and is audited);   refused → 403 FORBIDDEN and NOTHING changes.
 * Expected roles are written out from the PRDs (Detailed Endpoints PRD: KYC "SUPER_ADMIN, CEO, IDENTITY_OFFICER";
 * mark-paid TREASURER / SUPER_ADMIN; force-advance "Only SUPER_ADMIN or NETWORK_ADMIN"; settings and staff: Super Admin).
 */
final class RoleMatrixEffectsTest extends ApiTestCase
{
    use AdminFixtures;

    private const SUITE = 'security-role-matrix';
    private const ROLES = ['SUPER_ADMIN', 'CEO', 'NETWORK_ADMIN', 'IDENTITY_OFFICER', 'TREASURER', 'RISK_MANAGER', 'MEMBER_WELFARE'];
    private const EXPECTED = [
        'KYC approve' => ['SUPER_ADMIN', 'CEO', 'IDENTITY_OFFICER'],
        'mark-paid' => ['SUPER_ADMIN', 'TREASURER'],
        'force-advance' => ['SUPER_ADMIN', 'NETWORK_ADMIN'],
        'settings write' => ['SUPER_ADMIN'],
        'staff role change' => ['SUPER_ADMIN'],
    ];

    public static function tearDownAfterClass(): void
    {
        Phase9Evidence::flush(self::SUITE);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // many registrations from the test IP: rate limits are verified in AuthRateLimitTest, not here
        $this->boot(new class implements \Adashe\Infrastructure\RateLimit\RateLimiterInterface {
            public function hit(string $key, int $limit, int $windowSeconds): \Adashe\Infrastructure\RateLimit\RateLimitResult
            {
                return new \Adashe\Infrastructure\RateLimit\RateLimitResult(true, 1, 0);
            }
        });
    }

    public function testKycApproval(): void
    {
        $this->matrix('KYC approve', function (string $token, string $role): array {
            $m = $this->verifiedMember([], 'PENDING');
            $r = $this->call('PATCH', "/api/v1/admin/personal-identities/{$m['uuid']}/kyc", ['KycStatus' => 'VERIFIED'], self::bearer($token));
            return [$r, $this->scalar('SELECT KycStatus FROM personal_identity WHERE Id = ?', [$m['id']]), 'VERIFIED', 'PENDING',
                (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'KYC_VERIFIED' AND EntityId = ?", [$m['id']])];
        });
    }

    public function testMarkPaid(): void
    {
        $this->matrix('mark-paid', function (string $token, string $role): array {
            $a = $this->memberWithBc();
            for ($i = 0; $i < 3; $i++) {
                $this->memberWithBc($a['code']);        // A → L2 with HasReferred = 1 → 1250 bonus
            }
            $p = $this->row("SELECT Id, Uuid FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$a['bcId']]);
            $this->call('POST', '/api/v1/admin/payouts/batch-run', ['Levels' => ['L2']], self::bearer($this->adminToken('TREASURER')));
            $r = $this->call('POST', "/api/v1/admin/payouts/{$p['Uuid']}/mark-paid", ['PaymentReference' => "RM-$role"], self::bearer($token));
            $wallet = (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id = ?', [$a['piId']]);
            return [$r, $this->scalar('SELECT Status FROM payout_ledger WHERE Id = ?', [$p['Id']]) . " / wallet $wallet", 'PAID / wallet 1250.00',
                'READY / wallet 0.00', (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PAYOUT_MARKED_PAID' AND EntityId = ?", [$p['Id']])];
        });
    }

    public function testForceAdvance(): void
    {
        $this->matrix('force-advance', function (string $token, string $role): array {
            $a = $this->memberWithBc();
            $r = $this->call('POST', "/api/v1/admin/board-contributions/{$a['bcUuid']}/force-advance",
                ['NewLevel' => 'L2', 'Reason' => "Role matrix check by $role"], self::bearer($token));
            return [$r, $this->scalar('SELECT CurrentLevel FROM board_contribution WHERE Id = ?', [$a['bcId']]), 'L2', 'L1',
                (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'FORCE_ADVANCED' AND EntityId = ?", [$a['bcId']])];
        });
    }

    public function testSettingsWrite(): void
    {
        $this->matrix('settings write', function (string $token, string $role): array {
            self::$pdo->exec("UPDATE system_setting SET SettingValue = 'FRIDAY' WHERE SettingKey = 'WEEKLY_PAYOUT_DAY'");
            $before = (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'SETTING_UPDATED'");
            $r = $this->call('PATCH', '/api/v1/admin/settings/WEEKLY_PAYOUT_DAY', ['SettingValue' => 'MONDAY'], self::bearer($token));
            $value = $this->scalar("SELECT SettingValue FROM system_setting WHERE SettingKey = 'WEEKLY_PAYOUT_DAY'");
            self::$pdo->exec("UPDATE system_setting SET SettingValue = 'FRIDAY' WHERE SettingKey = 'WEEKLY_PAYOUT_DAY'");
            return [$r, $value, 'MONDAY', 'FRIDAY', (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'SETTING_UPDATED'") - $before];
        });
        // money constants stay locked even for SUPER_ADMIN
        $sa = $this->adminToken('SUPER_ADMIN');
        $this->assertSame(422, $this->call('PATCH', '/api/v1/admin/settings/PAYOUT_L9_GROSS', ['SettingValue' => '1.00'], self::bearer($sa))['status']);
        $this->assertSame('375000.00', $this->scalar("SELECT SettingValue FROM system_setting WHERE SettingKey = 'PAYOUT_L9_GROSS'"));
    }

    public function testStaffRoleChange(): void
    {
        $this->matrix('staff role change', function (string $token, string $role): array {
            $target = $this->createAdmin('MEMBER_WELFARE');
            $r = $this->call('PATCH', "/api/v1/admin/staff-users/{$target['uuid']}", ['Role' => 'TREASURER'], self::bearer($token));
            return [$r, $this->scalar('SELECT Role FROM admin_user WHERE Id = ?', [$target['id']]), 'TREASURER', 'MEMBER_WELFARE',
                (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'STAFF_ROLE_CHANGED' AND EntityId = ?", [$target['id']])];
        });
        // nobody can promote themselves
        foreach (['CEO', 'TREASURER'] as $role) {
            $me = $this->adminLogin($role);
            $this->assertSame(403, $this->call('PATCH', "/api/v1/admin/staff-users/{$me['uuid']}", ['Role' => 'SUPER_ADMIN'], self::bearer($me['token']))['status']);
            $this->assertSame($role, $this->scalar('SELECT Role FROM admin_user WHERE Id = ?', [$me['id']]));
        }
    }

    /**
     * @param \Closure(string,string):array{0:array,1:mixed,2:mixed,3:mixed,4:int} $attempt
     *        returns [response, state after, state if allowed, state if refused, audit rows]
     */
    private function matrix(string $action, \Closure $attempt): void
    {
        $rows = [];
        foreach (self::ROLES as $role) {
            [$r, $state, $ifAllowed, $ifRefused, $audit] = $attempt($this->adminToken($role), $role);
            $allowed = in_array($role, self::EXPECTED[$action], true);
            if ($allowed) {
                $this->assertContains($r['status'], [200, 201], "$role must be allowed to $action: " . json_encode($r['json']) . $this->serverLog());
                $this->assertSame($ifAllowed, $state, "$role: effect");
                $this->assertGreaterThanOrEqual(1, $audit, "$role: audited");
            } else {
                $this->assertSame(403, $r['status'], "$role must be refused $action");
                $this->assertSame('FORBIDDEN', $r['json']['error']['code']);
                $this->assertSame($ifRefused, $state, "$role: nothing changed");
                $this->assertSame(0, $audit, "$role: no audit row for a refused action");
            }
            $rows[$role] = ($allowed ? 'ALLOWED ' : 'REFUSED ') . $r['status'] . " → $state" . ($allowed ? " (audit rows: $audit)" : '');
        }
        // member tokens never get through either
        $member = $this->verifiedMember();
        $probe = ['KYC approve' => ['PATCH', "/api/v1/admin/personal-identities/{$member['uuid']}/kyc"],
            'mark-paid' => ['POST', '/api/v1/admin/payouts/00000000-0000-4000-8000-000000000001/mark-paid'],
            'force-advance' => ['POST', '/api/v1/admin/board-contributions/00000000-0000-4000-8000-000000000001/force-advance'],
            'settings write' => ['PATCH', '/api/v1/admin/settings/WEEKLY_PAYOUT_DAY'],
            'staff role change' => ['PATCH', '/api/v1/admin/staff-users/00000000-0000-4000-8000-000000000001']][$action];
        $this->assertSame(401, $this->call($probe[0], $probe[1], [], self::bearer($member['token']))['status']);
        $rows['MEMBER token'] = 'REFUSED 401';
        Phase9Evidence::record(self::SUITE, $action, $rows);
    }
}
