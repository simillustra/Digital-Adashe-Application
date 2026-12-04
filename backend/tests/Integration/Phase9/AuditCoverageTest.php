<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Phase9;

use Adashe\Infrastructure\Security\Random;
use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;
use Adashe\Tests\Support\Phase9Evidence;

/**
 * Phase 9 deliverable 5 — "Every state-changing action → audit_log" (non-negotiable), checked three ways:
 *
 *  1. ROUTE COVERAGE: every POST/PATCH/PUT/DELETE route the API exposes is listed below with a scenario; the test
 *     fails when a new state-changing route appears without one. Each scenario succeeds and must write the named
 *     audit action(s) with an actor and the client IP.
 *  2. MONEY / KYC / FORCE-ADVANCE / ROLE INVARIANTS: after a full money flow, every wallet credit, payout row,
 *     contribution, reinsertion, KYC change, force-advance and staff role change has its audit row.
 *  3. TAMPER RESISTANCE: audit_log is append-only (UPDATE / DELETE refused by the database).
 */
final class AuditCoverageTest extends ApiTestCase
{
    use AdminFixtures;
    use \Adashe\Tests\Support\PayInFixtures;

    /** POST routes that compute and return, but change nothing (so they write no audit row). */
    private const READ_ONLY_POSTS = ['POST /api/v1/payments/contribution/quote'];

    private const SUITE = 'security-audit';

    public static function tearDownAfterClass(): void
    {
        Phase9Evidence::flush(self::SUITE);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Phase 3B: payment providers enabled (simulated); the BC route keeps the declared gate for its own scenario.
        $this->bootPayIn(new class implements \Adashe\Infrastructure\RateLimit\RateLimiterInterface {
            public function hit(string $key, int $limit, int $windowSeconds): \Adashe\Infrastructure\RateLimit\RateLimitResult
            {
                return new \Adashe\Infrastructure\RateLimit\RateLimitResult(true, 1, 0);
            }
        }, 'DECLARED');
    }

    public function testEveryStateChangingRouteWritesAnAuditRow(): void
    {
        $scenarios = $this->scenarios();
        $routes = [];
        foreach ($this->app->router->routeList() as $r) {
            $route = $r['method'] . ' ' . self::normal($r['path']);
            if ($r['method'] !== 'GET' && !in_array($route, self::READ_ONLY_POSTS, true)) {
                $routes[] = $route;
            }
        }
        sort($routes);
        $listed = array_keys($scenarios);
        sort($listed);
        $this->assertSame($routes, $listed, 'every state-changing route has an audit scenario (add one for a new route)');

        $evidence = [];
        foreach ($scenarios as $route => $make) {
            [$method, $path, $body, $headers, $expected, $actorType] = $make();
            $before = (int) $this->scalar('SELECT COALESCE(MAX(Id), 0) FROM audit_log');
            $res = $this->call($method, $path, $body, $headers, '203.0.113.' . random_int(1, 254));
            $this->assertContains($res['status'], [200, 201, 202, 204], "$route: " . json_encode($res['json']) . $this->serverLog());
            $st = self::$pdo->prepare('SELECT Action, ActorType, ActorId, IpAddress FROM audit_log WHERE Id > ? ORDER BY Id');
            $st->execute([$before]);
            $rows = $st->fetchAll();
            $actions = array_column($rows, 'Action');
            foreach ((array) $expected as $action) {
                $this->assertContains($action, $actions, "$route must write $action (got: " . implode(', ', $actions) . ')');
                $row = $rows[array_search($action, $actions, true)];
                $this->assertSame($actorType, $row['ActorType'], "$route: actor type");
                if ($actorType !== 'SYSTEM') {
                    $this->assertNotNull($row['ActorId'], "$route: actor recorded");
                    $this->assertNotEmpty($row['IpAddress'], "$route: client IP recorded");
                }
            }
            $evidence[$route] = implode(', ', array_unique($actions));
        }
        Phase9Evidence::record(self::SUITE, 'State-changing routes → audit_log (' . count($evidence) . ' routes)', $evidence);
    }

