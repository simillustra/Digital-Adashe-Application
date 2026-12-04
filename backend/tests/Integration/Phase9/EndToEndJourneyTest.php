<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Phase9;

use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;
use Adashe\Tests\Support\Phase9Evidence;

/**
 * Phase 9 deliverable 1 — the MVP acceptance journey, through the public API only:
 *
 *   staff (invited by the bootstrap Super Admin, first-login password change)
 *   → member registers (KYC PENDING, BC refused)
 *   → IDENTITY_OFFICER approves KYC
 *   → member creates a Board Contribution (₦5,000, idempotent)
 *   → advance to L9  (A: NETWORK_ADMIN force-advance, reason recorded;  B: a real 512-member network)
 *   → reinsertion: L9 375000 − fee 5000 → wallet +370000 exactly once, new cycle-2 BC
 *   → the member sees it all through the member API; the audit trail exists.
 *
 * The only thing not created through the API is the bootstrap Super Admin (production uses bin/admin-create.php).
 * Database reads are used to cross-check what the API reports, never to set up state.
 */
final class EndToEndJourneyTest extends ApiTestCase
{
    use AdminFixtures;

    private const SUITE = 'e2e-in-process';
    /** PRD payout table (Database Schema PRD / Appendix A). */
    private const PAYOUTS = ['L3' => '7500.00', 'L4' => '5000.00', 'L5' => '15000.00', 'L6' => '12500.00', 'L7' => '62500.00', 'L8' => '62500.00'];

    public static function tearDownAfterClass(): void
    {
        Phase9Evidence::flush(self::SUITE);
        parent::tearDownAfterClass();
    }

    // ------------------------------------------------------------------ journey A

