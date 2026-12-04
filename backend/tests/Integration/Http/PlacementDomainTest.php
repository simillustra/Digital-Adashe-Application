<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Application\Board\PlacementService;
use Adashe\Domain\Board\SponsorDecision;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Persistence\BoardContributionRepository;
use Adashe\Tests\Support\ApiTestCase;
use Adashe\Tests\Support\MarkPaidContributionGate;

/**
 * Phase 3 (updated) — Domain Rules addendum v1.0: referral resolution, auto-assign, spillover,
 * payment gate and the placement invariants (§4, §5, §6.1, §10), over the real HTTP stack + MySQL.
 *
 * The join flow is POST /api/v1/board-contributions: optional ReferralCode -> payment gate -> create + place.
 */
final class PlacementDomainTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        $this->setEntry('AUTO');   // never leak a configured entry node into other tests
        parent::tearDown();
    }

    // ============================================================ referral

    public function testJoinWithReferralWhenSponsorHasRoomPlacesDirectlyUnderSponsor(): void
    {
        $sponsor = $this->bcOf($this->join($this->verifiedMember()));
        $new = $this->bcOf($this->join($this->verifiedMember(), $sponsor['ReferralCode']));

        $sponsor = $this->bc($sponsor['Id']);
        $this->assertSame($sponsor['Id'], $new['UplineBcId']);
        $this->assertSame($sponsor['Id'], $new['PlacementParentBcId']);   // tree parent
        $this->assertSame($sponsor['Id'], $new['ReferredByBcId']);        // marketing referral
        $this->assertSame($sponsor['Id'], $new['PlacementSponsorBcId']);
        $this->assertSame($new['Id'], $sponsor['LeftChildBcId']);
        $this->assertSame('1', (string) $sponsor['HasReferred']);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM referral_event WHERE ReferrerBcId = ? AND ReferredBcId = ?', [$sponsor['Id'], $new['Id']]));

        $log = $this->row('SELECT * FROM placement_log WHERE BoardContributionId = ?', [$new['Id']]);
        $this->assertSame(['REFERRAL', $sponsor['Id'], $sponsor['Id'], 'LEFT', 1, 0],
            [$log['Mode'], $log['SponsorBcId'], $log['PlacementParentBcId'], $log['Side'], (int) $log['DepthBelowSponsor'], (int) $log['IsSpillover']]);
        $this->assertEquals(['Mode' => 'REFERRAL', 'SponsorBcId' => (int) $sponsor['Id'], 'ReferredByBcId' => (int) $sponsor['Id']],
            $this->auditValues('REFERRAL_ASSIGNED', $new['Id']));
        $this->assertSame((int) $sponsor['Id'], $this->auditValues('PLACEMENT', $new['Id'])['PlacementParentBcId']);
        $this->assertNull($this->auditValues('SPILLOVER', $new['Id']));
    }

    public function testJoinWithReferralWhenSponsorIsFullSpillsOverBreadthFirst(): void
    {
        $sponsor = $this->bcOf($this->join($this->verifiedMember()));
        $left = $this->bcOf($this->join($this->verifiedMember(), $sponsor['ReferralCode']));
        $right = $this->bcOf($this->join($this->verifiedMember(), $sponsor['ReferralCode']));
        $spill1 = $this->bcOf($this->join($this->verifiedMember(), $sponsor['ReferralCode']));
        $spill2 = $this->bcOf($this->join($this->verifiedMember(), $sponsor['ReferralCode']));
        $spill3 = $this->bcOf($this->join($this->verifiedMember(), $sponsor['ReferralCode']));

        // Sponsor keeps exactly 2 directs; the rest spill BFS: left child's LEFT, RIGHT, then right child's LEFT.
        $this->assertSame([$left['Id'], $right['Id']], $this->childIds($sponsor['Id']));
        $this->assertSame([$spill1['Id'], $spill2['Id']], $this->childIds($left['Id']));
        $this->assertSame([$spill3['Id'], null], $this->childIds($right['Id']));
        $this->assertSame(2, $this->directChildren($sponsor['Id']));

        // PlacementParent differs from ReferredBy after spillover; referral credit stays with the sponsor.
        $this->assertSame($left['Id'], $spill1['PlacementParentBcId']);
        $this->assertSame($sponsor['Id'], $spill1['ReferredByBcId']);
        $this->assertSame($sponsor['Id'], $spill1['PlacementSponsorBcId']);
        $this->assertSame(5, (int) $this->scalar('SELECT COUNT(*) FROM referral_event WHERE ReferrerBcId = ?', [$sponsor['Id']]));

        // The spillover parent did NOT get HasReferred (Domain Rules §6, §6.1).
        $this->assertSame('0', (string) $this->bc($left['Id'])['HasReferred']);
        $this->assertSame('0', (string) $this->bc($right['Id'])['HasReferred']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM referral_event WHERE ReferrerBcId IN (?, ?)', [$left['Id'], $right['Id']]));

        $this->assertEquals(['SponsorBcId' => (int) $sponsor['Id'], 'PlacementParentBcId' => (int) $left['Id'], 'Side' => 'LEFT', 'DepthBelowSponsor' => 2],
            $this->auditValues('SPILLOVER', $spill1['Id']));
        $this->assertSame('1', (string) $this->row('SELECT IsSpillover FROM placement_log WHERE BoardContributionId = ?', [$spill1['Id']])['IsSpillover']);
        $this->assertNull($this->auditValues('SPILLOVER', $right['Id']));
        $this->assertSame(5, (int) $this->bc($sponsor['Id'])['TotalPartnersUnder']);
    }

    public function testInvalidOrInactiveReferralCodeIs400AndNothingIsWritten(): void
    {
        $m = $this->verifiedMember();
        $before = (int) $this->scalar('SELECT COUNT(*) FROM board_contribution');

        foreach (['NOSUCHCODE', 'bad code!'] as $code) {
            $r = $this->join($m, $code, expect: 400);
            $this->assertSame('VALIDATION_ERROR', $r['json']['error']['code']);
            $this->assertStringContainsString('Invalid referral code', $r['json']['error']['message']);
            $this->assertArrayHasKey('ReferralCode', $r['json']['error']['details']);
        }

        $gone = $this->bcOf($this->join($this->verifiedMember()));
        self::$pdo->prepare("UPDATE board_contribution SET Status = 'SUSPENDED' WHERE Id = ?")->execute([$gone['Id']]);
        $r = $this->join($m, $gone['ReferralCode'], expect: 400);
        $this->assertStringContainsString('no longer active', $r['json']['error']['message']);

        // No silent re-assignment: the member has no BC, no payment, no total.
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE PersonalIdentityId = ?', [$m['id']]));
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM contribution_payment WHERE PersonalIdentityId = ?', [$m['id']]));
        $this->assertSame('0.00', $this->scalar('SELECT TotalContributed FROM personal_identity WHERE Id = ?', [$m['id']]));
        $this->assertSame($before + 1, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution'));
    }

    // ========================================================= auto-assign

    public function testJoinWithoutReferralIsAutoAssignedFromTheConfiguredEntryNode(): void
    {
        $entry = $this->bcOf($this->join($this->verifiedMember()));
        $this->setEntry($entry['Uuid']);

        $placed = [];
        for ($i = 0; $i < 7; $i++) {
            $placed[] = $this->bcOf($this->join($this->verifiedMember()));
        }
        [$a, $b, $c, $d, $e, $f, $g] = array_column($placed, 'Id');

        // Deterministic breadth-first fill from the entry node, LEFT before RIGHT; never more than 2 directs.
        $this->assertSame([$a, $b], $this->childIds($entry['Id']));
        $this->assertSame([$c, $d], $this->childIds($a));
        $this->assertSame([$e, $f], $this->childIds($b));
        $this->assertSame([$g, null], $this->childIds($c));
        foreach ([$entry['Id'], $a, $b, $c] as $node) {
            $this->assertLessThanOrEqual(2, $this->directChildren($node));
        }

        foreach ($placed as $bc) {
            $this->assertNull($bc['ReferredByBcId'], 'auto-assign is not a referral');
            $this->assertSame($entry['Id'], $bc['PlacementSponsorBcId']);
            $this->assertSame('AUTO_ASSIGN', $this->auditValues('REFERRAL_ASSIGNED', $bc['Id'])['Mode']);
            $this->assertNotNull($this->auditValues('PLACEMENT', $bc['Id']));
        }
        // Nobody was credited with a referral: the entry node and the spillover parents keep HasReferred = 0.
        $this->assertSame('0', (string) $this->bc($entry['Id'])['HasReferred']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM referral_event WHERE ReferredBcId IN (' . implode(',', array_column($placed, 'Id')) . ')'));
        $this->assertNotNull($this->auditValues('SPILLOVER', $c));
        $this->assertSame(7, (int) $this->bc($entry['Id'])['TotalPartnersUnder']);
    }

    public function testJoinWithoutReferralDefaultsToTheOldestActiveRoot(): void
    {
        $expected = (int) $this->scalar("SELECT Id FROM board_contribution WHERE UplineBcId IS NULL AND Status = 'ACTIVE' AND DeletedAt IS NULL ORDER BY CreatedAt, Id LIMIT 1");
        $bc = $this->bcOf($this->join($this->verifiedMember()));

        if ($expected === 0) {
            $this->assertNull($bc['UplineBcId']);   // the first BC ever starts the tree
            $this->assertSame('ROOT', $this->row('SELECT Mode FROM placement_log WHERE BoardContributionId = ?', [$bc['Id']])['Mode']);
            return;
        }
        $this->assertSame($expected, (int) $bc['PlacementSponsorBcId']);
        $this->assertNotNull($bc['UplineBcId']);
        $this->assertNull($bc['ReferredByBcId']);
        $this->assertLessThanOrEqual(2, $this->directChildren((int) $bc['UplineBcId']));
    }

    // ========================================================= payment gate

    public function testUnpaidMemberCannotGetAnActivePlacedBc(): void
    {
        $gate = new MarkPaidContributionGate();
        $this->boot(contributionGate: $gate);
        $sponsor = $this->verifiedMember();
        $gate->markPaid($sponsor['id']);
        $sponsorBc = $this->bcOf($this->join($sponsor));

        $m = $this->verifiedMember();
        $key = self::newKey();
        $r = $this->join($m, $sponsorBc['ReferralCode'], expect: 422, key: $key);
        $this->assertSame('BUSINESS_RULE_VIOLATION', $r['json']['error']['code']);
        $this->assertStringContainsString('payment', $r['json']['error']['message']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE PersonalIdentityId = ?', [$m['id']]));
        $this->assertSame([null, null], $this->childIds($sponsorBc['Id']));
        $this->assertSame('0', (string) $this->bc($sponsorBc['Id'])['HasReferred']);

        // After payment SUCCESS the same join (same key) creates and places the BC.
        $gate->markPaid($m['id']);
        $bc = $this->bcOf($this->join($m, $sponsorBc['ReferralCode'], key: $key));
        $this->assertSame('ACTIVE', $bc['Status']);
        $this->assertSame($sponsorBc['Id'], $bc['UplineBcId']);
    }

    public function testPlacementServiceRefusesAnUnpaidBc(): void
    {
        $m = $this->verifiedMember();
        $st = self::$pdo->prepare(
            "INSERT INTO board_contribution (Uuid, PersonalIdentityId, ReferralCode, Status, ContributionStatus)
             VALUES (?, ?, ?, 'PENDING_PAYMENT', 'PENDING')");
        $st->execute([self::newKey(), $m['id'], 'UNPAID' . strtoupper(bin2hex(random_bytes(4)))]);
        $id = (int) self::$pdo->lastInsertId();

        try {
            $this->placementService()->place($id, $m['id'], SponsorDecision::root(), '2026-12-04 12:00:00.000');
            $this->fail('An unpaid BC was placed.');
        } catch (\Adashe\Http\Exception\ApiException $e) {
            $this->assertSame(422, $e->status);
        }
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM placement_log WHERE BoardContributionId = ?', [$id]));
    }

    // ========================================================= idempotency + invariants

    public function testIdempotentJoinDoesNotDoublePlace(): void
    {
        $sponsor = $this->bcOf($this->join($this->verifiedMember()));
        $m = $this->verifiedMember();
        $key = self::newKey();
        $first = $this->join($m, $sponsor['ReferralCode'], key: $key);
        $again = $this->join($m, $sponsor['ReferralCode'], key: $key);
        $this->assertSame('true', $again['response']->getHeaderLine('Idempotent-Replayed'));
        $this->assertSame($first['json'], $again['json']);

        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE PersonalIdentityId = ?', [$m['id']]));
        $bc = $this->bcOf($first);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM placement_log WHERE BoardContributionId = ?', [$bc['Id']]));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PLACEMENT' AND EntityId = ?", [$bc['Id']]));
        $this->assertSame([$bc['Id'], null], $this->childIds($sponsor['Id']));
        $this->assertSame(1, (int) $this->bc($sponsor['Id'])['TotalPartnersUnder']);

        // Placing the same BC a second time is refused by the service and by uq_plog_bc.
        try {
            $this->placementService()->place((int) $bc['Id'], $m['id'], SponsorDecision::referral((int) $sponsor['Id']), '2026-12-04 12:00:00.000');
            $this->fail('A placed BC was placed again.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('already placed', $e->getMessage());
        }
        $this->assertSame([$bc['Id'], null], $this->childIds($sponsor['Id']));
    }

    public function testNoNodeEverHasMoreThanTwoChildrenAndTreeStaysConsistent(): void
    {
        // Grow some more tree first (referral + auto-assign), then check the whole test database.
        $sponsor = $this->bcOf($this->join($this->verifiedMember()));
        for ($i = 0; $i < 4; $i++) {   // 9 registrations: under the 10/min auth limit
            $this->join($this->verifiedMember(), $sponsor['ReferralCode']);
            $this->join($this->verifiedMember());
        }

        $this->assertSame(0, (int) $this->scalar(
            'SELECT COUNT(*) FROM (SELECT UplineBcId FROM board_contribution WHERE UplineBcId IS NOT NULL GROUP BY UplineBcId HAVING COUNT(*) > 2) t'));
        // Every child pointer matches the child's parent pointer, and the other way round.
        $this->assertSame(0, (int) $this->scalar(
            'SELECT COUNT(*) FROM board_contribution p JOIN board_contribution c ON c.Id IN (p.LeftChildBcId, p.RightChildBcId)
              WHERE c.UplineBcId <> p.Id'));
        $this->assertSame(0, (int) $this->scalar(
            'SELECT COUNT(*) FROM board_contribution c JOIN board_contribution p ON p.Id = c.UplineBcId
              WHERE c.Id NOT IN (IFNULL(p.LeftChildBcId, 0), IFNULL(p.RightChildBcId, 0))'));
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE LeftChildBcId = RightChildBcId'));
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE NOT (PlacementParentBcId <=> UplineBcId)'));
        // HasReferred = 1 only where a code was actually used (a reinserted BC keeps its old BC's flag, Domain Rules §7).
        $this->assertSame(0, (int) $this->scalar(
            'SELECT COUNT(*) FROM board_contribution b WHERE b.HasReferred = 1 AND b.ReinsertedFromBcId IS NULL
                AND NOT EXISTS (SELECT 1 FROM referral_event e WHERE e.ReferrerBcId = b.Id)'));
        // Every API placement is logged exactly once and agrees with the tree.
        $this->assertSame(0, (int) $this->scalar(
            'SELECT COUNT(*) FROM placement_log l JOIN board_contribution b ON b.Id = l.BoardContributionId
              WHERE NOT (l.PlacementParentBcId <=> b.UplineBcId) OR NOT (l.ReferredByBcId <=> b.ReferredByBcId)'));
    }

    // ============================================================ helpers

    /**
     * @param array{token:string,id:int} $member
     * @return array{status:int,json:array<string,mixed>|null,response:\Psr\Http\Message\ResponseInterface}
     */
    private function join(array $member, ?string $code = null, int $expect = 201, ?string $key = null): array
    {
        $body = ['PaymentMethod' => 'CASH'] + ($code === null ? [] : ['ReferralCode' => $code]);
        $r = $this->createBc($member['token'], $body, $key);
        $this->assertSame($expect, $r['status'], json_encode($r['json']) . $this->serverLog());
        return $r;
    }

    /** @return array<string,mixed> */
    private function bcOf(array $response): array
    {
        return $this->row('SELECT * FROM board_contribution WHERE Uuid = ?', [$response['json']['data']['Uuid']]);
    }

    /** @return array<string,mixed> */
    private function bc(int|string $id): array
    {
        return $this->row('SELECT * FROM board_contribution WHERE Id = ?', [$id]);
    }

    /** @return array{0:mixed,1:mixed} raw column values, same types as the Id columns */
    private function childIds(int|string $id): array
    {
        $r = $this->bc($id);
        return [$r['LeftChildBcId'], $r['RightChildBcId']];
    }

    private function directChildren(int|string $id): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE UplineBcId = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    private function auditValues(string $action, int|string $bcId): ?array
    {
        $st = self::$pdo->prepare("SELECT NewValues FROM audit_log WHERE Action = ? AND EntityType = 'board_contribution' AND EntityId = ? ORDER BY Id DESC LIMIT 1");
        $st->execute([$action, $bcId]);
        $v = $st->fetchColumn();
        return $v === false ? null : json_decode((string) $v, true);
    }

    private function setEntry(string $value): void
    {
        self::$pdo->prepare("UPDATE system_setting SET SettingValue = ? WHERE SettingKey = 'PLACEMENT_ENTRY_BC_UUID'")->execute([$value]);
    }

    private function placementService(): PlacementService
    {
        return new PlacementService(new BoardContributionRepository(self::$pdo), new AuditLogger(self::$pdo));
    }
}
