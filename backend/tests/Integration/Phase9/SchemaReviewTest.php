<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Phase9;

use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;
use Adashe\Tests\Support\Phase9Evidence;

/**
 * Phase 9 deliverable 6 — index / migration review, as executable checks against the migrated schema
 * (the written review is backend/PHASE9_NOTES.md §4):
 *  - every foreign key column leads an index;  - hot member/admin queries use an index (EXPLAIN);
 *  - money is DECIMAL everywhere (never FLOAT/DOUBLE);  - snake_case tables, PascalCase columns;
 *  - every migration file is recorded as applied;  - the 0033 money guards reject a duplicate payout / credit.
 */
final class SchemaReviewTest extends ApiTestCase
{
    use AdminFixtures;

    private const SUITE = 'schema-review';

    public static function tearDownAfterClass(): void
    {
        Phase9Evidence::flush(self::SUITE);
        parent::tearDownAfterClass();
    }

    public function testEveryForeignKeyColumnLeadsAnIndex(): void
    {
        $rows = self::$pdo->query(
            "SELECT k.TABLE_NAME t, k.COLUMN_NAME c, k.REFERENCED_TABLE_NAME r,
                    (SELECT COUNT(*) FROM information_schema.STATISTICS s WHERE s.TABLE_SCHEMA = k.TABLE_SCHEMA AND s.TABLE_NAME = k.TABLE_NAME
                        AND s.COLUMN_NAME = k.COLUMN_NAME AND s.SEQ_IN_INDEX = 1) idx
               FROM information_schema.KEY_COLUMN_USAGE k
              WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY 1, 2")->fetchAll();
        $this->assertGreaterThanOrEqual(40, count($rows));
        foreach ($rows as $r) {
            $this->assertGreaterThan(0, (int) $r['idx'], "{$r['t']}.{$r['c']} → {$r['r']} has no leading index");
        }
        Phase9Evidence::record(self::SUITE, 'Foreign keys indexed', ['foreign keys' => count($rows), 'without a leading index' => 0]);
    }

    public function testMoneyIsDecimalAndNamingFollowsTheSchemaPrd(): void
    {
        $float = self::$pdo->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN ('float', 'double', 'real')")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame([], $float, 'no FLOAT/DOUBLE columns');
        $money = self::$pdo->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME, ' ', COLUMN_TYPE) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND (COLUMN_NAME REGEXP '(Amount|Balance|Fee|Payout|Contributed|Received|Value)$'
              AND COLUMN_NAME NOT REGEXP '(Id|At|Count|Payouts)$') AND TABLE_NAME NOT LIKE 'v\\_%'
              AND COLUMN_NAME NOT IN ('SettingValue', 'OldValues', 'NewValues')")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertNotEmpty($money);
        foreach ($money as $col) {
            $this->assertStringContainsString('decimal(15,2)', $col, "$col must be DECIMAL(15,2)");
        }
        $tables = self::$pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($tables as $t) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $t, "table $t is snake_case");
        }
        $cols = self::$pdo->query("SELECT CONCAT(c.TABLE_NAME, '.', c.COLUMN_NAME) FROM information_schema.COLUMNS c
            JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'
            WHERE c.TABLE_SCHEMA = DATABASE()")->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($cols as $c) {
            $this->assertMatchesRegularExpression('/\.[A-Z][A-Za-z0-9]*$/', $c, "column $c is PascalCase");
        }
        Phase9Evidence::record(self::SUITE, 'Money types and naming', ['FLOAT/DOUBLE columns' => 0, 'money columns, all DECIMAL(15,2)' => count($money),
            'tables snake_case' => count($tables), 'columns PascalCase' => count($cols)]);
    }

    public function testEveryMigrationFileIsApplied(): void
    {
        $files = array_map('basename', glob(dirname(__DIR__, 3) . '/database/migrations/*.sql') ?: []);
        sort($files);
        $applied = self::$pdo->query('SELECT Migration FROM schema_migration ORDER BY Migration')->fetchAll(\PDO::FETCH_COLUMN);
        $applied = array_map(fn($m) => str_ends_with($m, '.sql') ? $m : "$m.sql", $applied);
        $this->assertSame($files, $applied);
        $this->assertSame('0036_commission_posting_and_reinsertion_placement.sql', end($files));
        Phase9Evidence::record(self::SUITE, 'Migrations', ['files' => count($files), 'applied' => count($applied), 'latest' => end($files)]);
    }

    public function testHotQueriesUseAnIndex(): void
    {
        $queries = [
            'member BC list' => "SELECT * FROM board_contribution WHERE PersonalIdentityId = 1 ORDER BY CreatedAt DESC",
            'member payouts' => "SELECT * FROM payout_ledger WHERE PersonalIdentityId = 1",
            'member wallet transactions' => "SELECT * FROM wallet_transaction WHERE PersonalIdentityId = 1 ORDER BY Id DESC",
            'member unread notifications' => "SELECT COUNT(*) FROM notification WHERE PersonalIdentityId = 1 AND IsRead = 0",
            'BC by referral code' => "SELECT Id FROM board_contribution WHERE ReferralCode = 'ABCDEFGHJK'",
            'BC by UUID' => "SELECT Id FROM board_contribution WHERE Uuid = '00000000-0000-4000-8000-000000000000'",
            'payout batch-run' => "SELECT Id FROM payout_ledger WHERE Status = 'CALCULATED' AND Level = 'L3'",
            'admin KYC queue' => "SELECT Id FROM personal_identity WHERE KycStatus = 'PENDING'",
            'audit log by entity' => "SELECT * FROM audit_log WHERE EntityType = 'board_contribution' AND EntityId = 1",
            'audit log by action + date' => "SELECT * FROM audit_log WHERE Action = 'FORCE_ADVANCED' AND CreatedAt >= '2026-01-01'",
            'refresh token lookup' => "SELECT Id FROM refresh_token WHERE TokenHash = REPEAT('a', 64)",
            'login by phone' => "SELECT Id FROM personal_identity WHERE Phone = '+2348000000000'",
            'downline / tree walk' => "SELECT Id FROM board_contribution WHERE UplineBcId = 1",
            'reinsertion by old BC' => "SELECT * FROM reinsertion_log WHERE OldBcId = 1",
        ];
        $plan = [];
        foreach ($queries as $label => $sql) {
            $e = self::$pdo->query("EXPLAIN $sql")->fetch();
            // on a (nearly) empty table a unique lookup is resolved at plan time: "no matching row in const table"
            $constLookup = str_contains((string) ($e['Extra'] ?? ''), 'const table');
            $this->assertTrue($constLookup || ($e['type'] !== 'ALL' && !empty($e['key'])), "$label: no index used ($sql): " . json_encode($e));
            $plan[$label] = $constLookup ? 'unique key (const lookup)' : "{$e['key']} ({$e['type']})";
        }
        Phase9Evidence::record(self::SUITE, 'Hot queries (EXPLAIN)', $plan);
    }

    public function testMoneyGuardsRejectADuplicatePayoutAndADoubleCredit(): void
    {
        $a = $this->memberWithBc();
        for ($i = 0; $i < 3; $i++) {
            $this->memberWithBc($a['code']);
        }
        $p = $this->row("SELECT * FROM payout_ledger WHERE BoardContributionId = ? AND Level = 'L2'", [$a['bcId']]);
        $this->assertNotEmpty($p);
        $dupPayout = false;
        try {
            self::$pdo->prepare("INSERT INTO payout_ledger (Uuid, BoardContributionId, PersonalIdentityId, Level, BoardName, GrossAmount, ReinsertionFee, NetAmount, IsReferralBonus, Status)
                VALUES (UUID(), ?, ?, 'L2', ?, 1250.00, 0.00, 1250.00, 1, 'CALCULATED')")->execute([$a['bcId'], $a['piId'], $p['BoardName']]);
        } catch (\PDOException $e) {
            $dupPayout = str_contains($e->getMessage(), 'uq_pl_bc_level');
        }
        $this->assertTrue($dupPayout, 'second L2 payout for the same BC refused by uq_pl_bc_level');

        $sa = $this->adminToken('SUPER_ADMIN');
        $this->call('POST', '/api/v1/admin/payouts/batch-run', ['Levels' => ['L2']], self::bearer($sa));
        $this->assertSame(200, $this->call('POST', "/api/v1/admin/payouts/{$p['Uuid']}/mark-paid", ['PaymentReference' => 'GUARD-1'], self::bearer($sa))['status']);
        $dupCredit = false;
        try {
            self::$pdo->prepare("INSERT INTO wallet_transaction (Uuid, PersonalIdentityId, Type, Amount, BalanceAfter, RelatedPayoutId, Description)
                VALUES (UUID(), ?, 'PAYOUT_CREDIT', 1250.00, 2500.00, ?, 'double credit attempt')")->execute([$a['piId'], $p['Id']]);
        } catch (\PDOException $e) {
            $dupCredit = str_contains($e->getMessage(), 'uq_wt_payout');
        }
        $this->assertTrue($dupCredit, 'second credit of the same payout refused by uq_wt_payout');
        $this->assertSame('1250.00', (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id = ?', [$a['piId']]));
        Phase9Evidence::record(self::SUITE, 'Money guards (migration 0033)', ['duplicate payout (BC, level)' => 'refused: uq_pl_bc_level',
            'second credit of a payout' => 'refused: uq_wt_payout', 'wallet' => '1250.00 (credited once)']);
    }
}