    public function testJourneyA_KycToL9ReinsertionThroughForceAdvance(): void
    {
        $journeyStart = (int) $this->scalar('SELECT COALESCE(MAX(Id), 0) FROM audit_log');
        $sa = $this->adminToken('SUPER_ADMIN');
        $io = $this->invitedStaff($sa, 'IDENTITY_OFFICER');
        $na = $this->invitedStaff($sa, 'NETWORK_ADMIN');
        $tr = $this->invitedStaff($sa, 'TREASURER');

        // 1. member registers → PENDING; a BC is refused until KYC is verified
        $reg = $this->registerMember(['FullName' => 'Funke Journey']);
        $member = $reg['data']['AccessToken'];
        $piUuid = $reg['data']['PersonalIdentity']['Uuid'];
        $this->assertSame('PENDING', $reg['data']['PersonalIdentity']['KycStatus']);
        $refused = $this->createBc($member);
        $this->assertSame(403, $refused['status'], 'BC before KYC');
        $before = $this->get($member, '/api/v1/me/wallet')['Balance'];
        $this->assertEquals(0, $before);

        // 2. IDENTITY_OFFICER approves KYC
        $kyc = $this->call('PATCH', "/api/v1/admin/personal-identities/$piUuid/kyc", ['KycStatus' => 'VERIFIED'], self::bearer($io));
        $this->assertSame(200, $kyc['status'], json_encode($kyc['json']));
        $this->assertSame('VERIFIED', $this->get($member, '/api/v1/auth/me')['KycStatus']);

        // 3. member creates the BC (₦5,000); replaying the same Idempotency-Key does not create a second one
        $key = self::newKey();
        $pay = ['PaymentMethod' => 'BANK_TRANSFER', 'PaymentReference' => 'E2E-' . bin2hex(random_bytes(4))];
        $bc = $this->createBc($member, $pay, $key);
        $this->assertSame(201, $bc['status'], json_encode($bc['json']) . $this->serverLog());
        $replay = $this->createBc($member, $pay, $key);
        $this->assertSame($bc['json']['data']['Uuid'], $replay['json']['data']['Uuid']);
        $this->assertSame('true', $replay['response']->getHeaderLine('Idempotent-Replayed'));
        $this->assertSame(409, $this->createBc($member, ['PaymentMethod' => 'CASH'], $key)['status'], 'same key, different request');
        $bcUuid = $bc['json']['data']['Uuid'];
        $this->assertSame('L1', $bc['json']['data']['CurrentLevel']);
        $this->assertSame(1, $this->get($member, '/api/v1/me/board-contributions', true)['meta']['total']);
        $bcId = (int) $this->scalar('SELECT Id FROM board_contribution WHERE Uuid = ?', [$bcUuid]);
        $this->assertSame('5000.00', $this->scalar('SELECT Amount FROM contribution_payment WHERE BoardContributionId = ?', [$bcId]));

        // 4. NETWORK_ADMIN advances L2 … L9 (one level at a time, reason mandatory)
        foreach (['L2', 'L3', 'L4', 'L5', 'L6', 'L7', 'L8', 'L9'] as $level) {
            $r = $this->call('POST', "/api/v1/admin/board-contributions/$bcUuid/force-advance",
                ['NewLevel' => $level, 'Reason' => "Phase 9 E2E acceptance journey ($level)"], self::bearer($na));
            $this->assertSame(200, $r['status'], "$level: " . json_encode($r['json']) . $this->serverLog());
        }

        // 5. reinsertion — what the MEMBER sees through the API
        $wallet = $this->get($member, '/api/v1/me/wallet');
        $this->assertEquals(370000, $wallet['Balance'], 'wallet +370000');
        $credits = array_values(array_filter($this->get($member, '/api/v1/me/wallet/transactions?per_page=100', true)['data'],
            fn($t) => $t['Type'] === 'PAYOUT_CREDIT'));
        $this->assertCount(1, $credits, 'credited exactly once');
        $this->assertEquals(370000, $credits[0]['Amount']);

        $payouts = array_column($this->get($member, '/api/v1/me/payouts?per_page=100', true)['data'], null, 'Level');
        $this->assertEquals(375000, $payouts['L9']['GrossAmount']);
        $this->assertEquals(5000, $payouts['L9']['ReinsertionFee']);
        $this->assertEquals(370000, $payouts['L9']['NetAmount']);
        $this->assertSame('PAID', $payouts['L9']['Status']);
        $this->assertArrayNotHasKey('L2', $payouts, 'HasReferred = 0 → no L2 bonus');
        foreach (self::PAYOUTS as $level => $amount) {
            $this->assertSame($amount, number_format((float) $payouts[$level]['NetAmount'], 2, '.', ''), "$level net");
            $this->assertSame('CALCULATED', $payouts[$level]['Status'], "$level waits for the treasurer");
        }

        $boards = $this->get($member, '/api/v1/me/board-contributions?per_page=10', true)['data'];
        $this->assertCount(2, $boards, 'old + new cycle');
        $byUuid = array_column($boards, null, 'Uuid');
        $old = $byUuid[$bcUuid];
        $new = array_values(array_filter($boards, fn($b) => $b['Uuid'] !== $bcUuid))[0];
        $this->assertSame('REINSERTED', $old['Status']);
        $this->assertSame('L9', $old['CurrentLevel']);
        $this->assertSame('ACTIVE', $new['Status']);
        $this->assertSame('L1', $new['CurrentLevel']);
        $this->assertSame(2, (int) $new['CycleNumber']);
        $status = $this->get($member, "/api/v1/board-contributions/$bcUuid/status");
        $this->assertSame('COMPLETED_AND_REINSERTED', $status['ReinsertionStatus']);
        $this->assertSame($new['Uuid'], $status['ReinsertedToBcUuid']);
        $history = array_column($this->get($member, "/api/v1/board-contributions/$bcUuid/history"), 'Event');
        $this->assertContains('REINSERTED', $history);

        // the L9 row can never be paid twice; L3 still pays through the treasurer flow
        $this->assertSame(422, $this->call('POST', "/api/v1/admin/payouts/{$payouts['L9']['Uuid']}/mark-paid",
            ['PaymentReference' => 'DOUBLE'], self::bearer($tr))['status']);
        $this->assertSame(200, $this->call('POST', '/api/v1/admin/payouts/batch-run', ['Levels' => ['L3']], self::bearer($tr))['status']);
        $paid = $this->call('POST', "/api/v1/admin/payouts/{$payouts['L3']['Uuid']}/mark-paid", ['PaymentReference' => 'E2E-L3'], self::bearer($tr));
        $this->assertSame(200, $paid['status'], json_encode($paid['json']));
        $this->assertEquals(377500, $this->get($member, '/api/v1/me/wallet')['Balance'], '370000 + L3 7500');

        // the member was told (email) and the audit trail exists
        $this->assertTrue($this->mailedTemplate('reinsertion.completed', '₦370,000.00'), 'reinsertion email');
        $piId = $this->identityId($piUuid);
        $trail = $this->auditTrail($bcId, $piId, $journeyStart);
        foreach (['STAFF_INVITED', 'ADMIN_PASSWORD_CHANGED', 'MEMBER_REGISTERED', 'KYC_VERIFIED', 'BC_CREATED', 'FORCE_ADVANCED', 'LEVEL_ADVANCED',
                  'REINSERTION_COMPLETED', 'PAYOUT_BATCH_RUN', 'PAYOUT_MARKED_PAID'] as $action) {
            $this->assertArrayHasKey($action, $trail, "audit_log has $action");
        }
        $this->assertSame(8, $trail['FORCE_ADVANCED']);
        $this->assertSame(3, $trail['STAFF_INVITED']);
        $this->assertSame(1, $trail['PAYOUT_BATCH_RUN']);
        $this->assertSame([], $this->errorLog, $this->serverLog());

        Phase9Evidence::record(self::SUITE, 'A: KYC → BC → force-advance to L9 → reinsertion', [
            'Staff' => 'IDENTITY_OFFICER, NETWORK_ADMIN, TREASURER invited via API (first-login password change)',
            'BC before KYC' => '403',
            'Idempotent replay' => 'same BC returned (Idempotent-Replayed: true); same key + different body → 409',
            'Wallet before → after reinsertion' => "0.00 → " . number_format((float) $wallet['Balance'], 2, '.', ''),
            'PAYOUT_CREDIT rows' => count($credits) . ' × ' . number_format((float) $credits[0]['Amount'], 2, '.', ''),
            'L9 gross / fee / net / status' => "375000.00 / 5000.00 / 370000.00 / PAID",
            'L2 bonus (HasReferred = 0)' => 'none',
            'L3–L8 net (CALCULATED)' => implode(', ', array_map(fn($l, $a) => "$l $a", array_keys(self::PAYOUTS), self::PAYOUTS)),
            'Old BC' => 'REINSERTED at L9 (status: COMPLETED_AND_REINSERTED)',
            'New BC' => "ACTIVE L1, cycle {$new['CycleNumber']}",
            'mark-paid on L9' => '422 (no double credit)',
            'Treasurer pays L3' => 'wallet 377500.00',
            'Audit actions' => $trail,
        ]);
    }

