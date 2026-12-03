<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Infrastructure\Security\Random;
use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;

/** Phase 5 deliverables 3 and 4 — dashboard, board contributions, matrices (read), force-advance with mandatory reason + audit. */
final class AdminNetworkApiTest extends ApiTestCase
{
    use AdminFixtures;

    public function testDashboardMatchesTheDatabase(): void
    {
        $ceo = $this->adminToken('CEO');
        $a = $this->memberWithBc();
        for ($i = 0; $i < 3; $i++) {
            $this->memberWithBc($a['code']);    // A reaches L2 → 1250 CALCULATED
        }
        $r = $this->call('GET', '/api/v1/admin/dashboard', null, self::bearer($ceo));
        $this->assertSame(200, $r['status']);
        $d = $r['json']['data'];
        foreach (['TotalIdentities', 'VerifiedIdentities', 'ActiveBoardContributions', 'OpenMatrices', 'PendingPayouts', 'RiskFundBalance', 'OpenIncidents'] as $k) {
            $this->assertArrayHasKey($k, $d, "PRD field $k");
        }
        $this->assertSame((int) $this->scalar('SELECT COUNT(*) FROM personal_identity WHERE DeletedAt IS NULL'), $d['TotalIdentities']);
        $this->assertSame((int) $this->scalar("SELECT COUNT(*) FROM board_contribution WHERE Status = 'ACTIVE' AND DeletedAt IS NULL"), $d['ActiveBoardContributions']);
        $this->assertEquals((float) $this->scalar("SELECT COALESCE(SUM(NetAmount),0) FROM payout_ledger WHERE Status IN ('CALCULATED','READY')"), $d['PendingPayouts']);
        $this->assertGreaterThanOrEqual(1250.0, $d['PendingPayouts']);
        $this->assertCount(min(10, (int) $this->scalar('SELECT COUNT(*) FROM audit_log')), $d['RecentAuditEvents']);
        $this->assertArrayHasKey('PendingKyc', $d['ActionRequired']);
    }

    public function testBoardContributionListFiltersAndDetail(): void
    {
        $na = $this->adminToken('NETWORK_ADMIN');
        $a = $this->memberWithBc();
        $b = $this->memberWithBc($a['code']);
        $piUuid = (string) $this->scalar('SELECT Uuid FROM personal_identity WHERE Id = ?', [$a['piId']]);

        $l = $this->call('GET', "/api/v1/admin/board-contributions?personal_identity_id=$piUuid", null, self::bearer($na));
        $this->assertSame(200, $l['status']);
        $this->assertSame([$a['bcUuid']], array_column($l['json']['data'], 'Uuid'));
        $byId = $this->call('GET', "/api/v1/admin/board-contributions?personal_identity_id={$a['piId']}&level=L1&status=active", null, self::bearer($na));
        $this->assertSame([$a['bcUuid']], array_column($byId['json']['data'], 'Uuid'));
        $this->assertSame(422, $this->call('GET', '/api/v1/admin/board-contributions?level=L10', null, self::bearer($na))['status']);

        $d = $this->call('GET', "/api/v1/admin/board-contributions/{$a['bcUuid']}", null, self::bearer($na));
        $this->assertSame(200, $d['status']);
        $this->assertSame($a['bcUuid'], $d['json']['data']['Tree']['Uuid']);
        $this->assertSame($b['bcUuid'], $d['json']['data']['Tree']['Children'][0]['Uuid']);
        $this->assertContains('BC_CREATED', array_column($d['json']['data']['History'], 'Action'));
    }

    public function testMatricesListAndDetail(): void
    {
        $ceo = $this->adminToken('CEO');
        $a = $this->memberWithBc();
        $this->memberWithBc($a['code']);
        $uuid = Random::uuid();
        // board_matrix rows come from board splits (REQ-BP-003, not implemented yet) — insert one as a fixture.
        self::$pdo->prepare("INSERT INTO board_matrix (Uuid, BoardType, MatrixSize, RootBcId, Status) VALUES (?, 'Gold', 8, ?, 'OPEN')")->execute([$uuid, $a['bcId']]);

        $l = $this->call('GET', '/api/v1/admin/matrices?board_type=gold&status=OPEN', null, self::bearer($ceo));
        $this->assertSame(200, $l['status']);
        $row = array_values(array_filter($l['json']['data'], fn($m) => $m['Uuid'] === $uuid))[0];
        $this->assertSame(['Id', 'Uuid', 'BoardType', 'MatrixSize', 'Status', 'RootBcUuid', 'RootMemberName', 'RootLevel', 'TotalPartnersUnder', 'CreatedAt'], array_keys($row));
        $this->assertSame($a['bcUuid'], $row['RootBcUuid']);

        $d = $this->call('GET', "/api/v1/admin/matrices/$uuid", null, self::bearer($ceo));
        $this->assertSame(200, $d['status']);
        $this->assertSame($a['bcUuid'], $d['json']['data']['Tree']['Uuid']);
        $this->assertCount(1, $d['json']['data']['Tree']['Children']);
        $this->assertSame(404, $this->call('GET', '/api/v1/admin/matrices/' . Random::uuid(), null, self::bearer($ceo))['status']);
    }

