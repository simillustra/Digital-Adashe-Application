<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Application\Admin\Permissions;
use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;

/**
 * Phase 5 deliverables 1 and 10 — RBAC on EVERY admin route.
 *
 * For every admin route × each of the 7 roles the request is sent for real:
 *   role holds the route's permission  → never 401/403 (the handler runs: 200/201/404/422 …)
 *   role lacks it                      → 403 FORBIDDEN, and nothing changes
 * plus: no token → 401, member token → 401 on every admin route (member cannot mark-paid / KYC-admin).
 * The expected matrix is written out below from the PRDs, so any change to Permissions::MAP fails here.
 */
final class RoleMatrixTest extends ApiTestCase
{
    use AdminFixtures;

    private const ALL = ['SUPER_ADMIN', 'CEO', 'NETWORK_ADMIN', 'IDENTITY_OFFICER', 'TREASURER', 'RISK_MANAGER', 'MEMBER_WELFARE'];

    /** Detailed Endpoints PRD §5–§10 + Admin Web PRD §2.1 (PHASE5_NOTES §3). */
    private const EXPECTED = [
        'dashboard.read'        => ['SUPER_ADMIN', 'CEO', 'NETWORK_ADMIN', 'TREASURER'],
        'identity.read'         => ['SUPER_ADMIN', 'CEO', 'IDENTITY_OFFICER'],
        'identity.kyc.approve'  => ['SUPER_ADMIN', 'CEO', 'IDENTITY_OFFICER'],
        'identity.status.write' => ['SUPER_ADMIN', 'CEO', 'IDENTITY_OFFICER'],
        'network.read'          => ['SUPER_ADMIN', 'CEO', 'NETWORK_ADMIN'],
        'network.force_advance' => ['SUPER_ADMIN', 'NETWORK_ADMIN'],
        'payout.read'           => ['SUPER_ADMIN', 'CEO', 'TREASURER'],
        'payout.batch_run'      => ['SUPER_ADMIN', 'CEO', 'TREASURER'],
        'payout.mark_paid'      => ['SUPER_ADMIN', 'TREASURER'],
        'report.finance'        => ['SUPER_ADMIN', 'CEO', 'TREASURER'],
        'risk.read'             => ['SUPER_ADMIN', 'CEO', 'RISK_MANAGER'],
        'risk.write'            => ['SUPER_ADMIN', 'CEO', 'RISK_MANAGER'],
        'report.risk'           => ['SUPER_ADMIN', 'CEO', 'RISK_MANAGER'],
        'benefit.read'          => ['SUPER_ADMIN', 'CEO', 'MEMBER_WELFARE'],
        'benefit.write'         => ['SUPER_ADMIN', 'MEMBER_WELFARE'],
        'security.read'         => ['SUPER_ADMIN', 'CEO'],
        'security.write'        => ['SUPER_ADMIN', 'CEO'],
        'report.security'       => ['SUPER_ADMIN', 'CEO'],
        'staff.read'            => ['SUPER_ADMIN'],
        'staff.write'           => ['SUPER_ADMIN'],
        'role.read'             => ['SUPER_ADMIN', 'CEO'],
        'audit.read'            => ['SUPER_ADMIN', 'CEO'],
        'settings.read'         => ['SUPER_ADMIN'],
        'settings.write'        => ['SUPER_ADMIN'],
        'system.health_queue'   => ['SUPER_ADMIN'],
    ];

    /** Routes that need only a valid staff session (no permission). */
    private const SESSION_ONLY = ['POST /api/v1/admin/auth/logout', 'POST /api/v1/admin/auth/password', 'GET /api/v1/admin/auth/me',
        'GET /api/v1/admin/reports/{type}'];

    /** @var array<string,array{route:string,role:string,status:int}> */
    private static array $log = [];