    // ------------------------------------------------------------------ journey B

    /**
     * The PRD acceptance network: 512 members, each registered, KYC-approved and contributing through the API;
     * member i joins with the code of BC ⌊i/2⌋ → the root reaches L9 organically and is reinserted.
     */
    public function testJourneyB_Organic512NetworkThroughTheApi(): void
    {
        $this->boot(self::unlimited(), 'sync');
        $io = $this->adminToken('IDENTITY_OFFICER');
        $t0 = microtime(true);
        $net = [];
        for ($i = 1; $i <= 512; $i++) {
            $reg = $this->call('POST', '/api/v1/auth/register', self::registration(['FullName' => "Organic Member $i"]));
            $this->assertSame(201, $reg['status'], json_encode($reg['json']));
            $uuid = $reg['json']['data']['PersonalIdentity']['Uuid'];
            $this->assertSame(200, $this->call('PATCH', "/api/v1/admin/personal-identities/$uuid/kyc", ['KycStatus' => 'VERIFIED'], self::bearer($io))['status']);
            $body = ['PaymentMethod' => 'CASH'] + ($i > 1 ? ['ReferralCode' => $net[intdiv($i, 2)]['code']] : []);
            $bc = $this->createBc($reg['json']['data']['AccessToken'], $body);
            $this->assertSame(201, $bc['status'], "member $i: " . json_encode($bc['json']) . $this->serverLog());
            $net[$i] = ['code' => $bc['json']['data']['ReferralCode'], 'uuid' => $bc['json']['data']['Uuid'], 'token' => $reg['json']['data']['AccessToken']];
        }
        $seconds = microtime(true) - $t0;
        $root = $net[1];

        $wallet = $this->get($root['token'], '/api/v1/me/wallet');
        $this->assertEquals(370000, $wallet['Balance']);
        $boards = $this->get($root['token'], '/api/v1/me/board-contributions', true)['data'];
        $this->assertCount(2, $boards);
        $old = array_column($boards, null, 'Uuid')[$root['uuid']];
        $this->assertSame('REINSERTED', $old['Status']);
        $new = array_values(array_filter($boards, fn($b) => $b['Uuid'] !== $root['uuid']))[0];
        $this->assertSame(['L1', 'ACTIVE', 2], [$new['CurrentLevel'], $new['Status'], (int) $new['CycleNumber']]);
        $payouts = array_column($this->get($root['token'], '/api/v1/me/payouts?per_page=100', true)['data'], null, 'Level');
        $this->assertEquals(1250, $payouts['L2']['NetAmount'], 'root referred → L2 bonus 1250');
        $this->assertEquals(370000, $payouts['L9']['NetAmount']);
        $this->assertSame([], $this->errorLog, $this->serverLog());

        Phase9Evidence::record(self::SUITE, 'B: 512 members registered + KYC + BC via the API (organic L9)', [
            'Members / BCs created through the API' => '512 / 512',
            'Root wallet after reinsertion' => number_format((float) $wallet['Balance'], 2, '.', ''),
            'Root L2 bonus (HasReferred = 1)' => number_format((float) $payouts['L2']['NetAmount'], 2, '.', ''),
            'Root L9 gross / fee / net' => sprintf('%.2f / %.2f / %.2f', $payouts['L9']['GrossAmount'], $payouts['L9']['ReinsertionFee'], $payouts['L9']['NetAmount']),
            'Root boards' => "old REINSERTED L9; new {$new['Status']} {$new['CurrentLevel']} cycle {$new['CycleNumber']}",
            'Wall time (1,536 API calls + progression)' => sprintf('%.1f s', $seconds),
        ]);
    }