    public function testForceAdvanceRequiresReasonAndNextLevelAndIsAudited(): void
    {
        $na = $this->adminLogin('NETWORK_ADMIN');
        $a = $this->memberWithBc();
        $this->memberWithBc($a['code']);    // HasReferred = 1, but only 2 partners (no automatic advance)
        $url = "/api/v1/admin/board-contributions/{$a['bcUuid']}/force-advance";

        $noReason = $this->call('POST', $url, ['NewLevel' => 'L2'], self::bearer($na['token']));
        $this->assertSame(422, $noReason['status']);
        $this->assertArrayHasKey('Reason', $noReason['json']['error']['details']);
        $short = $this->call('POST', $url, ['NewLevel' => 'L2', 'Reason' => 'because'], self::bearer($na['token']));
        $this->assertSame(422, $short['status'], 'Reason must be meaningful (≥ 10 characters)');
        $skip = $this->call('POST', $url, ['NewLevel' => 'L3', 'Reason' => 'Manual correction after support ticket #4421'], self::bearer($na['token']));
        $this->assertSame(422, $skip['status']);
        $this->assertSame('BUSINESS_RULE_VIOLATION', $skip['json']['error']['code']);
        $this->assertSame('L1', $this->scalar('SELECT CurrentLevel FROM board_contribution WHERE Id = ?', [$a['bcId']]));

        $ok = $this->call('POST', $url, ['NewLevel' => 'L2', 'Reason' => 'Manual correction after support ticket #4421'], self::bearer($na['token']));
        $this->assertSame(200, $ok['status'], json_encode($ok['json']) . $this->serverLog());
        $this->assertSame('L2', $ok['json']['data']['CurrentLevel']);
        $this->assertSame('L1', $ok['json']['data']['PreviousLevel']);
        $this->assertSame(1250.0, $ok['json']['data']['Payout']['NetAmount'], 'L2 pays 1250 because HasReferred = 1');

        // full before/after + reason, ActorType ADMIN
        $audit = $this->row("SELECT * FROM audit_log WHERE Action = 'FORCE_ADVANCED' AND EntityId = ?", [$a['bcId']]);
        $this->assertSame('ADMIN', $audit['ActorType']);
        $this->assertSame($na['id'], (int) $audit['ActorId']);
        $old = json_decode($audit['OldValues'], true);
        $new = json_decode($audit['NewValues'], true);
        $this->assertSame('L1', $old['CurrentLevel']);
        $this->assertSame('L2', $new['CurrentLevel']);
        $this->assertSame('Manual correction after support ticket #4421', $new['Reason']);
        $this->assertSame('1250.00', $new['NetAmount']);
        $this->assertSame('1250.00', (string) $this->scalar("SELECT NetAmount FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$a['bcId']]));

        // next step L3 = 7500 exactly
        $l3 = $this->call('POST', $url, ['NewLevel' => 'L3', 'Reason' => 'Second manual correction, ticket #4422'], self::bearer($na['token']));
        $this->assertSame(200, $l3['status']);
        $this->assertSame(7500.0, $l3['json']['data']['Payout']['NetAmount']);

        // CEO can read the network but not force-advance (Detailed Endpoints PRD: "Only SUPER_ADMIN or NETWORK_ADMIN")
        $this->assertSame(403, $this->call('POST', $url, ['NewLevel' => 'L4', 'Reason' => 'CEO tries a correction'], self::bearer($this->adminToken('CEO')))['status']);
        // force-advance log = audit log filtered by action
        $log = $this->call('GET', '/api/v1/admin/audit-logs?action=force_advanced&entity_id=' . $a['bcId'], null, self::bearer($this->adminToken('SUPER_ADMIN')));
        $this->assertSame(2, $log['json']['meta']['total']);
    }

    public function testForceAdvanceWithoutReferralPaysNothingAtL2(): void
    {
        $sa = $this->adminToken('SUPER_ADMIN');
        $a = $this->memberWithBc();          // nobody used A's code → HasReferred = 0
        $r = $this->call('POST', "/api/v1/admin/board-contributions/{$a['bcUuid']}/force-advance",
            ['NewLevel' => 'L2', 'Reason' => 'Support correction ticket #77'], self::bearer($sa));
        $this->assertSame(200, $r['status']);
        $this->assertNull($r['json']['data']['Payout']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM payout_ledger WHERE BoardContributionId = ?', [$a['bcId']]));
    }
}