    public function testMoneyKycForceAdvanceAndRoleChangesAllHaveAuditRows(): void
    {
        $sa = $this->adminToken('SUPER_ADMIN');
        $start = (int) $this->scalar('SELECT COALESCE(MAX(Id), 0) FROM audit_log');
        $firstPayout = (int) $this->scalar('SELECT COALESCE(MAX(Id), 0) FROM payout_ledger');
        $firstWt = (int) $this->scalar('SELECT COALESCE(MAX(Id), 0) FROM wallet_transaction');
        $firstBc = (int) $this->scalar('SELECT COALESCE(MAX(Id), 0) FROM board_contribution');

        // KYC (approve + reject), contributions with referrals (L2 bonus), force-advance to L9 (all payouts + reinsertion),
        // batch-run + mark-paid (wallet credit), staff role change
        $pending = $this->verifiedMember([], 'PENDING');
        $this->assertSame(200, $this->call('PATCH', "/api/v1/admin/personal-identities/{$pending['uuid']}/kyc", ['KycStatus' => 'VERIFIED'], self::bearer($sa))['status']);
        $rejected = $this->verifiedMember([], 'PENDING');
        $this->assertSame(200, $this->call('PATCH', "/api/v1/admin/personal-identities/{$rejected['uuid']}/kyc", ['KycStatus' => 'REJECTED', 'Reason' => 'Blurry ID'], self::bearer($sa))['status']);
        $a = $this->memberWithBc();
        for ($i = 0; $i < 3; $i++) {
            $this->memberWithBc($a['code']);
        }
        $b = $this->memberWithBc();
        foreach (['L2', 'L3', 'L4', 'L5', 'L6', 'L7', 'L8', 'L9'] as $level) {
            $this->assertSame(200, $this->call('POST', "/api/v1/admin/board-contributions/{$b['bcUuid']}/force-advance",
                ['NewLevel' => $level, 'Reason' => "Audit invariant run $level"], self::bearer($sa))['status']);
        }
        $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($sa));
        $l2 = (string) $this->scalar("SELECT Uuid FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$a['bcId']]);
        $this->assertSame(200, $this->call('POST', "/api/v1/admin/payouts/$l2/mark-paid", ['PaymentReference' => 'AUDIT-INV'], self::bearer($sa))['status']);
        $staff = $this->createAdmin('MEMBER_WELFARE');
        $this->assertSame(200, $this->call('PATCH', "/api/v1/admin/staff-users/{$staff['uuid']}", ['Role' => 'RISK_MANAGER'], self::bearer($sa))['status']);

        $q = fn(string $sql, array $p = []) => (int) $this->scalar($sql, $p);
        $checks = [
            // every payout row created here was audited with its amounts (LEVEL_ADVANCED.NewValues.PayoutLedgerId)
            'payout_ledger rows without a LEVEL_ADVANCED audit row' => $q(
                "SELECT COUNT(*) FROM payout_ledger p WHERE p.Id > ? AND NOT EXISTS (SELECT 1 FROM audit_log a WHERE a.Id > ? AND a.Action = 'LEVEL_ADVANCED'
                   AND JSON_EXTRACT(a.NewValues, '$.PayoutLedgerId') = p.Id)", [$firstPayout, $start]),
            // every wallet credit: a mark-paid (PAYOUT_MARKED_PAID + PAYOUT_PAID) or a reinsertion
            'wallet_transaction rows without a matching audit row' => $q(
                "SELECT COUNT(*) FROM wallet_transaction w WHERE w.Id > ? AND NOT EXISTS (SELECT 1 FROM audit_log a WHERE a.Id > ? AND (
                    (a.Action IN ('PAYOUT_MARKED_PAID', 'PAYOUT_PAID') AND a.EntityType = 'payout_ledger' AND a.EntityId = w.RelatedPayoutId)
                 OR (a.Action = 'REINSERTION_COMPLETED' AND a.EntityType = 'board_contribution' AND a.EntityId = (SELECT BoardContributionId FROM payout_ledger WHERE Id = w.RelatedPayoutId))))",
                [$firstWt, $start]),
            // every contribution (new BC or reinsertion cycle) is audited
            'board_contribution rows without BC_CREATED / REINSERTION_COMPLETED' => $q(
                "SELECT COUNT(*) FROM board_contribution b WHERE b.Id > ? AND NOT EXISTS (SELECT 1 FROM audit_log a WHERE a.Id > ? AND (
                    (a.Action = 'BC_CREATED' AND a.EntityId = b.Id) OR (a.Action = 'REINSERTION_COMPLETED' AND a.EntityId = b.ReinsertedFromBcId)))",
                [$firstBc, $start]),
            'KYC changes without KYC_VERIFIED / KYC_REJECTED' => 2 - $q(
                "SELECT COUNT(*) FROM audit_log WHERE Id > ? AND Action IN ('KYC_VERIFIED', 'KYC_REJECTED') AND EntityId IN (?, ?)", [$start, $pending['id'], $rejected['id']]),
            'force-advances without FORCE_ADVANCED (8 made)' => 8 - $q(
                "SELECT COUNT(*) FROM audit_log WHERE Id > ? AND Action = 'FORCE_ADVANCED' AND EntityId = ?", [$start, $b['bcId']]),
            'reinsertion without REINSERTION_COMPLETED' => 1 - $q(
                "SELECT COUNT(*) FROM audit_log WHERE Id > ? AND Action = 'REINSERTION_COMPLETED' AND EntityId = ?", [$start, $b['bcId']]),
            'role change without STAFF_ROLE_CHANGED (old → new)' => 1 - $q(
                "SELECT COUNT(*) FROM audit_log WHERE Id > ? AND Action = 'STAFF_ROLE_CHANGED' AND EntityId = ?
                   AND JSON_UNQUOTE(JSON_EXTRACT(OldValues, '$.Role')) = 'MEMBER_WELFARE' AND JSON_UNQUOTE(JSON_EXTRACT(NewValues, '$.Role')) = 'RISK_MANAGER'",
                [$start, $staff['id']]),
        ];
        foreach ($checks as $label => $missing) {
            $this->assertSame(0, $missing, $label);
        }
        // force-advance rows carry the reason and the acting staff member
        $fa = $this->row("SELECT ActorType, ActorId, NewValues FROM audit_log WHERE Id > ? AND Action = 'FORCE_ADVANCED' AND EntityId = ? ORDER BY Id DESC LIMIT 1", [$start, $b['bcId']]);
        $this->assertSame('ADMIN', $fa['ActorType']);
        $this->assertStringContainsString('Audit invariant run L9', (string) $fa['NewValues']);

        Phase9Evidence::record(self::SUITE, 'Money / KYC / force-advance / role-change invariants', array_map(fn($n) => "$n missing", $checks) + [
            'payout rows checked' => $q('SELECT COUNT(*) FROM payout_ledger WHERE Id > ?', [$firstPayout]),
            'wallet credits checked' => $q('SELECT COUNT(*) FROM wallet_transaction WHERE Id > ?', [$firstWt]),
            'contributions checked' => $q('SELECT COUNT(*) FROM board_contribution WHERE Id > ?', [$firstBc]),
        ]);
    }

    public function testAuditLogIsAppendOnly(): void
    {
        (new \Adashe\Infrastructure\Persistence\AuditLogger(self::$pdo))->log('SYSTEM', null, 'PHASE9_TAMPER_PROBE', null, null);
        $id = (int) $this->scalar('SELECT MAX(Id) FROM audit_log');
        $messages = [];
        foreach (["UPDATE audit_log SET Action = 'TAMPERED' WHERE Id = $id", "DELETE FROM audit_log WHERE Id = $id"] as $sql) {
            $refused = false;
            try {
                self::$pdo->exec($sql);
            } catch (\PDOException $e) {
                $refused = true;
                $messages[] = $e->getMessage();
            }
            $this->assertTrue($refused, "audit_log accepted: $sql");
        }
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM audit_log WHERE Id = ?', [$id]));
        foreach ($messages as $msg) {
            $this->assertStringContainsString('append-only', $msg);
        }
        $this->assertNotSame('TAMPERED', $this->scalar('SELECT Action FROM audit_log WHERE Id = ?', [$id]));
        Phase9Evidence::record(self::SUITE, 'audit_log append-only', ['UPDATE' => 'refused by trigger', 'DELETE' => 'refused by trigger']);
    }

    // ------------------------------------------------------------------ scenarios

    /** @return array<string,\Closure():array{0:string,1:string,2:mixed,3:array<string,string>,4:string|list<string>,5:string}> */
    private function scenarios(): array
    {
        $sa = fn() => $this->adminToken('SUPER_ADMIN');
        $memberLogin = function (): array {
            $m = $this->registerMember();
            return [$m, $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'SecurePass1!'])['json']['data']];
        };
        return [
            // ---- member auth
            'POST /api/v1/auth/register' => fn() => ['POST', '/api/v1/auth/register', self::registration(), [], 'MEMBER_REGISTERED', 'MEMBER'],
            'POST /api/v1/auth/login' => function () {
                $m = $this->registerMember();
                return ['POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'SecurePass1!'], [], 'LOGIN_SUCCEEDED', 'MEMBER'];
            },
            'POST /api/v1/auth/refresh' => function () use ($memberLogin) {
                [, $t] = $memberLogin();
                return ['POST', '/api/v1/auth/refresh', ['RefreshToken' => $t['RefreshToken']], [], 'TOKEN_REFRESHED', 'MEMBER'];
            },
            'POST /api/v1/auth/logout' => function () use ($memberLogin) {
                [, $t] = $memberLogin();
                return ['POST', '/api/v1/auth/logout', null, self::bearer($t['AccessToken']), 'LOGOUT', 'MEMBER'];
            },
            'POST /api/v1/auth/password/forgot' => function () {
                $m = $this->registerMember();
                return ['POST', '/api/v1/auth/password/forgot', ['Phone' => $m['input']['Phone']], [], 'PASSWORD_RESET_REQUESTED', 'MEMBER'];
            },
            'POST /api/v1/auth/password/reset' => function () {
                $m = $this->registerMember();
                $this->call('POST', '/api/v1/auth/password/forgot', ['Phone' => $m['input']['Phone']]);
                return ['POST', '/api/v1/auth/password/reset', ['Token' => $this->tokenFromLastMail(), 'Password' => 'BrandNew123!', 'PasswordConfirmation' => 'BrandNew123!'],
                    [], 'PASSWORD_RESET_COMPLETED', 'MEMBER'];
            },
            // ---- member actions
            'POST /api/v1/board-contributions' => function () {
                $m = $this->verifiedMember();
                return ['POST', '/api/v1/board-contributions', ['PaymentMethod' => 'CASH'], self::bearer($m['token']) + ['Idempotency-Key' => self::newKey()], 'BC_CREATED', 'MEMBER'];
            },
            // ---- Phase 3B pay-in
            'POST /api/v1/payments/contribution/initiate' => function () {
                $m = $this->verifiedMember();
                return ['POST', '/api/v1/payments/contribution/initiate', ['Provider' => 'paystack', 'IdempotencyKey' => self::newKey()],
                    self::bearer($m['token']), 'PAYMENT_INITIATED', 'MEMBER'];
            },
            'POST /api/v1/payments/intents/{uuid}/verify' => function () {
                $m = $this->verifiedMember();
                $i = $this->initiatePayIn($m['token']);
                $this->sim->settle($i['ProviderReference']);
                return ['POST', "/api/v1/payments/intents/{$i['PaymentIntentUuid']}/verify", null, self::bearer($m['token']),
                    ['PAYMENT_SUCCEEDED', 'BC_CREATED'], 'MEMBER'];
            },
            'POST /api/v1/webhooks/payin/{provider}' => function () {
                $m = $this->verifiedMember();
                $raw = self::paystackChargeSuccess($this->initiatePayIn($m['token']), paidAt: $this->clock->now()->format(DATE_ATOM));
                return ['POST', '/api/v1/webhooks/payin/paystack', $raw, self::paystackSignature($raw), 'PAYMENT_SUCCEEDED', 'SYSTEM'];
            },
            'PATCH /api/v1/me' => function () {
                $m = $this->verifiedMember();
                return ['PATCH', '/api/v1/me', ['NextOfKinName' => 'Audit Kin'], self::bearer($m['token']), 'PROFILE_UPDATED', 'MEMBER'];
            },
            'POST /api/v1/me/password' => function () {
                $m = $this->verifiedMember();
                return ['POST', '/api/v1/me/password', ['CurrentPassword' => 'SecurePass1!', 'Password' => 'NewSecure123!', 'PasswordConfirmation' => 'NewSecure123!'],
                    self::bearer($m['token']), 'PASSWORD_CHANGED', 'MEMBER'];
            },
            'POST /api/v1/me/notifications/read-all' => function () {
                $m = $this->verifiedMember();
                return ['POST', '/api/v1/me/notifications/read-all', null, self::bearer($m['token']), 'NOTIFICATIONS_READ_ALL', 'MEMBER'];
            },
            'POST /api/v1/me/notifications/{id}/read' => function () {
                $m = $this->verifiedMember();
                $id = (int) $this->scalar('SELECT Id FROM notification WHERE PersonalIdentityId = ? ORDER BY Id LIMIT 1', [$m['id']]);
                return ['POST', "/api/v1/me/notifications/$id/read", null, self::bearer($m['token']), 'NOTIFICATION_READ', 'MEMBER'];
            },
            'POST /api/v1/me/benefit-claims' => function () use ($sa) {
                $item = $this->call('POST', '/api/v1/admin/benefits', ['Name' => 'Audit Rice', 'Category' => 'FOOD', 'StockQuantity' => 5], self::bearer($sa()))['json']['data'];
                $m = $this->verifiedMember();
                return ['POST', '/api/v1/me/benefit-claims', ['BenefitItemId' => $item['Id'], 'Quantity' => 1], self::bearer($m['token']), 'BENEFIT_CLAIM_SUBMITTED', 'MEMBER'];
            },
            // ---- staff auth
            'POST /api/v1/admin/auth/login' => function () {
                $u = $this->createAdmin('CEO');
                return ['POST', '/api/v1/admin/auth/login', ['Email' => $u['email'], 'Password' => self::$adminPassword], [], 'ADMIN_LOGIN_SUCCEEDED', 'ADMIN'];
            },
            'POST /api/v1/admin/auth/refresh' => function () {
                $u = $this->adminLogin('CEO');
                return ['POST', '/api/v1/admin/auth/refresh', ['RefreshToken' => $u['refresh']], [], 'ADMIN_TOKEN_REFRESHED', 'ADMIN'];
            },
            'POST /api/v1/admin/auth/logout' => fn() => ['POST', '/api/v1/admin/auth/logout', null, self::bearer($this->adminToken('CEO')), 'ADMIN_LOGOUT', 'ADMIN'],
            'POST /api/v1/admin/auth/password' => fn() => ['POST', '/api/v1/admin/auth/password',
                ['CurrentPassword' => self::$adminPassword, 'Password' => 'Another-Pass-123', 'PasswordConfirmation' => 'Another-Pass-123'],
                self::bearer($this->adminToken('CEO')), 'ADMIN_PASSWORD_CHANGED', 'ADMIN'],
            // ---- KYC / members
            'PATCH /api/v1/admin/personal-identities/{uuid}/kyc' => function () use ($sa) {
                $m = $this->verifiedMember([], 'PENDING');
                return ['PATCH', "/api/v1/admin/personal-identities/{$m['uuid']}/kyc", ['KycStatus' => 'VERIFIED'], self::bearer($sa()), 'KYC_VERIFIED', 'ADMIN'];
            },
            'PATCH /api/v1/admin/personal-identities/{uuid}/status' => function () use ($sa) {
                $m = $this->verifiedMember();
                return ['PATCH', "/api/v1/admin/personal-identities/{$m['uuid']}/status", ['AccountStatus' => 'SUSPENDED', 'Reason' => 'Audit coverage'],
                    self::bearer($sa()), 'ACCOUNT_STATUS_CHANGED', 'ADMIN'];
            },
            // ---- network / money
            'POST /api/v1/admin/board-contributions/{uuid}/force-advance' => function () use ($sa) {
                $a = $this->memberWithBc();
                return ['POST', "/api/v1/admin/board-contributions/{$a['bcUuid']}/force-advance", ['NewLevel' => 'L2', 'Reason' => 'Audit coverage'],
                    self::bearer($sa()), 'FORCE_ADVANCED', 'ADMIN'];
            },
            'POST /api/v1/admin/payouts/batch-run' => fn() => ['POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($sa()), 'PAYOUT_BATCH_RUN', 'ADMIN'],
            'POST /api/v1/admin/payouts/{uuid}/mark-paid' => function () use ($sa) {
                $a = $this->memberWithBc();
                for ($i = 0; $i < 3; $i++) {
                    $this->memberWithBc($a['code']);
                }
                $this->call('POST', '/api/v1/admin/payouts/batch-run', ['Levels' => ['L2']], self::bearer($sa()));
                $p = (string) $this->scalar("SELECT Uuid FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$a['bcId']]);
                return ['POST', "/api/v1/admin/payouts/$p/mark-paid", ['PaymentReference' => 'AUDIT-' . random_int(1000, 9999)], self::bearer($sa()), 'PAYOUT_MARKED_PAID', 'ADMIN'];
            },
            'POST /api/v1/admin/risk-fund/allocate' => fn() => ['POST', '/api/v1/admin/risk-fund/allocate', ['Amount' => 1000.00, 'Description' => 'Audit coverage allocation'],
                self::bearer($sa()), 'RISK_FUND_ALLOCATION_RECORDED', 'ADMIN'],
            'PATCH /api/v1/admin/risk-claims/{uuid}' => function () use ($sa) {
                $uuid = Random::uuid();
                self::$pdo->prepare("INSERT INTO risk_claim (Uuid, PersonalIdentityId, Category, AmountRequested, Description) VALUES (?, NULL, 'DEATH', '1000.00', 'audit')")->execute([$uuid]);
                return ['PATCH', "/api/v1/admin/risk-claims/$uuid", ['Status' => 'UNDER_REVIEW'], self::bearer($sa()), 'RISK_CLAIM_UNDER_REVIEW', 'ADMIN'];
            },
            'POST /api/v1/admin/benefits' => fn() => ['POST', '/api/v1/admin/benefits', ['Name' => 'Audit Oil', 'Category' => 'FOOD'], self::bearer($sa()), 'BENEFIT_ITEM_CREATED', 'ADMIN'],
            'PATCH /api/v1/admin/benefit-claims/{uuid}' => function () use ($sa) {
                $item = $this->call('POST', '/api/v1/admin/benefits', ['Name' => 'Audit Beans', 'Category' => 'FOOD', 'StockQuantity' => 3], self::bearer($sa()))['json']['data'];
                $m = $this->verifiedMember();
                $c = $this->call('POST', '/api/v1/me/benefit-claims', ['BenefitItemId' => $item['Id'], 'Quantity' => 1], self::bearer($m['token']))['json']['data'];
                return ['PATCH', "/api/v1/admin/benefit-claims/{$c['Uuid']}", ['Status' => 'APPROVED'], self::bearer($sa()), 'BENEFIT_CLAIM_APPROVED', 'ADMIN'];
            },
            'POST /api/v1/admin/security-incidents' => fn() => ['POST', '/api/v1/admin/security-incidents',
                ['Title' => 'Audit coverage incident', 'Category' => 'CYBER', 'Severity' => 'LOW', 'Description' => 'test'], self::bearer($sa()), 'SECURITY_INCIDENT_CREATED', 'ADMIN'],
            'PATCH /api/v1/admin/security-incidents/{uuid}' => function () use ($sa) {
                $i = $this->call('POST', '/api/v1/admin/security-incidents', ['Title' => 'Audit coverage incident two', 'Category' => 'CYBER', 'Severity' => 'LOW', 'Description' => 'second test incident'],
                    self::bearer($sa()))['json']['data'];
                return ['PATCH', "/api/v1/admin/security-incidents/{$i['Uuid']}", ['Status' => 'INVESTIGATING'], self::bearer($sa()), 'SECURITY_INCIDENT_UPDATED', 'ADMIN'];
            },
            // ---- teams / settings
            'POST /api/v1/admin/staff-users' => fn() => ['POST', '/api/v1/admin/staff-users',
                ['FullName' => 'Audit Staff', 'Email' => 'audit.' . bin2hex(random_bytes(4)) . '@adashe.test', 'Role' => 'TREASURER'], self::bearer($sa()), 'STAFF_INVITED', 'ADMIN'],
            'PATCH /api/v1/admin/staff-users/{uuid}' => function () use ($sa) {
                $u = $this->createAdmin('TREASURER');
                return ['PATCH', "/api/v1/admin/staff-users/{$u['uuid']}", ['Role' => 'CEO'], self::bearer($sa()), 'STAFF_ROLE_CHANGED', 'ADMIN'];
            },
            'POST /api/v1/admin/staff-users/{uuid}/reset-password' => function () use ($sa) {
                $u = $this->createAdmin('TREASURER');
                return ['POST', "/api/v1/admin/staff-users/{$u['uuid']}/reset-password", null, self::bearer($sa()), 'STAFF_PASSWORD_RESET', 'ADMIN'];
            },
            'PATCH /api/v1/admin/settings/{key}' => fn() => ['PATCH', '/api/v1/admin/settings/WEEKLY_PAYOUT_DAY', ['SettingValue' => 'FRIDAY'], self::bearer($sa()), 'SETTING_UPDATED', 'ADMIN'],
        ];
    }

    private static function normal(string $path): string
    {
        return preg_replace('/\{(\w+):(?:[^{}]|\{[^{}]*\})*\}/', '{$1}', $path);
    }
}
