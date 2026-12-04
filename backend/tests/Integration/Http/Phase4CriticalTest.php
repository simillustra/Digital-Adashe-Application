<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Infrastructure\RateLimit\RateLimiterInterface;
use Adashe\Infrastructure\RateLimit\RateLimitResult;
use Adashe\Tests\Support\ApiTestCase;
use Adashe\Tests\Support\Phase4Report;

/**
 * Phase 4 CRITICAL tests T1–T5 (progression, payouts, reinsertion) — end to end over the HTTP kernel.
 *
 * Every network is built through the real API (register → KYC VERIFIED → POST /board-contributions with
 * ReferralCode), so placement, the BoardProgressionJob, sp_AdvanceBoardLevel and sp_ProcessReinsertion all run
 * exactly as in production. Amounts are compared as exact DECIMAL strings from MySQL.
 *
 * Each test records its exact amounts in Phase4Report; tearDownAfterClass writes tests/REPORT.md.
 * A test that fails records nothing, so REPORT.md then shows it as NOT GREEN.
 */
final class Phase4CriticalTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->boot(self::unlimited());   // networks register many members from one test IP; limits are tested in Phase 2
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$pdo !== null) {
            Phase4Report::write(self::$pdo);
        }
        parent::tearDownAfterClass();
    }

    // ---------------------------------------------------------------- T1

    /** T1 — Advance pays L3 = 7500. */
    public function testT1AdvanceToL3Pays7500(): void
    {
        [$a] = $this->network(8);           // A + 7 partners → A has 8 partners = fn_GetMinPartnersForLevel('L3')

        $bc = $this->row('SELECT * FROM board_contribution WHERE Id = ?', [$a['bcId']]);
        $this->assertSame('L3', $bc['CurrentLevel']);
        $this->assertSame('Bronze-1', $bc['BoardName']);

        $l3 = $this->row("SELECT * FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L3'", [$a['bcId']]);
        $this->assertSame('7500.00', $l3['GrossAmount']);
        $this->assertSame('0.00', $l3['ReinsertionFee']);
        $this->assertSame('7500.00', $l3['NetAmount']);
        $this->assertSame('CALCULATED', $l3['Status']);
        $this->assertSame('0', (string) $l3['IsReferralBonus']);

        // advance audited + board.graduated queued
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'LEVEL_ADVANCED' AND EntityId = ?
            AND JSON_UNQUOTE(JSON_EXTRACT(NewValues, '$.Level')) = 'L3'", [$a['bcId']]));
        $this->assertGraduatedMail($a['email'], 'Bronze-1', '₦7,500.00');

        // CALCULATED → READY → PAID, wallet + 7500.00 exactly
        $admin = $this->adminToken('TREASURER');
        $before = (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id = ?', [$a['piId']]);
        $batch = $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($admin));
        $this->assertSame(200, $batch['status'], json_encode($batch['json']));
        $this->assertSame('READY', $this->scalar('SELECT Status FROM payout_ledger WHERE Id = ?', [$l3['Id']]));

        $paid = $this->call('POST', "/api/v1/admin/payouts/{$l3['Uuid']}/mark-paid", ['PaymentReference' => 'BANK-REF-T1-001'], self::bearer($admin));
        $this->assertSame(200, $paid['status'], json_encode($paid['json']));
        $this->assertSame('PAID', $paid['json']['data']['Status']);
        $this->assertSame(7500.0, (float) $paid['json']['data']['NetAmount']);
        $after = (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id = ?', [$a['piId']]);
        $delta = (string) $this->scalar('SELECT CAST(? AS DECIMAL(15,2)) - CAST(? AS DECIMAL(15,2))', [$after, $before]);
        $this->assertSame('7500.00', $delta);
        $this->assertSame('7500.00', (string) $this->scalar(
            "SELECT Amount FROM wallet_transaction WHERE RelatedPayoutId = ? AND Type = 'PAYOUT_CREDIT'", [$l3['Id']]));
        $this->assertMailTo($a['email'], 'payout.credited', '₦7,500.00');

        Phase4Report::record('T1', 'Advance pays L3 = 7500', [
            'BC level after 8 partners' => $bc['CurrentLevel'] . ' / ' . $bc['BoardName'],
            'payout_ledger L3 Gross / Fee / Net' => "{$l3['GrossAmount']} / {$l3['ReinsertionFee']} / {$l3['NetAmount']}",
            'Status flow' => 'CALCULATED → READY (batch-run) → PAID (mark-paid)',
            'Wallet delta after mark-paid' => $delta,
        ]);
    }

    // ---------------------------------------------------------------- T2

    /** T2 — reaching L2 with HasReferred = 0 pays NO referral bonus. */
    public function testT2L2WithoutReferralPaysNothing(): void
    {
        // A (organic) → R joins with A's code (R.HasReferred stays 0) → more members join with A's code and spill
        // breadth-first under R until R's tree (incl. R) has 4 partners = fn_GetMinPartnersForLevel('L2').
        $a = $this->member();
        $aBc = $this->bc($a);
        $r = $this->member();
        $rBc = $this->bc($r, $aBc['code']);
        $s = $this->bc($this->member(), $aBc['code']);   // A's 2nd slot
        // spill breadth-first: R.L, R.R, S.L, S.R, R.L.L … until R has 3 partners under it
        for ($i = 0; $i < 8 && (int) $this->scalar('SELECT TotalPartnersUnder FROM board_contribution WHERE Id = ?', [$rBc['bcId']]) < 3; $i++) {
            $this->bc($this->member(), $aBc['code']);
        }

        $bc = $this->row('SELECT * FROM board_contribution WHERE Id = ?', [$rBc['bcId']]);
        $this->assertSame('0', (string) $bc['HasReferred'], 'Nobody used R\'s code.');
        $this->assertGreaterThanOrEqual(3, (int) $bc['TotalPartnersUnder']);
        $this->assertSame('L2', $bc['CurrentLevel']);
        $this->assertSame('Bronze-2', $bc['BoardName']);
        $rows = (int) $this->scalar('SELECT COUNT(*) FROM payout_ledger WHERE BoardContributionId = ?', [$rBc['bcId']]);
        $sum = (string) $this->scalar('SELECT COALESCE(SUM(NetAmount), 0.00) FROM payout_ledger WHERE BoardContributionId = ?', [$rBc['bcId']]);
        $this->assertSame(0, $rows, 'No L2 payout row when HasReferred = 0.');
        $this->assertSame('0.00', $sum);
        $this->assertSame('0', (string) $bc['ReferralBonusPaid']);
        // the advance itself is still audited and notified (board.graduated, PayoutAmount 0)
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'LEVEL_ADVANCED' AND EntityId = ?", [$rBc['bcId']]));
        $this->assertGraduatedMail($r['email'], 'Bronze-2', null);
        unset($s);

        Phase4Report::record('T2', 'L2 + HasReferred = 0 → no bonus', [
            'R HasReferred' => '0',
            'R level' => $bc['CurrentLevel'] . ' / ' . $bc['BoardName'] . ' (partners incl. self: ' . ((int) $bc['TotalPartnersUnder'] + 1) . ')',
            'payout_ledger rows for R' => (string) $rows,
            'Total paid to R at L2' => $sum,
        ]);
    }

    // ---------------------------------------------------------------- T3

    /** T3 — reaching L2 with HasReferred = 1 pays exactly 1250. */
    public function testT3L2WithReferralPays1250(): void
    {
        $r = $this->member();
        $rBc = $this->bc($r);
        for ($i = 0; $i < 3; $i++) {                     // 3 members use R's own code → R has 4 partners
            $this->bc($this->member(), $rBc['code']);
        }
        $bc = $this->row('SELECT * FROM board_contribution WHERE Id = ?', [$rBc['bcId']]);
        $this->assertSame('1', (string) $bc['HasReferred']);
        $this->assertSame('L2', $bc['CurrentLevel']);
        $l2 = $this->row("SELECT * FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$rBc['bcId']]);
        $this->assertSame('1250.00', $l2['GrossAmount']);
        $this->assertSame('1250.00', $l2['NetAmount']);
        $this->assertSame('1', (string) $l2['IsReferralBonus']);
        $this->assertSame('CALCULATED', $l2['Status']);
        $this->assertSame('1', (string) $bc['ReferralBonusPaid']);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM payout_ledger WHERE BoardContributionId = ?', [$rBc['bcId']]),
            'Exactly one bonus row.');
        $this->assertGraduatedMail($r['email'], 'Bronze-2', '₦1,250.00');

        Phase4Report::record('T3', 'L2 + HasReferred = 1 → 1250', [
            'R HasReferred' => '1',
            'R level' => $bc['CurrentLevel'] . ' / ' . $bc['BoardName'],
            'payout_ledger L2 Gross / Net / IsReferralBonus' => "{$l2['GrossAmount']} / {$l2['NetAmount']} / {$l2['IsReferralBonus']}",
        ]);
    }

    // ---------------------------------------------------------------- T4

    /**
     * T4 — L9 reinsertion: a full 512-partner network (PRD acceptance scenario).
     * Member i (1..512) joins with the code of BC ⌊i/2⌋ → complete binary tree; the root reaches L9.
     */
    public function testT4L9ReinsertionCredits370000AndCreatesNewBc(): void
    {
        // Production mode: jobs are deferred until after the response (DeferredQueue). The 512 members are
        // created as fixtures (KYC VERIFIED + session) to keep the run short on slow disks; every BC is still
        // created through POST /api/v1/board-contributions. Then the queued BoardProgressionJobs run, timed.
        $this->boot(self::unlimited(), 'deferred');
        $members = $this->fixtureMembers(512);
        $t0 = microtime(true);
        $net = $this->network(512, $members);
        $placementSeconds = microtime(true) - $t0;
        // Domain Rules §7: the reinserted BC is placed by PlacementService from the auto-assign entry node. Point the
        // entry node at a fresh BC outside this network, so the reinsertion seat cannot change the 512-network figures.
        $anchor = $this->bc($this->fixtureMembers(1)[0]);
        $ids = array_column($net, 'bcId');
        $this->assertSame([], array_values(array_intersect((new \Adashe\Infrastructure\Persistence\BoardContributionRepository(self::$pdo))->ancestorIds($anchor['bcId']), $ids)),
            'The anchor BC must sit outside the 512 network.');
        self::$pdo->prepare("UPDATE system_setting SET SettingValue = ? WHERE SettingKey = 'PLACEMENT_ENTRY_BC_UUID'")->execute([$anchor['bcUuid']]);
        try {
        // NFR-PERF-002 measures the engine: exactly what the 511 queued BoardProgressionJobs do, in queue order.
        $t1 = microtime(true);
        foreach (array_slice($net, 1) as $joined) {
            $this->app->progression->onPlaced($joined['bcId']);
        }
        $seconds = microtime(true) - $t1;
        } finally {
            self::$pdo->exec("UPDATE system_setting SET SettingValue = 'AUTO' WHERE SettingKey = 'PLACEMENT_ENTRY_BC_UUID'");
        }
        // Then the real queue: the 511 BoardProgressionJobs (now no-ops — the engine is idempotent) and every
        // notification job (bc.created, board.graduated, reinsertion.completed) are sent.
        $this->app->runDeferredJobs();
        $this->assertSame([], $this->errorLog, 'No server or job errors.' . $this->serverLog());
        $root = $net[0];

        // old BC → REINSERTED (it passed through L9)
        $old = $this->row('SELECT * FROM board_contribution WHERE Id = ?', [$root['bcId']]);
        $this->assertSame('REINSERTED', $old['Status']);
        $this->assertSame('L9', $old['CurrentLevel']);
        $this->assertSame('Platinum-1', $old['BoardName']);
        $this->assertSame('1', (string) $old['HasReferred']);

        // L9 ledger row: 375000 − 5000 = 370000, settled by reinsertion
        $l9 = $this->row("SELECT * FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L9'", [$root['bcId']]);
        $this->assertSame('375000.00', $l9['GrossAmount']);
        $this->assertSame('5000.00', $l9['ReinsertionFee']);
        $this->assertSame('370000.00', $l9['NetAmount']);
        $this->assertSame('PAID', $l9['Status']);

        // wallet + 370000.00 exactly once
        $wt = self::$pdo->prepare("SELECT Amount FROM wallet_transaction WHERE PersonalIdentityId = ? AND RelatedPayoutId = ?");
        $wt->execute([$root['piId'], $l9['Id']]);
        $credits = $wt->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(['370000.00'], $credits);
        $wallet = (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id = ?', [$root['piId']]);
        $this->assertSame('370000.00', $wallet, 'No other payout of the root has been marked paid yet.');

        // new BC: L1 / Bronze-3, CycleNumber + 1, HasReferred preserved, ACTIVE, credited from the fee
        $new = $this->row('SELECT * FROM board_contribution WHERE ReinsertedFromBcId = ?', [$root['bcId']]);
        $this->assertNotEmpty($new, 'New BC exists.');
        $this->assertSame('L1', $new['CurrentLevel']);
        $this->assertSame('Bronze-3', $new['BoardName']);
        $this->assertSame((int) $old['CycleNumber'] + 1, (int) $new['CycleNumber']);
        $this->assertSame($old['HasReferred'], $new['HasReferred']);
        $this->assertSame('ACTIVE', $new['Status']);
        $this->assertSame('5000.00', $new['ContributionAmount']);
        $this->assertSame((int) $old['PersonalIdentityId'], (int) $new['PersonalIdentityId']);
        $this->assertNotSame($old['ReferralCode'], $new['ReferralCode']);
        $this->assertMatchesRegularExpression('/^[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{10}$/', $new['ReferralCode'], 'CSPRNG referral code (D8).');

        // …and placed by PlacementService (Domain Rules §7), directly under the entry node
        $plog = $this->row('SELECT * FROM placement_log WHERE BoardContributionId = ?', [$new['Id']]);
        $this->assertSame('REINSERTION', $plog['Mode']);
        $this->assertSame($anchor['bcId'], (int) $plog['SponsorBcId']);
        // Directly under the entry node, or breadth-first below it when other BCs of the shared test database
        // (ancestors of this network that also reached L9 during the run) were reinserted there first.
        $repo = new \Adashe\Infrastructure\Persistence\BoardContributionRepository(self::$pdo);
        $this->assertContains($anchor['bcId'], $repo->ancestorIds((int) $new['Id']));
        $this->assertSame((int) $plog['PlacementParentBcId'], (int) $new['UplineBcId']);
        $this->assertNull($plog['ReferredByBcId']);
        $this->assertSame($anchor['bcId'], (int) $new['PlacementSponsorBcId']);
        $this->assertNull($new['ReferredByBcId'], 'A reinsertion is not a referral.');
        $reinsertedUnderAnchor = (int) $this->scalar("SELECT COUNT(*) FROM placement_log WHERE SponsorBcId = ? AND Mode = 'REINSERTION'", [$anchor['bcId']]);
        $this->assertSame($reinsertedUnderAnchor, (int) $this->scalar('SELECT TotalPartnersUnder FROM board_contribution WHERE Id = ?', [$anchor['bcId']]),
            'Every partner under the entry node is a reinsertion BC, each placed once.');
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PLACEMENT' AND EntityId = ?
            AND JSON_UNQUOTE(JSON_EXTRACT(NewValues, '$.Mode')) = 'REINSERTION'", [$new['Id']]));

        $log = $this->row('SELECT * FROM reinsertion_log WHERE OldBcId = ?', [$root['bcId']]);
        $this->assertSame((int) $new['Id'], (int) $log['NewBcId']);
        $this->assertSame('375000.00', $log['GrossPayout']);
        $this->assertSame('5000.00', $log['FeeAmount']);
        $this->assertSame('370000.00', $log['NetPayout']);
        $this->assertSame((int) $new['CycleNumber'], (int) $log['CycleNumber']);

        $pay = $this->row('SELECT * FROM contribution_payment WHERE BoardContributionId = ?', [$new['Id']]);
        $this->assertSame('REINSERTION_CREDIT', $pay['PaymentMethod']);
        $this->assertSame('5000.00', $pay['Amount']);

        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'REINSERTION_COMPLETED' AND EntityId = ?", [$root['bcId']]));
        $this->assertMailTo($root['email'], 'reinsertion.completed', '₦370,000.00');

        // L9 is never moved by batch-run and cannot be marked paid (no double credit)
        $admin = $this->adminToken('SUPER_ADMIN');
        $this->assertSame(200, $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($admin))['status']);
        $this->assertSame('PAID', $this->scalar('SELECT Status FROM payout_ledger WHERE Id = ?', [$l9['Id']]));
        $again = $this->call('POST', "/api/v1/admin/payouts/{$l9['Uuid']}/mark-paid", ['PaymentReference' => 'REINSERTION'], self::bearer($admin));
        $this->assertSame(422, $again['status']);
        $this->assertSame('370000.00', (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id = ?', [$root['piId']]));

        // replaying the engine changes nothing (idempotent)
        $this->app->progression->evaluate($root['bcId']);
        $this->app->progression->sweep();
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE ReinsertedFromBcId = ?', [$root['bcId']]));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM reinsertion_log WHERE OldBcId = ?', [$root['bcId']]));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM placement_log WHERE BoardContributionId = ?', [$new['Id']]));
        $this->assertSame($reinsertedUnderAnchor, (int) $this->scalar('SELECT TotalPartnersUnder FROM board_contribution WHERE Id = ?', [$anchor['bcId']]));

        // ---- PRD acceptance economics (AI-Native §11.1 / Proposal §5.2) on exactly these 512 BCs
        $in = implode(',', array_map('intval', $ids));
        $inflow = (string) $this->scalar("SELECT SUM(Amount) FROM contribution_payment WHERE BoardContributionId IN ($in)");
        $gross = (string) $this->scalar("SELECT SUM(GrossAmount) FROM payout_ledger WHERE BoardContributionId IN ($in)");
        $netSum = (string) $this->scalar("SELECT SUM(NetAmount) FROM payout_ledger WHERE BoardContributionId IN ($in)");
        $surplus = (string) $this->scalar('SELECT CAST(? AS DECIMAL(15,2)) - CAST(? AS DECIMAL(15,2))', [$inflow, $gross]);
        $levels = [];
        foreach (self::$pdo->query("SELECT CurrentLevel, COUNT(*) c FROM board_contribution WHERE Id IN ($in) GROUP BY CurrentLevel ORDER BY CurrentLevel") as $row) {
            $levels[$row['CurrentLevel']] = (int) $row['c'];
        }
        $this->assertSame('2560000.00', $inflow);
        $this->assertSame('1890000.00', $gross);
        $this->assertSame('1885000.00', $netSum);
        $this->assertSame('670000.00', $surplus);
        $this->assertSame(['L1' => 384, 'L2' => 64, 'L3' => 32, 'L4' => 16, 'L5' => 8, 'L6' => 4, 'L7' => 2, 'L8' => 1, 'L9' => 1], $levels);
        $this->assertLessThan(60.0, $seconds, sprintf(
            'NFR-PERF-002: progression of a 512 network < 60 s. This MySQL needs %.1f ms per commit (fast disks: < 5 ms); '
            . 'see PHASE4_NOTES §8 if your dev MySQL is slow.', $this->msPerCommit()));

        Phase4Report::record('T4', 'L9 reinsertion → wallet +370000, new BC exists, old REINSERTED', [
            'L9 payout_ledger Gross / Fee / Net / Status' => "{$l9['GrossAmount']} / {$l9['ReinsertionFee']} / {$l9['NetAmount']} / {$l9['Status']}",
            'Wallet credit (wallet_transaction)' => implode(', ', $credits),
            'Root WalletBalance after reinsertion' => $wallet,
            'Old BC Status / Level' => "{$old['Status']} / {$old['CurrentLevel']} ({$old['BoardName']})",
            'New BC Level / Board / Cycle / HasReferred' => "{$new['CurrentLevel']} / {$new['BoardName']} / {$new['CycleNumber']} / {$new['HasReferred']}",
            'reinsertion_log Gross / Fee / Net' => "{$log['GrossPayout']} / {$log['FeeAmount']} / {$log['NetPayout']}",
            'New BC contribution_payment' => "{$pay['PaymentMethod']} {$pay['Amount']}",
            'New BC placement (PlacementService)' => "placement_log Mode {$plog['Mode']}, sponsor = entry node, parent BC {$plog['PlacementParentBcId']}, ReferredByBcId NULL; reinsertion BCs under the entry node: $reinsertedUnderAnchor",
            'mark-paid on the L9 row' => '422 (settled by reinsertion; no double credit)',
            '512-network inflow / gross / net / surplus' => "$inflow / $gross / $netSum / $surplus",
            'Final level distribution' => json_encode($levels),
            '512 BCs via API (wall time)' => sprintf('%.1f s', $placementSeconds),
            'Progression of the 512 network (NFR-PERF-002 < 60 s)' => sprintf('%.1f s', $seconds),
            'MySQL commit latency on this machine' => sprintf('%.1f ms', $this->msPerCommit()),
        ]);
    }

    // ---------------------------------------------------------------- T5

    /** T5 — mark-paid rejects non-READY payouts; replay is safe. */
    public function testT5MarkPaidRejectsNonReadyAndReplayIsSafe(): void
    {
        [$a] = $this->network(4);                      // A at L2 with referral bonus 1250 (CALCULATED)
        $l2 = $this->row("SELECT * FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$a['bcId']]);
        $this->assertSame('CALCULATED', $l2['Status']);
        $treasurer = $this->adminToken('TREASURER');
        $url = "/api/v1/admin/payouts/{$l2['Uuid']}/mark-paid";
        $walletBefore = (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id = ?', [$a['piId']]);

        // 1. CALCULATED → 422, nothing changes
        $r = $this->call('POST', $url, ['PaymentReference' => 'BANK-REF-T5-001'], self::bearer($treasurer));
        $this->assertSame(422, $r['status']);
        $this->assertSame('BUSINESS_RULE_VIOLATION', $r['json']['error']['code']);
        $this->assertSame('CALCULATED', $this->scalar('SELECT Status FROM payout_ledger WHERE Id = ?', [$l2['Id']]));

        // 2. FAILED → 422
        self::$pdo->prepare("UPDATE payout_ledger SET Status = 'FAILED' WHERE Id = ?")->execute([$l2['Id']]);
        $this->assertSame(422, $this->call('POST', $url, ['PaymentReference' => 'BANK-REF-T5-001'], self::bearer($treasurer))['status']);
        self::$pdo->prepare("UPDATE payout_ledger SET Status = 'CALCULATED' WHERE Id = ?")->execute([$l2['Id']]);

        // 3. validation / unknown id / auth / role
        $this->assertSame(422, $this->call('POST', $url, ['PaymentReference' => ''], self::bearer($treasurer))['status']);
        $this->assertSame(404, $this->call('POST', '/api/v1/admin/payouts/00000000-0000-4000-8000-000000000000/mark-paid',
            ['PaymentReference' => 'X-123'], self::bearer($treasurer))['status']);
        $this->assertSame(401, $this->call('POST', $url, ['PaymentReference' => 'X-123'])['status']);
        $this->assertSame(401, $this->call('POST', $url, ['PaymentReference' => 'X-123'], self::bearer($a['token']))['status'],
            'A member token is never accepted on an admin route.');
        $this->assertSame(403, $this->call('POST', $url, ['PaymentReference' => 'X-123'], self::bearer($this->adminToken('CEO')))['status'],
            'CEO may run the batch but not mark paid.');
        $this->assertSame(403, $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($this->adminToken('IDENTITY_OFFICER')))['status']);

        // 4. READY → PAID once (+1250.00)
        $this->assertSame(200, $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($treasurer))['status']);
        $ok = $this->call('POST', $url, ['PaymentReference' => 'BANK-REF-T5-001'], self::bearer($treasurer));
        $this->assertSame(200, $ok['status'], json_encode($ok['json']));
        $this->assertSame('', $ok['response']->getHeaderLine('Idempotent-Replayed'));
        $walletAfter = (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id = ?', [$a['piId']]);
        $delta = (string) $this->scalar('SELECT CAST(? AS DECIMAL(15,2)) - CAST(? AS DECIMAL(15,2))', [$walletAfter, $walletBefore]);
        $this->assertSame('1250.00', $delta);

        // 5. replay with the same reference → 200, Idempotent-Replayed, NO second credit
        $replay = $this->call('POST', $url, ['PaymentReference' => 'BANK-REF-T5-001'], self::bearer($treasurer));
        $this->assertSame(200, $replay['status']);
        $this->assertSame('true', $replay['response']->getHeaderLine('Idempotent-Replayed'));
        $this->assertSame($ok['json'], $replay['json']);

        // 6. a different reference on a PAID payout → 409, no credit
        $conflict = $this->call('POST', $url, ['PaymentReference' => 'BANK-REF-T5-999'], self::bearer($this->adminToken('SUPER_ADMIN')));
        $this->assertSame(409, $conflict['status']);

        $walletFinal = (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id = ?', [$a['piId']]);
        $this->assertSame($walletAfter, $walletFinal);
        $credits = (int) $this->scalar('SELECT COUNT(*) FROM wallet_transaction WHERE RelatedPayoutId = ?', [$l2['Id']]);
        $this->assertSame(1, $credits);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PAYOUT_MARKED_PAID' AND EntityId = ? AND ActorType = 'ADMIN'", [$l2['Id']]));
        $this->assertSame('BANK-REF-T5-001', $this->scalar('SELECT PaymentReference FROM payout_ledger WHERE Id = ?', [$l2['Id']]));

        Phase4Report::record('T5', 'mark-paid rejects non-READY / safe replay', [
            'CALCULATED → mark-paid' => '422 BUSINESS_RULE_VIOLATION (status unchanged)',
            'FAILED → mark-paid' => '422',
            'READY → mark-paid' => '200, wallet delta ' . $delta,
            'Replay, same PaymentReference' => '200 + Idempotent-Replayed: true, no credit',
            'PAID, different PaymentReference' => '409',
            'wallet_transaction rows for the payout' => (string) $credits,
            'Wallet after replay attempts' => $walletFinal . ' (unchanged)',
            'Auth / RBAC' => 'no token 401, member token 401, CEO mark-paid 403, IDENTITY_OFFICER batch-run 403',
        ]);
    }

    // ---------------------------------------------------------------- T6

    /** T6 — Domain Rules §6: a spillover parent whose code nobody used never gets HasReferred, so 0 at L2. */
    public function testT6SpilloverParentGetsNoHasReferredAndNoL2Bonus(): void
    {
        $a = $this->bc($this->member());
        $b = $this->bc($this->member(), $a['code']);              // A's LEFT
        $this->bc($this->member(), $a['code']);                   // A's RIGHT → A is full
        $d = $this->bc($this->member(), $a['code']);              // spills under B
        $plog = $this->row('SELECT * FROM placement_log WHERE BoardContributionId = ?', [$d['bcId']]);
        $this->assertSame($b['bcId'], (int) $plog['PlacementParentBcId']);
        $this->assertSame($a['bcId'], (int) $plog['ReferredByBcId']);
        $this->assertSame('1', (string) $plog['IsSpillover']);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'SPILLOVER' AND EntityId = ?", [$d['bcId']]));
        // keep spilling A's code until B has 3 partners under it (4 incl. B) → B reaches L2
        for ($i = 0; $i < 8 && (int) $this->scalar('SELECT TotalPartnersUnder FROM board_contribution WHERE Id = ?', [$b['bcId']]) < 3; $i++) {
            $this->bc($this->member(), $a['code']);
        }
        $bRow = $this->row('SELECT * FROM board_contribution WHERE Id = ?', [$b['bcId']]);
        $this->assertSame('0', (string) $bRow['HasReferred'], 'Spillover parent never gets HasReferred.');
        $this->assertSame('L2', $bRow['CurrentLevel']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM payout_ledger WHERE BoardContributionId = ? OR SourceBcId = ?', [$b['bcId'], $b['bcId']]));
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM commission_posting WHERE SourceBcId = ?', [$b['bcId']]));
        $this->assertSame('1', (string) $this->scalar('SELECT HasReferred FROM board_contribution WHERE Id = ?', [$a['bcId']]),
            'Only the BC whose code was used gets HasReferred.');
        $children = (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE UplineBcId = ?', [$b['bcId']]);
        $this->assertLessThanOrEqual(2, $children);

        Phase4Report::record('T6', 'Spillover parent without ReferralCode use → no HasReferred, 0 at L2', [
            'D joined with A\'s code' => "ReferredByBcId = A, PlacementParentBcId = B (spillover), audit SPILLOVER",
            'B HasReferred' => (string) $bRow['HasReferred'],
            'B level' => $bRow['CurrentLevel'] . ' / ' . $bRow['BoardName'],
            'payout_ledger + commission_posting rows for B' => '0 / 0',
            'A HasReferred' => '1',
        ]);
    }

    // ---------------------------------------------------------------- T7

    /** T7 — the direct referrer is not eligible (member SUSPENDED): the L2 bonus goes to the next eligible upline, once. */
    public function testT7IneligibleReferrerFallsBackToUplineOnce(): void
    {
        $this->setPolicy('UPLINE');
        $u = $this->member();
        $uBc = $this->bc($u);
        $r = $this->member();
        $rBc = $this->bc($r, $uBc['code']);                       // R referred by U → U.HasReferred = 1
        // A BC receives one L2 bonus per cycle ("already paid" is ineligible), so for U to be an eligible upline
        // it must not have been paid its own: U reaches L2 while U's member is suspended (that bonus goes to surplus).
        self::$pdo->prepare("UPDATE personal_identity SET AccountStatus = 'SUSPENDED' WHERE Id = ?")->execute([$u['piId']]);
        $this->bc($this->member(), $rBc['code']);
        $this->bc($this->member(), $rBc['code']);                 // U: 4 partners → L2 (suspended); R: 3 incl. itself
        $this->assertSame('L2', $this->scalar('SELECT CurrentLevel FROM board_contribution WHERE Id = ?', [$uBc['bcId']]));
        $this->assertSame('SURPLUS', $this->scalar('SELECT Outcome FROM commission_posting WHERE SourceBcId = ?', [$uBc['bcId']]));
        self::$pdo->prepare("UPDATE personal_identity SET AccountStatus = 'ACTIVE' WHERE Id = ?")->execute([$u['piId']]);
        self::$pdo->prepare("UPDATE personal_identity SET AccountStatus = 'SUSPENDED' WHERE Id = ?")->execute([$r['piId']]);
        $this->bc($this->member(), $rBc['code']);                 // R reaches L2 while its member is suspended

        $rRow = $this->row('SELECT * FROM board_contribution WHERE Id = ?', [$rBc['bcId']]);
        $this->assertSame('L2', $rRow['CurrentLevel']);
        $this->assertSame('1', (string) $rRow['HasReferred']);
        $this->assertSame('0', (string) $rRow['ReferralBonusPaid']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM payout_ledger WHERE BoardContributionId = ?', [$rBc['bcId']]),
            'Nothing is paid to the ineligible referrer.');

        $post = $this->row('SELECT * FROM commission_posting WHERE SourceBcId = ?', [$rBc['bcId']]);
        $this->assertSame(['POSTED', 'UPLINE', 'ACCOUNT_SUSPENDED', 'UPLINE', '1250.00'],
            [$post['Status'], $post['Outcome'], $post['IneligibleReason'], $post['PolicyApplied'], $post['Amount']]);
        $this->assertSame($uBc['bcId'], (int) $post['BeneficiaryBcId']);
        $fb = $this->row('SELECT * FROM payout_ledger WHERE Id = ?', [$post['PayoutLedgerId']]);
        $this->assertSame([$uBc['bcId'], $u['piId'], $rBc['bcId'], 'L2', 'REFERRAL_BONUS_FALLBACK', '1250.00', '0.00', '1250.00', '1', 'CALCULATED'],
            [(int) $fb['BoardContributionId'], (int) $fb['PersonalIdentityId'], (int) $fb['SourceBcId'], $fb['Level'], $fb['TxnType'],
             $fb['GrossAmount'], $fb['ReinsertionFee'], $fb['NetAmount'], (string) $fb['IsReferralBonus'], $fb['Status']]);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'COMMISSION_FALLBACK' AND EntityId = ?", [$rBc['bcId']]));
        // U now holds its one L2 bonus of this cycle
        $this->assertSame('1', (string) $this->scalar('SELECT ReferralBonusPaid FROM board_contribution WHERE Id = ?', [$uBc['bcId']]));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$uBc['bcId']]));
        $this->assertSame('ALREADY_PAID', $this->scalar('SELECT fn_ReferralCommissionIneligibility(?)', [$uBc['bcId']]));

        // fires once: replay the engine, the sweep and the service; the database refuses a duplicate
        $this->replayCommission($rBc['bcId']);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM commission_posting WHERE SourceBcId = ?', [$rBc['bcId']]));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM payout_ledger WHERE SourceBcId = ?', [$rBc['bcId']]));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'COMMISSION_FALLBACK' AND EntityId = ?", [$rBc['bcId']]));
        $this->assertDuplicateRefused("INSERT INTO payout_ledger (Uuid, BoardContributionId, PersonalIdentityId, Level, BoardName, GrossAmount, ReinsertionFee, NetAmount, IsReferralBonus, SourceBcId, Status)
            VALUES (UUID(), ?, ?, 'L2', 'Bronze-2', 1250.00, 0.00, 1250.00, 1, ?, 'CALCULATED')", [$uBc['bcId'], $u['piId'], $rBc['bcId']], 'uq_pl_bc_level');
        $this->assertDuplicateRefused("INSERT INTO commission_posting (Uuid, SourceBcId, Level, Amount, Status, IneligibleReason)
            VALUES (UUID(), ?, 'L2', 1250.00, 'PENDING_FALLBACK', 'ACCOUNT_SUSPENDED')", [$rBc['bcId']], 'uq_cpost_source_level');

        // the fallback row is paid like any payout: batch-run → mark-paid → U's wallet +1250.00 once
        $t = $this->adminToken('TREASURER');
        $this->assertSame(200, $this->call('POST', '/api/v1/admin/payouts/batch-run', null, self::bearer($t))['status']);
        $before = (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id = ?', [$u['piId']]);
        $paid = $this->call('POST', "/api/v1/admin/payouts/{$fb['Uuid']}/mark-paid", ['PaymentReference' => 'BANK-REF-T7-001'], self::bearer($t));
        $this->assertSame(200, $paid['status'], json_encode($paid['json']));
        $after = (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id = ?', [$u['piId']]);
        $delta = (string) $this->scalar('SELECT CAST(? AS DECIMAL(15,2)) - CAST(? AS DECIMAL(15,2))', [$after, $before]);
        $this->assertSame('1250.00', $delta);
        $this->assertSame('0.00', (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id = ?', [$r['piId']]));

        Phase4Report::record('T7', 'Ineligible referrer → fallback to the next eligible upline, fires once', [
            'R (direct referrer)' => "HasReferred 1, member SUSPENDED, reached {$rRow['CurrentLevel']}; payout rows for R: 0",
            'commission_posting' => "{$post['Status']} / {$post['Outcome']} / {$post['IneligibleReason']} / {$post['Amount']}",
            'Fallback payout_ledger row' => "BC U, SourceBcId R, {$fb['TxnType']}, {$fb['GrossAmount']} / {$fb['NetAmount']}",
            'After replaying engine + sweep + service ×2' => '1 posting, 1 fallback row, 1 COMMISSION_FALLBACK audit',
            'Duplicate insert' => 'refused by uq_pl_bc_level and uq_cpost_source_level',
            'U wallet delta after mark-paid' => $delta,
        ]);
    }

    // ---------------------------------------------------------------- T8

    /** T8 — no eligible upline (UPLINE policy) or SURPLUS policy: the bonus goes to the surplus / risk fund, once. */
    public function testT8IneligibleReferrerWithoutUplineOrSurplusPolicyGoesToRiskFundOnce(): void
    {
        $facts = [];
        try {
            // (a) UPLINE policy, but R joined without a code: no referral upline → surplus
            $this->setPolicy('UPLINE');
            [$ra, $posta, $rfa] = $this->suspendedReferrerAtL2(null);
            $this->assertSame([true], [$posta['PolicyApplied'] === 'UPLINE']);
            $facts['(a) UPLINE policy, no referral upline'] = "{$posta['Outcome']} / risk_fund_ledger {$rfa['Type']} {$rfa['Category']} {$rfa['Amount']}";

            // (b) SURPLUS policy, even though an eligible upline exists
            $this->setPolicy('SURPLUS');
            $u = $this->bc($this->member());
            [$rb, $postb, $rfb] = $this->suspendedReferrerAtL2($u['code']);
            $this->assertSame('SURPLUS', $postb['PolicyApplied']);
            $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM payout_ledger WHERE SourceBcId = ?', [$rb['bcId']]));
            // (c) UPLINE policy, but the only upline already received its own L2 bonus ("already paid") → surplus
            $this->setPolicy('UPLINE');
            $u2 = $this->bc($this->member());
            [$rc, $postc, $rfc] = $this->suspendedReferrerAtL2($u2['code']);
            $this->assertSame('1', (string) $this->scalar('SELECT ReferralBonusPaid FROM board_contribution WHERE Id = ?', [$u2['bcId']]));
            $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$u2['bcId']]),
                'The upline keeps exactly its own 1250.00 — never a second L2 bonus.');
            $facts['(c) UPLINE policy, upline already paid its own L2'] = "{$postc['Outcome']} / risk_fund_ledger {$rfc['Type']} {$rfc['Category']} {$rfc['Amount']}";
            $facts['(b) SURPLUS policy, eligible upline exists'] = "{$postb['Outcome']} / risk_fund_ledger {$rfb['Type']} {$rfb['Category']} {$rfb['Amount']}";

            foreach ([[$ra, $posta], [$rb, $postb], [$rc, $postc]] as [$r, $post]) {
                $this->replayCommission($r['bcId']);
                $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM commission_posting WHERE SourceBcId = ?', [$r['bcId']]));
                $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'COMMISSION_FALLBACK' AND EntityId = ?", [$r['bcId']]));
                $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM risk_fund_ledger WHERE Description LIKE ?", ['%' . $r['bcUuid'] . '%']));
            }
            $facts['After replaying engine + sweep + service ×2'] = '1 posting and 1 risk_fund_ledger row per referrer';
            $facts['Setting validation'] = 'PATCH COMMISSION_FALLBACK_POLICY=BOGUS → 422';
            $sa = $this->adminToken('SUPER_ADMIN');
            $bad = $this->call('PATCH', '/api/v1/admin/settings/COMMISSION_FALLBACK_POLICY', ['SettingValue' => 'BOGUS'], self::bearer($sa));
            $this->assertSame(422, $bad['status']);
        } finally {
            $this->setPolicy('UPLINE');
        }
        Phase4Report::record('T8', 'Ineligible referrer, no eligible (or only already-paid) upline, or SURPLUS policy → surplus / risk fund, fires once', $facts);
    }

    /**
     * R (joined with $uplineCode, or without a code) gets 3 referrals, its member is suspended before the 3rd,
     * so R reaches L2 ineligible. Asserts the SURPLUS posting and its risk-fund row.
     * @return array{0:array<string,mixed>,1:array<string,mixed>,2:array<string,mixed>}
     */
    private function suspendedReferrerAtL2(?string $uplineCode): array
    {
        $r = $this->member();
        $rBc = $this->bc($r, $uplineCode);
        $this->bc($this->member(), $rBc['code']);
        $this->bc($this->member(), $rBc['code']);
        self::$pdo->prepare("UPDATE personal_identity SET AccountStatus = 'SUSPENDED' WHERE Id = ?")->execute([$r['piId']]);
        $balBefore = (string) ($this->scalar('SELECT BalanceAfter FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1') ?? '0.00');
        $this->bc($this->member(), $rBc['code']);

        $this->assertSame('L2', $this->scalar('SELECT CurrentLevel FROM board_contribution WHERE Id = ?', [$rBc['bcId']]));
        $post = $this->row('SELECT * FROM commission_posting WHERE SourceBcId = ?', [$rBc['bcId']]);
        $this->assertSame(['POSTED', 'SURPLUS', 'ACCOUNT_SUSPENDED', '1250.00'], [$post['Status'], $post['Outcome'], $post['IneligibleReason'], $post['Amount']]);
        $this->assertNull($post['BeneficiaryBcId']);
        $this->assertNull($post['PayoutLedgerId']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM payout_ledger WHERE BoardContributionId = ? OR SourceBcId = ?', [$rBc['bcId'], $rBc['bcId']]));
        $rf = $this->row('SELECT * FROM risk_fund_ledger WHERE Id = ?', [$post['RiskFundLedgerId']]);
        $this->assertSame(['INFLOW', 'SURPLUS_ALLOCATION', '1250.00'], [$rf['Type'], $rf['Category'], $rf['Amount']]);
        $this->assertSame((string) $this->scalar('SELECT CAST(? AS DECIMAL(15,2)) + 1250.00', [$balBefore]), $rf['BalanceAfter']);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'RISK_FUND_ALLOCATED' AND EntityId = ?", [$rf['Id']]));
        return [$rBc, $post, $rf];
    }

    private function replayCommission(int $bcId): void
    {
        $commissions = new \Adashe\Application\Board\CommissionService(self::$pdo, new \Adashe\Infrastructure\Persistence\AuditLogger(self::$pdo));
        $this->app->progression->evaluate($bcId);
        $this->app->progression->sweep();
        $commissions->onLevelAdvance($bcId, 'L2');
        $commissions->onLevelAdvance($bcId, 'L2');
        $this->assertSame(0, $commissions->resolvePending());
    }

    private function setPolicy(string $policy): void
    {
        self::$pdo->prepare("UPDATE system_setting SET SettingValue = ? WHERE SettingKey = 'COMMISSION_FALLBACK_POLICY'")->execute([$policy]);
    }

    /** @param list<mixed> $params */
    private function assertDuplicateRefused(string $sql, array $params, string $key): void
    {
        try {
            self::$pdo->prepare($sql)->execute($params);
            $this->fail("Duplicate was not refused ($key).");
        } catch (\PDOException $e) {
            $this->assertStringContainsString($key, $e->getMessage());
        }
    }

    // ================================================================ helpers

    /** @return array{token:string,uuid:string,id:int,email:string,piId:int} */
    private function member(): array
    {
        $m = $this->verifiedMember();
        return ['token' => $m['token'], 'uuid' => $m['uuid'], 'id' => $m['id'], 'email' => $m['input']['Email'], 'piId' => $m['id']];
    }

    /** @param array<string,mixed> $m @return array<string,mixed> */
    private function bc(array $m, ?string $referralCode = null): array
    {
        $body = ['PaymentMethod' => 'CASH'] + ($referralCode === null ? [] : ['ReferralCode' => $referralCode]);
        $r = $this->createBc($m['token'], $body);
        $this->assertSame(201, $r['status'], json_encode($r['json']) . $this->serverLog());
        $uuid = $r['json']['data']['Uuid'];
        return $m + ['bcUuid' => $uuid, 'code' => $r['json']['data']['ReferralCode'],
            'bcId' => (int) $this->scalar('SELECT Id FROM board_contribution WHERE Uuid = ?', [$uuid])];
    }

    /**
     * Complete binary network of $n BCs (heap order): BC 1 is organic, BC i joins with the code of BC ⌊i/2⌋.
     * @return list<array<string,mixed>>
     */
    private function network(int $n, ?array $members = null): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $m = $members === null ? $this->member() : $members[$i - 1];
            $out[$i] = $this->bc($m, $i === 1 ? null : $out[intdiv($i, 2)]['code']);
        }
        if ($this->app->queue instanceof \Adashe\Infrastructure\Queue\SyncQueue) {
            $this->assertSame([], $this->errorLog, 'No server or job errors while building the network.' . $this->serverLog());
        }
        return array_values($out);
    }

    /**
     * $n KYC-verified members with a live session, inserted in ONE transaction (registration itself is
     * covered by Phase 2 tests). Same rows and token shape as POST /auth/register produces.
     * @return list<array{token:string,uuid:string,id:int,email:string,piId:int}>
     */
    private function fixtureMembers(int $n): array
    {
        $jwt = new \Adashe\Infrastructure\Security\JwtService(
            'test-only-secret-0123456789abcdef0123456789abcdef', 'http://localhost:8080', 'digital-adashe-api', 900, $this->clock);
        $hash = (new \Adashe\Infrastructure\Security\PasswordHasher(8192, 1, 1))->hash('SecurePass1!');
        $pi = self::$pdo->prepare("INSERT INTO personal_identity (Uuid, FullName, Phone, Email, GovIdType, GovIdNumber, PasswordHash, KycStatus)
            VALUES (?, ?, ?, ?, 'NIN', ?, ?, 'VERIFIED')");
        $ses = self::$pdo->prepare('INSERT INTO auth_session (Uuid, PersonalIdentityId, CreatedAt) VALUES (?, ?, NOW(3))');
        $out = [];
        self::$pdo->beginTransaction();
        try {
            for ($i = 0; $i < $n; $i++) {
                $uuid = \Adashe\Infrastructure\Security\Random::uuid();
                $sid = \Adashe\Infrastructure\Security\Random::uuid();
                $email = 'net' . bin2hex(random_bytes(6)) . '@example.com';
                $pi->execute([$uuid, 'Network Member ' . ($i + 1), self::uniquePhone(), $email, (string) random_int(10000000000, 99999999999), $hash]);
                $id = (int) self::$pdo->lastInsertId();
                $ses->execute([$sid, $id]);
                $out[] = ['token' => $jwt->issueAccessToken($uuid, $sid, 'MEMBER'), 'uuid' => $uuid, 'id' => $id, 'email' => $email, 'piId' => $id];
            }
            self::$pdo->commit();
        } catch (\Throwable $e) {
            self::$pdo->rollBack();
            throw $e;
        }
        return $out;
    }

    private function adminToken(string $role): string
    {
        $email = strtolower($role) . '.' . bin2hex(random_bytes(4)) . '@adashe.test';
        $hasher = new \Adashe\Infrastructure\Security\PasswordHasher(8192, 1, 1);
        self::$pdo->prepare('INSERT INTO admin_user (Uuid, FullName, Email, PasswordHash, Role, IsActive) VALUES (?, ?, ?, ?, ?, 1)')
            ->execute([\Adashe\Infrastructure\Security\Random::uuid(), "Test $role", $email, $hasher->hash('Admin-Pass-123!'), $role]);
        $r = $this->call('POST', '/api/v1/admin/auth/login', ['Email' => $email, 'Password' => 'Admin-Pass-123!'], [], '198.51.100.' . random_int(1, 250));
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        return $r['json']['data']['AccessToken'];
    }

    private function assertGraduatedMail(string $to, string $boardName, ?string $amount): void
    {
        $mails = array_values(array_filter($this->mails, fn($m) => $m['to'] === $to && $m['subject'] === 'You have advanced to ' . $boardName));
        $this->assertCount(1, $mails, "board.graduated ($boardName) to $to");
        if ($amount === null) {
            $this->assertStringNotContainsString('Payout:', $mails[0]['html']);
        } else {
            $this->assertStringContainsString($amount, $mails[0]['html']);
        }
    }

    private function assertMailTo(string $to, string $templateKey, string $needle): void
    {
        $this->assertSame(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM notification n JOIN personal_identity p ON p.Id = n.PersonalIdentityId
              WHERE p.Email = ? AND n.TemplateKey = ? AND n.Status = 'SENT'", [$to, $templateKey]), "$templateKey row for $to");
        $hit = array_filter($this->mails, fn($m) => $m['to'] === $to && str_contains($m['html'], $needle));
        $this->assertNotEmpty($hit, "$templateKey email to $to containing $needle");
    }

    /** Average time of one small autocommit write here — the cost that dominates the engine on slow disks. */
    private function msPerCommit(): float
    {
        // A real (not TEMPORARY) table: temporary tables skip the redo log / binlog flush we want to measure.
        self::$pdo->exec('CREATE TABLE IF NOT EXISTS zz_commit_probe (Id INT PRIMARY KEY AUTO_INCREMENT, V INT) ENGINE=InnoDB');
        $t = microtime(true);
        for ($i = 0; $i < 20; $i++) {
            self::$pdo->exec('INSERT INTO zz_commit_probe (V) VALUES (1)');
        }
        $ms = (microtime(true) - $t) / 20 * 1000;
        self::$pdo->exec('DROP TABLE zz_commit_probe');
        return $ms;
    }

    private static function unlimited(): RateLimiterInterface
    {
        return new class implements RateLimiterInterface {
            public function hit(string $key, int $limit, int $windowSeconds): RateLimitResult
            {
                return new RateLimitResult(true, 1, 0);
            }
        };
    }
}