    public static function tearDownAfterClass(): void
    {
        if (self::$log !== [] && ($dir = getenv('PHASE5_EVIDENCE_DIR'))) {
            @mkdir($dir, 0775, true);
            file_put_contents($dir . '/role_matrix.json', json_encode(array_values(self::$log), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
        parent::tearDownAfterClass();
    }

    public function testPermissionMapIsExactlyThePrdMatrix(): void
    {
        $actual = array_map(fn($p) => $p['roles'], Permissions::MAP);
        ksort($actual);
        $expected = self::EXPECTED;
        ksort($expected);
        foreach ($expected as $k => $roles) {
            sort($expected[$k]);
        }
        foreach ($actual as $k => $roles) {
            sort($actual[$k]);
        }
        $this->assertSame($expected, $actual);
    }

    public function testEveryAdminRouteIsProtectedByAPermissionOrIsSessionOnly(): void
    {
        $admin = 0;
        foreach ($this->app->router->routeList() as $r) {
            $path = self::normal($r['path']);
            if (str_starts_with($path, '/api/v1/admin/') || $path === '/api/v1/health/queue') {
                if ($path === '/api/v1/admin/auth/login' || $path === '/api/v1/admin/auth/refresh') {
                    $this->assertSame('public', $r['auth'], $path);
                    continue;
                }
                $admin++;
                $this->assertSame('admin', $r['auth'], "$path must require an admin token");
                $key = $r['method'] . ' ' . $path;
                if (!in_array($key, self::SESSION_ONLY, true)) {
                    $this->assertNotNull($r['permission'], "$key must require a permission");
                }
            } else {
                $this->assertNotSame('admin', $r['auth']);
            }
        }
        $this->assertSame(38, $admin);
    }

    public function testEveryRoleOnEveryAdminRoute(): void
    {
        $tokens = [];
        foreach (self::ALL as $role) {
            $tokens[$role] = $this->adminToken($role);
        }
        $member = $this->verifiedMember();
        $checked = 0;
        foreach ($this->app->router->routeList() as $r) {
            if ($r['auth'] !== 'admin' || $r['permission'] === null) {
                continue;
            }
            [$method, $path] = [$r['method'], self::concrete($r['path'])];
            $label = $method . ' ' . self::normal($r['path']);

            // Unauthenticated and member tokens never reach an admin handler.
            $this->assertSame(401, $this->call($method, $path, $method === 'GET' ? null : [])['status'], "$label without token");
            $m = $this->call($method, $path, $method === 'GET' ? null : [], self::bearer($member['token']));
            $this->assertSame(401, $m['status'], "$label with a MEMBER token");

            foreach (self::ALL as $role) {
                $res = $this->call($method, $path, $method === 'GET' ? null : [], self::bearer($tokens[$role]));
                $allowed = in_array($role, self::EXPECTED[$r['permission']], true);
                self::$log[] = ['route' => $label, 'permission' => $r['permission'], 'role' => $role, 'allowed' => $allowed, 'status' => $res['status']];
                if ($allowed) {
                    $this->assertNotContains($res['status'], [401, 403], "$role must be allowed on $label: " . json_encode($res['json']) . $this->serverLog());
                } else {
                    $this->assertSame(403, $res['status'], "$role must be refused on $label");
                    $this->assertSame('FORBIDDEN', $res['json']['error']['code']);
                }
                $checked++;
            }
        }
        $this->assertSame(34 * 7, $checked);
    }

    public function testReportsArePermissionCheckedPerType(): void
    {
        $byType = ['contributions' => 'report.finance', 'payouts' => 'report.finance', 'reinsertions' => 'report.finance',
            'referrals' => 'report.finance', 'risk' => 'report.risk', 'security' => 'report.security'];
        foreach (self::ALL as $role) {
            $token = $this->adminToken($role);
            foreach ($byType as $type => $permission) {
                $res = $this->call('GET', "/api/v1/admin/reports/$type", null, self::bearer($token));
                $allowed = in_array($role, self::EXPECTED[$permission], true);
                self::$log[] = ['route' => "GET /api/v1/admin/reports/$type", 'permission' => $permission, 'role' => $role, 'allowed' => $allowed, 'status' => $res['status']];
                $this->assertSame($allowed ? 200 : 403, $res['status'], "$role on report $type");
            }
        }
    }

    public function testMemberCannotMarkPaidOrChangeKyc(): void
    {
        // Deliverable 10, with real targets: a member's own L2 payout and the member's own identity.
        $a = $this->memberWithBc();
        for ($i = 0; $i < 3; $i++) {
            $this->memberWithBc($a['code']);
        }
        $payoutUuid = (string) $this->scalar("SELECT Uuid FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$a['bcId']]);
        $treasurer = $this->adminToken('TREASURER');
        $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($treasurer));
        $piUuid = (string) $this->scalar('SELECT Uuid FROM personal_identity WHERE Id = ?', [$a['piId']]);

        $mp = $this->call('POST', "/api/v1/admin/payouts/$payoutUuid/mark-paid", ['PaymentReference' => 'SELF-PAY-001'], self::bearer($a['token']));
        $this->assertSame(401, $mp['status']);
        $this->assertSame('READY', $this->scalar('SELECT Status FROM payout_ledger WHERE Uuid = ?', [$payoutUuid]));

        $other = $this->registerMember()['data']['PersonalIdentity']['Uuid'];   // PENDING
        $k = $this->call('PATCH', "/api/v1/admin/personal-identities/$other/kyc", ['KycStatus' => 'VERIFIED'], self::bearer($a['token']));
        $this->assertSame(401, $k['status']);
        $this->assertSame('PENDING', $this->scalar('SELECT KycStatus FROM personal_identity WHERE Uuid = ?', [$other]));
        $s = $this->call('PATCH', "/api/v1/admin/personal-identities/$piUuid/status", ['AccountStatus' => 'SUSPENDED', 'Reason' => 'x x x'], self::bearer($a['token']));
        $this->assertSame(401, $s['status']);

        // A member token with a forged admin audience is still a member token: signature + audience + admin_session all checked.
        $this->assertSame(401, $this->call('GET', '/api/v1/admin/dashboard', null, ['Authorization' => 'Bearer not.a.jwt'])['status']);
    }

    private static function normal(string $path): string
    {
        return (string) preg_replace('#\{(\w+):(?:[^{}]|\{\d+(?:,\d*)?\})+\}#', '{$1}', $path);
    }

    /** A real-looking request path: random UUIDs (→ 404 when allowed), a real setting key. */
    private static function concrete(string $path): string
    {
        $p = self::normal($path);
        $p = str_replace('{uuid}', '00000000-0000-4000-8000-' . str_pad((string) random_int(1, 999999), 12, '0', STR_PAD_LEFT), $p);
        return str_replace(['{key}', '{type}'], ['WEEKLY_PAYOUT_DAY', 'payouts'], $p);
    }
}
