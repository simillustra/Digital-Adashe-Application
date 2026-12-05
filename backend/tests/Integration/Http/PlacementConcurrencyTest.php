<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Tests\Support\ApiTestCase;

/**
 * Domain Rules §5.1 / §8 "Placement is atomic: one transaction; no duplicate seats" and §6.1 "No BC has more than 2
 * direct children" — under REAL concurrency. Each join runs in its own PHP process with its own MySQL connection
 * (tests/Support/concurrent-request.php), all released at the same instant, so they race for the same slots.
 *
 * What protects the tree (BoardContributionService::create): the named placement lock (GET_LOCK) serialises
 * resolveSponsor + PlacementService::place, the slot is claimed with "UPDATE … WHERE <side> IS NULL", and the
 * database refuses a BC appearing twice as a child (migration 0039) or twice in placement_log (uq_plog_bc).
 */
final class PlacementConcurrencyTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // a dozen registrations from one test IP: auth rate limits are verified elsewhere (AuthRateLimitTest)
        $this->boot(new class implements \Adashe\Infrastructure\RateLimit\RateLimiterInterface {
            public function hit(string $key, int $limit, int $windowSeconds): \Adashe\Infrastructure\RateLimit\RateLimitResult
            {
                return new \Adashe\Infrastructure\RateLimit\RateLimitResult(true, 1, 0);
            }
        });
    }

    /** 12 members join with the same sponsor's code at the same instant: 2 directs, the rest spill over BFS. */
    public function testSimultaneousJoinsUnderOneSponsorNeverExceedTwoChildrenAndFillBreadthFirst(): void
    {
        $sponsor = $this->paidBc($this->verifiedMember());
        $members = [];
        for ($i = 0; $i < 12; $i++) {
            $members[] = $this->verifiedMember(['FullName' => "Racer $i"]);
        }
        $results = $this->fire(array_map(fn(array $m) => $this->join($m['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => $sponsor['code']]), $members));

        $this->assertSame(array_fill(0, 12, 201), array_column($results, 'status'), json_encode($results));
        $newIds = array_map(fn(array $r) => $this->bcId($r['body']['data']['Uuid']), $results);
        $this->assertCount(12, array_unique($newIds), 'twelve distinct BCs');

        // every new BC placed exactly once, inside the sponsor's subtree, credited to the sponsor
        $subtree = $this->subtree($sponsor['id']);
        $this->assertEqualsCanonicalizing($newIds, $subtree, 'all 12 sit under the sponsor, nothing else does');
        foreach ($newIds as $id) {
            $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM placement_log WHERE BoardContributionId = ?', [$id]));
            $this->assertSame($sponsor['id'], (int) $this->scalar('SELECT ReferredByBcId FROM board_contribution WHERE Id = ?', [$id]),
                'referral credit stays with the code owner, even after spillover');
        }
        $this->assertSame(1, (int) $this->scalar('SELECT HasReferred FROM board_contribution WHERE Id = ?', [$sponsor['id']]));

        // breadth-first: levels below the sponsor hold 2, 4, then the remaining 6 — whatever the arrival order
        $this->assertSame([1 => 2, 2 => 4, 3 => 6], $this->levelCounts($sponsor['id']));
        $this->assertSame(2, $this->directChildren($sponsor['id']));
        $this->assertSame(10, (int) $this->scalar("SELECT COUNT(*) FROM placement_log WHERE SponsorBcId = ? AND IsSpillover = 1", [$sponsor['id']]));
        $this->assertSame(12, (int) $this->scalar('SELECT TotalPartnersUnder FROM board_contribution WHERE Id = ?', [$sponsor['id']]));
        $this->assertTreeInvariants();
    }

    /** The same Idempotency-Key sent 6 times at once by one member: one BC, one payment, one seat. */
    public function testSimultaneousRetriesWithOneIdempotencyKeyCreateOneBc(): void
    {
        $sponsor = $this->paidBc($this->verifiedMember());
        $m = $this->verifiedMember();
        $key = self::newKey();
        $req = $this->join($m['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => $sponsor['code']], $key);
        $results = $this->fire(array_fill(0, 6, $req));

        $statuses = array_column($results, 'status');
        $this->assertContains(201, $statuses, json_encode($results));
        foreach ($results as $r) {
            // the winner and the replays get the BC; a request that arrives while the first is still running is told to retry
            $this->assertContains($r['status'], [201, 409], json_encode($r));
        }
        $uuids = array_unique(array_filter(array_map(fn(array $r) => $r['body']['data']['Uuid'] ?? null, $results)));
        $this->assertCount(1, $uuids, 'every successful answer names the same BC');
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE PersonalIdentityId = ?', [$m['id']]));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM contribution_payment cp JOIN board_contribution b ON b.Id = cp.BoardContributionId WHERE b.PersonalIdentityId = ?', [$m['id']]));
        $this->assertSame('5000.00', (string) $this->scalar('SELECT TotalContributed FROM personal_identity WHERE Id = ?', [$m['id']]));
        $this->assertSame(1, $this->directChildren($sponsor['id']));
        $this->assertTreeInvariants();
    }

    /** 10 members without a code at once: all auto-assigned, every seat distinct, capacity never exceeded. */
    public function testSimultaneousJoinsWithoutReferralAreAutoAssignedWithoutCapacityBreach(): void
    {
        $entry = $this->paidBc($this->verifiedMember());
        self::$pdo->prepare("UPDATE system_setting SET SettingValue = ? WHERE SettingKey = 'PLACEMENT_ENTRY_BC_UUID'")->execute([$entry['uuid']]);
        try {
            $members = [];
            for ($i = 0; $i < 10; $i++) {
                $members[] = $this->verifiedMember();
            }
            $results = $this->fire(array_map(fn(array $m) => $this->join($m['token'], ['PaymentMethod' => 'CASH']), $members));
        } finally {
            self::$pdo->exec("UPDATE system_setting SET SettingValue = 'AUTO' WHERE SettingKey = 'PLACEMENT_ENTRY_BC_UUID'");
        }
        $this->assertSame(array_fill(0, 10, 201), array_column($results, 'status'), json_encode($results));
        $newIds = array_map(fn(array $r) => $this->bcId($r['body']['data']['Uuid']), $results);
        $this->assertEqualsCanonicalizing($newIds, $this->subtree($entry['id']));
        $this->assertSame([1 => 2, 2 => 4, 3 => 4], $this->levelCounts($entry['id']));
        foreach ($newIds as $id) {
            $row = $this->row('SELECT ReferredByBcId, PlacementSponsorBcId FROM board_contribution WHERE Id = ?', [$id]);
            $this->assertNull($row['ReferredByBcId'], 'auto-assignment is not a referral');
            $this->assertSame($entry['id'], (int) $row['PlacementSponsorBcId']);
        }
        $this->assertSame(0, (int) $this->scalar('SELECT HasReferred FROM board_contribution WHERE Id = ?', [$entry['id']]));
        $this->assertTreeInvariants();
    }


    /** Migration 0039: even a direct SQL write cannot give a node a 3rd child or place one BC twice. */
    public function testTheDatabaseRefusesAThirdChildAndADuplicatePlacement(): void
    {
        $sponsor = $this->paidBc($this->verifiedMember());
        $a = $this->paidBcWithCode($this->verifiedMember(), $sponsor['code']);
        $b = $this->paidBcWithCode($this->verifiedMember(), $sponsor['code']);
        $c = $this->paidBc($this->verifiedMember());      // somewhere else in the tree
        $refused = function (string $sql, array $params) : string {
            try {
                self::$pdo->prepare($sql)->execute($params);
            } catch (\PDOException $e) {
                return $e->getMessage();
            }
            return 'ACCEPTED';
        };
        $before = $this->row('SELECT LeftChildBcId, RightChildBcId FROM board_contribution WHERE Id = ?', [$sponsor['id']]);
        $cUpline = $this->scalar('SELECT UplineBcId FROM board_contribution WHERE Id = ?', [$c['id']]);
        $cases = [
            'third child via UplineBcId' => [$refused('UPDATE board_contribution SET UplineBcId = ? WHERE Id = ?', [$sponsor['id'], $c['id']]), 'at most 2 direct children'],
            'same BC under a second parent (other side)' => [$refused('UPDATE board_contribution SET RightChildBcId = ? WHERE Id = ? AND RightChildBcId IS NULL', [$a['id'], $c['id']]), 'already placed'],
            'same BC under a second parent (same side)' => [$refused('UPDATE board_contribution SET LeftChildBcId = ? WHERE Id = ? AND LeftChildBcId IS NULL', [$a['id'], $c['id']]), 'uq_bc_left_child'],
            'same BC on both sides' => [$refused('UPDATE board_contribution SET RightChildBcId = LeftChildBcId WHERE Id = ?', [$sponsor['id']]), ''],
            'own parent' => [$refused('UPDATE board_contribution SET UplineBcId = Id WHERE Id = ?', [$c['id']]), 'own parent'],
            'second placement_log row' => [$refused("INSERT INTO placement_log (BoardContributionId, Mode, SponsorBcId, ReferredByBcId, PlacementParentBcId, Side, DepthBelowSponsor, IsSpillover, CreatedAt)
                SELECT BoardContributionId, Mode, SponsorBcId, ReferredByBcId, PlacementParentBcId, Side, DepthBelowSponsor, IsSpillover, CreatedAt FROM placement_log WHERE BoardContributionId = ?", [$b['id']]), 'uq_plog_bc'],
        ];
        foreach ($cases as $label => [$message, $expect]) {
            $this->assertNotSame('ACCEPTED', $message, "$label must be refused");
            if ($expect !== '') {
                $this->assertStringContainsString($expect, $message, $label);
            }
        }
        $this->assertSame($before, $this->row('SELECT LeftChildBcId, RightChildBcId FROM board_contribution WHERE Id = ?', [$sponsor['id']]));
        $this->assertSame($cUpline, $this->scalar('SELECT UplineBcId FROM board_contribution WHERE Id = ?', [$c['id']]), 'the other BC kept its parent');
        $this->assertSame(2, $this->directChildren($sponsor['id']));
        $this->assertTreeInvariants();
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{id:int,uuid:string,code:string} */
    private function paidBc(array $member): array
    {
        $r = $this->createBc($member['token']);
        $this->assertSame(201, $r['status'], json_encode($r['json']) . $this->serverLog());
        return ['id' => $this->bcId($r['json']['data']['Uuid']), 'uuid' => $r['json']['data']['Uuid'], 'code' => $r['json']['data']['ReferralCode']];
    }

    /** @return array{id:int,uuid:string,code:string} */
    private function paidBcWithCode(array $member, string $code): array
    {
        $r = $this->createBc($member['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => $code]);
        $this->assertSame(201, $r['status'], json_encode($r['json']) . $this->serverLog());
        return ['id' => $this->bcId($r['json']['data']['Uuid']), 'uuid' => $r['json']['data']['Uuid'], 'code' => $r['json']['data']['ReferralCode']];
    }

    /** @return array<string,mixed> */
    private function join(string $token, array $body, ?string $key = null): array
    {
        return ['method' => 'POST', 'path' => '/api/v1/board-contributions', 'body' => $body,
            'headers' => self::bearer($token) + ['Idempotency-Key' => $key ?? self::newKey()]];
    }

    /**
     * Start one worker process per request, release them all at the same instant, collect the answers.
     * @param list<array<string,mixed>> $requests
     * @return list<array{status:int,body:mixed,error:list<string>}>
     */
    private function fire(array $requests): array
    {
        $worker = dirname(__DIR__, 2) . '/Support/concurrent-request.php';
        $prepend = (string) ini_get('auto_prepend_file');
        $startAt = microtime(true) + 1.5;               // time for every process to boot and connect first
        $procs = [];
        foreach ($requests as $i => $req) {
            $cmd = [PHP_BINARY];
            if ($prepend !== '') {
                $cmd[] = '-d';
                $cmd[] = "auto_prepend_file=$prepend";
            }
            array_push($cmd, $worker, sprintf('%.6f', $startAt), base64_encode(json_encode($req)));
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($p, 'worker started');
            $procs[$i] = [$p, $pipes];
        }
        $out = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($p);
            $decoded = json_decode(trim((string) $stdout), true);
            $this->assertIsArray($decoded, "worker $i: $stdout $stderr");
            $this->assertSame([], $decoded['error'], "worker $i server log");
            $out[] = $decoded;
        }
        // proof of real concurrency: every request had started before the first one finished
        $this->assertLessThan(min(array_column($out, 'finished')), max(array_column($out, 'started')),
            'the requests overlapped in time (they were not run one after another)');
        return $out;
    }

    private function bcId(string $uuid): int
    {
        return (int) $this->scalar('SELECT Id FROM board_contribution WHERE Uuid = ?', [$uuid]);
    }

    private function directChildren(int $id): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE UplineBcId = ?', [$id]);
    }

    /** @return list<int> every BC below $rootId */
    private function subtree(int $rootId): array
    {
        $ids = [];
        $frontier = [$rootId];
        while ($frontier !== []) {
            $in = implode(',', array_map('intval', $frontier));
            $frontier = array_map('intval', self::$pdo->query("SELECT Id FROM board_contribution WHERE UplineBcId IN ($in)")->fetchAll(\PDO::FETCH_COLUMN));
            array_push($ids, ...$frontier);
        }
        return $ids;
    }

    /** @return array<int,int> depth below $rootId → number of BCs at that depth */
    private function levelCounts(int $rootId): array
    {
        $counts = [];
        $frontier = [$rootId];
        for ($depth = 1; $frontier !== []; $depth++) {
            $in = implode(',', array_map('intval', $frontier));
            $frontier = array_map('intval', self::$pdo->query("SELECT Id FROM board_contribution WHERE UplineBcId IN ($in)")->fetchAll(\PDO::FETCH_COLUMN));
            if ($frontier !== []) {
                $counts[$depth] = count($frontier);
            }
        }
        return $counts;
    }

    /** Database-wide: no node with > 2 children, child pointers agree with UplineBcId, one placement per BC. */
    private function assertTreeInvariants(): void
    {
        $q = fn(string $sql) => (int) self::$pdo->query($sql)->fetchColumn();
        $this->assertSame(0, $q('SELECT COUNT(*) FROM (SELECT UplineBcId FROM board_contribution WHERE UplineBcId IS NOT NULL GROUP BY UplineBcId HAVING COUNT(*) > 2) x'), 'a node with > 2 children');
        $this->assertSame(0, $q('SELECT COUNT(*) FROM board_contribution c JOIN board_contribution p ON p.Id = c.UplineBcId
            WHERE NOT (p.LeftChildBcId <=> c.Id OR p.RightChildBcId <=> c.Id)'), 'child not linked from its parent');
        $this->assertSame(0, $q('SELECT COUNT(*) FROM board_contribution p JOIN board_contribution c ON c.Id IN (p.LeftChildBcId, p.RightChildBcId)
            WHERE NOT (c.UplineBcId <=> p.Id)'), 'parent points at a child that names another parent');
        $this->assertSame(0, $q('SELECT COUNT(*) FROM (SELECT BoardContributionId FROM placement_log GROUP BY BoardContributionId HAVING COUNT(*) > 1) x'), 'double placement');
    }
}
