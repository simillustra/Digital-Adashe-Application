<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;

/**
 * Phase 5 deliverable 9 — IDOR: member A cannot read member B's Board Contribution.
 * Another member's BC answers exactly like a BC that does not exist (404, same body), so UUIDs cannot be
 * probed for existence. Admin-only data is never reachable with a member token.
 */
final class IdorTest extends ApiTestCase
{
    use AdminFixtures;

    /** @var list<array<string,mixed>> */
    private static array $evidence = [];

    public static function tearDownAfterClass(): void
    {
        if (self::$evidence !== [] && ($dir = getenv('PHASE5_EVIDENCE_DIR'))) {
            @mkdir($dir, 0775, true);
            file_put_contents($dir . '/idor.json', json_encode(self::$evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
        parent::tearDownAfterClass();
    }

    public function testMemberACannotReadMemberBsBoardContribution(): void
    {
        $a = $this->memberWithBc();
        $b = $this->memberWithBc();
        $ghost = '00000000-0000-4000-8000-00000000abcd';

        foreach (['', '/status'] as $suffix) {
            $own = $this->call('GET', "/api/v1/board-contributions/{$a['bcUuid']}$suffix", null, self::bearer($a['token']));
            $this->assertSame(200, $own['status'], "own BC$suffix");

            $other = $this->call('GET', "/api/v1/board-contributions/{$b['bcUuid']}$suffix", null, self::bearer($a['token']));
            $missing = $this->call('GET', "/api/v1/board-contributions/$ghost$suffix", null, self::bearer($a['token']));
            $this->assertSame(404, $other['status'], "A reading B's BC$suffix");
            $this->assertSame($missing['json'], $other['json'], 'indistinguishable from a missing BC');
            $this->assertStringNotContainsString($b['code'], json_encode($other['json']));
            self::$evidence[] = ['request' => "GET /api/v1/board-contributions/{B}$suffix with A's token", 'status' => $other['status'], 'body' => $other['json']];
        }

        // /me lists only A's BCs
        $mine = $this->call('GET', '/api/v1/me/board-contributions', null, self::bearer($a['token']));
        $uuids = array_column($mine['json']['data'], 'Uuid');
        $this->assertSame([$a['bcUuid']], $uuids);
        self::$evidence[] = ['request' => "GET /api/v1/me/board-contributions with A's token", 'status' => $mine['status'], 'uuids' => $uuids,
            'contains_B' => in_array($b['bcUuid'], $uuids, true)];

        // the admin view of B's BC is not reachable with A's member token
        $adm = $this->call('GET', "/api/v1/admin/board-contributions/{$b['bcUuid']}", null, self::bearer($a['token']));
        $this->assertSame(401, $adm['status']);
        self::$evidence[] = ['request' => "GET /api/v1/admin/board-contributions/{B} with A's member token", 'status' => $adm['status']];
    }

    public function testMemberCannotReadAnotherMembersIdentityOrPayoutsThroughAdminRoutes(): void
    {
        $a = $this->memberWithBc();
        $b = $this->memberWithBc();
        $bPi = (string) $this->scalar('SELECT Uuid FROM personal_identity WHERE Id = ?', [$b['piId']]);
        foreach (["/api/v1/admin/personal-identities/$bPi", '/api/v1/admin/personal-identities', '/api/v1/admin/payouts',
                  '/api/v1/admin/audit-logs', '/api/v1/admin/dashboard'] as $path) {
            $r = $this->call('GET', $path, null, self::bearer($a['token']));
            $this->assertSame(401, $r['status'], $path);
            $this->assertStringNotContainsString($b['email'], json_encode($r['json']));
        }
    }

    public function testBcUuidsAreNotGuessable(): void
    {
        $a = $this->memberWithBc();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $a['bcUuid'], 'random v4 UUID, not a sequence');
    }
}
