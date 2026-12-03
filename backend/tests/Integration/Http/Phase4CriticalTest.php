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
        // NFR-PERF-002 measures the engine: exactly what the 511 queued BoardProgressionJobs do, in queue order.
        $t1 = microtime(true);
        foreach (array_slice($net, 1) as $joined) {
            $this->app->progression->onPlaced($joined['bcId']);
        }
        $seconds = microtime(true) - $t1;
        // Then the real queue: the 511 BoardProgressionJobs (now no-ops — the engine is idempotent) and every
        // notification job (bc.created, board.graduated, reinsertion.completed) are sent.
        $this->app->runDeferredJobs();
        $this->assertSame([], $this->errorLog, 'No server or job errors.' . $this->serverLog());
        $root = $net[0];
        $ids = array_column($net, 'bcId');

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