    // ------------------------------------------------------------------ helpers

    /** Super Admin invites a staff member through the API; the invitee changes the temporary password; returns a token. */
    private function invitedStaff(string $sa, string $role): string
    {
        $email = strtolower($role) . '.' . bin2hex(random_bytes(4)) . '@e2e.test';
        $inv = $this->call('POST', '/api/v1/admin/staff-users', ['FullName' => "E2E $role", 'Email' => $email, 'Role' => $role], self::bearer($sa));
        $this->assertSame(201, $inv['status'], json_encode($inv['json']));
        $temp = $inv['json']['data']['TemporaryPassword'];
        $first = $this->adminLoginAs($email, $temp)['token'];
        $new = 'E2E-' . bin2hex(random_bytes(6)) . '!a';
        $this->assertSame(200, $this->call('POST', '/api/v1/admin/auth/password',
            ['CurrentPassword' => $temp, 'Password' => $new, 'PasswordConfirmation' => $new], self::bearer($first))['status']);
        return $this->adminLoginAs($email, $new)['token'];
    }

    /** GET with a member token; returns data (or the whole envelope). */
    private function get(string $token, string $path, bool $envelope = false): mixed
    {
        $r = $this->call('GET', $path, null, self::bearer($token));
        $this->assertSame(200, $r['status'], "GET $path: " . json_encode($r['json']));
        return $envelope ? $r['json'] : $r['json']['data'];
    }

    private function mailedTemplate(string $template, string $needle): bool
    {
        foreach ($this->mails as $m) {
            if (str_contains($m['headers'] . $m['html'], $template) || str_contains($m['html'], $needle)) {
                if (str_contains($m['html'], $needle)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array<string,int> action → count for this member and BC (and the payouts of that BC) */
    private function auditTrail(int $bcId, int $piId, int $after): array
    {
        $st = self::$pdo->prepare(
            "SELECT Action, COUNT(*) c FROM audit_log
              WHERE Id > ? AND ((EntityType = 'board_contribution' AND EntityId = ?)
                 OR (EntityType = 'personal_identity' AND EntityId = ?)
                 OR (EntityType = 'payout_ledger' AND EntityId IN (SELECT Id FROM payout_ledger WHERE BoardContributionId = ?))
                 OR Action IN ('PAYOUT_BATCH_RUN', 'STAFF_INVITED', 'ADMIN_PASSWORD_CHANGED'))
              GROUP BY Action ORDER BY Action");
        $st->execute([$after, $bcId, $piId, $bcId]);
        return array_map('intval', array_column($st->fetchAll(), 'c', 'Action'));
    }

    private static function unlimited(): \Adashe\Infrastructure\RateLimit\RateLimiterInterface
    {
        return new class implements \Adashe\Infrastructure\RateLimit\RateLimiterInterface {
            public function hit(string $key, int $limit, int $windowSeconds): \Adashe\Infrastructure\RateLimit\RateLimitResult
            {
                return new \Adashe\Infrastructure\RateLimit\RateLimitResult(true, 1, 0);
            }
        };
    }
}
