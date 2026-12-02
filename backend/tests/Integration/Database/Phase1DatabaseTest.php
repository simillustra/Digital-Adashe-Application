<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Database;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Phase 1 — database integration tests.
 *
 * Runs against a DEDICATED test database that has been migrated + seeded:
 *
 *   DB_DATABASE=digital_adashe_test php bin/db.php fresh --force   (as migration user)
 *   DB_TEST_DATABASE=digital_adashe_test DB_TEST_USERNAME=... DB_TEST_PASSWORD=... composer test
 *
 * Guard: the database name must end in "_test" so this suite can never write
 * into a real database. These tests exercise the Phase 1 stored routines
 * (procedures/functions/views/constraints) directly at the SQL level; they do
 * NOT implement or replace the Phase 4 application engine.
 *
 * Written to run on PHPUnit 9.6 and 11 (no attributes / data providers).
 */
final class Phase1DatabaseTest extends TestCase
{
    private static ?PDO $pdo = null;

    public static function setUpBeforeClass(): void
    {
        $db = getenv('DB_TEST_DATABASE') ?: '';
        if ($db === '') {
            self::fail('DB_TEST_DATABASE is not set. Phase 1 DB tests require a migrated + seeded *_test database '
                . '(see backend/database/README.md).');
        }
        if (!str_ends_with($db, '_test')) {
            self::fail("Refusing to run: DB_TEST_DATABASE ($db) must end in _test.");
        }
        self::$pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                getenv('DB_TEST_HOST') ?: '127.0.0.1', getenv('DB_TEST_PORT') ?: '3306', $db),
            getenv('DB_TEST_USERNAME') ?: 'root',
            getenv('DB_TEST_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    // ------------------------------------------------------------------ helpers

    private function db(): PDO
    {
        return self::$pdo;
    }

    private function scalar(string $sql, array $params = []): mixed
    {
        $st = $this->db()->prepare($sql);
        $st->execute($params);
        return $st->fetchColumn();
    }

    private function row(string $sql, array $params = []): array
    {
        $st = $this->db()->prepare($sql);
        $st->execute($params);
        return $st->fetch() ?: [];
    }

    /** Create an identity via sp_CreatePersonalIdentity; optionally mark KYC VERIFIED. */
    private function newIdentity(bool $verified = true): int
    {
        $n = bin2hex(random_bytes(5));
        $st = $this->db()->prepare('CALL sp_CreatePersonalIdentity(?, ?, ?, ?, ?, ?, @id, @uuid)');
        $st->execute(["Test Member $n", '080' . random_int(10000000, 99999999), null, 'NIN', "NIN$n",
            '$argon2id$v=19$m=65536,t=4,p=1$dGVzdA$dGVzdA']);
        $st->closeCursor();
        $id = (int) $this->scalar('SELECT @id');
        if ($verified) {
            $this->db()->prepare("UPDATE personal_identity SET KycStatus='VERIFIED', KycVerifiedAt=NOW(3) WHERE Id=?")
                ->execute([$id]);
        }
        return $id;
    }

    private function newBc(int $piId, ?int $referredBy = null): int
    {
        $st = $this->db()->prepare('CALL sp_CreateBoardContribution(?, ?, ?, ?, @bc, @bcuuid, @ref)');
        $st->execute([$piId, $referredBy, 'BANK_TRANSFER', 'TEST-' . bin2hex(random_bytes(4))]);
        $st->closeCursor();
        return (int) $this->scalar('SELECT @bc');
    }

    private function advance(int $bcId, string $level): void
    {
        $st = $this->db()->prepare('CALL sp_AdvanceBoardLevel(?, ?)');
        $st->execute([$bcId, $level]);
        $st->closeCursor();
    }

    private function advanceTo(int $bcId, int $targetLevel): void
    {
        $current = (int) substr((string) $this->scalar('SELECT CurrentLevel FROM board_contribution WHERE Id=?', [$bcId]), 1);
        for ($l = $current + 1; $l <= $targetLevel; $l++) {
            $this->advance($bcId, "L$l");
        }
    }

    private function assertSqlError(callable $fn, string $sqlState, ?string $messageFragment = null): void
    {
        try {
            $fn();
            $this->fail("Expected SQLSTATE $sqlState, but the statement succeeded.");
        } catch (PDOException $e) {
            $this->assertSame($sqlState, $e->getCode(), $e->getMessage());
            if ($messageFragment !== null) {
                $this->assertStringContainsString($messageFragment, $e->getMessage());
            }
        }
    }

    // ------------------------------------------------- payout function (gate)

    public function testPayoutFunctionL9IsExactly375000(): void
    {
        $this->assertSame('375000.00', (string) $this->scalar("SELECT fn_GetPayoutAmount('L9')"));
    }

    public function testPayoutFunctionL2IsExactly1250(): void
    {
        $this->assertSame('1250.00', (string) $this->scalar("SELECT fn_GetPayoutAmount('L2')"));
    }

    public function testPayoutFunctionAllLevelsMatchPrd(): void
    {
        $expected = ['L1' => '0.00', 'L2' => '1250.00', 'L3' => '7500.00', 'L4' => '5000.00', 'L5' => '15000.00',
            'L6' => '12500.00', 'L7' => '62500.00', 'L8' => '62500.00', 'L9' => '375000.00', 'L10' => '0.00'];
        foreach ($expected as $level => $amount) {
            $this->assertSame($amount, (string) $this->scalar('SELECT fn_GetPayoutAmount(?)', [$level]), $level);
        }
    }

    public function testBoardNamesAndMinPartnersMatchPrd(): void
    {
        $names = ['Bronze-3', 'Bronze-2', 'Bronze-1', 'Silver-2', 'Silver-1', 'Gold-2', 'Gold-1', 'Platinum-2', 'Platinum-1'];
        $partners = [1, 4, 8, 16, 32, 64, 128, 256, 512];
        foreach ($names as $i => $name) {
            $level = 'L' . ($i + 1);
            $this->assertSame($name, $this->scalar('SELECT fn_GetBoardName(?)', [$level]));
            $this->assertSame($partners[$i], (int) $this->scalar('SELECT fn_GetMinPartnersForLevel(?)', [$level]));
        }
    }

    public function testSystemSettingSeedMatchesPrd(): void
    {
        $rows = $this->db()->query('SELECT SettingKey, SettingValue FROM system_setting')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame('5000.00', $rows['CONTRIBUTION_AMOUNT']);
        $this->assertSame('5000.00', $rows['REINSERTION_FEE']);
        $this->assertSame('1250.00', $rows['REFERRAL_BONUS_L2']);
        $this->assertSame('7500.00', $rows['PAYOUT_L3']);
        $this->assertSame('5000.00', $rows['PAYOUT_L4']);
        $this->assertSame('15000.00', $rows['PAYOUT_L5']);
        $this->assertSame('12500.00', $rows['PAYOUT_L6']);
        $this->assertSame('62500.00', $rows['PAYOUT_L7']);
        $this->assertSame('62500.00', $rows['PAYOUT_L8']);
        $this->assertSame('375000.00', $rows['PAYOUT_L9_GROSS']);
    }

    // ------------------------------------------------------------ structure

    public function testAllPrdTablesAndViewsExistAndViewsAreQueryable(): void
    {
        $tables = ['personal_identity', 'board_contribution', 'board_matrix', 'payout_ledger', 'referral_event',
            'reinsertion_log', 'wallet_transaction', 'contribution_payment', 'admin_user', 'risk_fund_ledger',
            'risk_claim', 'benefit_item', 'benefit_claim', 'security_incident', 'audit_log', 'notification',
            'system_setting'];
        foreach ($tables as $t) {
            $this->assertSame('BASE TABLE', $this->scalar(
                'SELECT TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]), $t);
        }
        $views = ['v_member_dashboard', 'v_board_contribution_status', 'v_network_summary', 'v_payout_summary',
            'v_referral_eligibility', 'v_risk_fund_balance', 'v_admin_dashboard_kpis'];
        foreach ($views as $v) {
            $this->db()->query("SELECT * FROM $v LIMIT 1")->fetchAll();   // throws if the view is broken
            $this->addToAssertionCount(1);
        }
    }

    // ------------------------------------------------- identity & BC creation

    public function testDuplicatePhoneIsRejected(): void
    {
        $id = $this->newIdentity(false);
        $phone = $this->scalar('SELECT Phone FROM personal_identity WHERE Id=?', [$id]);
        $this->assertSqlError(function () use ($phone) {
            $this->db()->prepare('CALL sp_CreatePersonalIdentity(?,?,?,?,?,?,@a,@b)')
                ->execute(['Dup', $phone, null, 'NIN', 'NINDUP' . bin2hex(random_bytes(4)), 'x']);
        }, '23000');
    }

    public function testNewIdentityDefaultsToKycPendingAndIsAudited(): void
    {
        $id = $this->newIdentity(false);
        $this->assertSame('PENDING', $this->scalar('SELECT KycStatus FROM personal_identity WHERE Id=?', [$id]));
        $this->assertSame(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM audit_log WHERE Action='IDENTITY_CREATED' AND EntityId=?", [$id]));
    }

    public function testUnverifiedIdentityCannotCreateBoardContribution(): void
    {
        $pi = $this->newIdentity(false);
        $this->assertSqlError(fn() => $this->newBc($pi), '45000', 'KYC not verified');
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE PersonalIdentityId=?', [$pi]));
    }

    public function testCreateBoardContributionDefaultsPaymentAndTotals(): void
    {
        $pi = $this->newIdentity();
        $bc = $this->newBc($pi);
        $row = $this->row('SELECT * FROM board_contribution WHERE Id=?', [$bc]);
        $this->assertSame('L1', $row['CurrentLevel']);
        $this->assertSame('Bronze-3', $row['BoardName']);
        $this->assertSame('5000.00', $row['ContributionAmount']);
        $this->assertSame('ACTIVE', $row['Status']);
        $this->assertSame(1, (int) $row['CycleNumber']);
        $this->assertSame('0', (string) $row['HasReferred']);
        $this->assertSame('5000.00', $this->scalar(
            "SELECT Amount FROM contribution_payment WHERE BoardContributionId=? AND Status='CONFIRMED'", [$bc]));
        $this->assertSame('5000.00', $this->scalar('SELECT TotalContributed FROM personal_identity WHERE Id=?', [$pi]));
        $this->assertSame(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM audit_log WHERE Action='BC_CREATED' AND EntityId=?", [$bc]));
    }

    public function testReferralSetsHasReferredOnReferrerAndRecordsEvent(): void
    {
        $referrerBc = $this->newBc($this->newIdentity());
        $referredBc = $this->newBc($this->newIdentity(), $referrerBc);

        $this->assertSame('1', (string) $this->scalar('SELECT HasReferred FROM board_contribution WHERE Id=?', [$referrerBc]));
        $ev = $this->row('SELECT * FROM referral_event WHERE ReferrerBcId=? AND ReferredBcId=?', [$referrerBc, $referredBc]);
        $this->assertSame('1250.00', $ev['BonusAmount']);
    }

    // ------------------------------------------------------- level advance

    public function testL2WithoutReferralCreatesNoPayout(): void
    {
        $bc = $this->newBc($this->newIdentity());
        $this->advance($bc, 'L2');
        $this->assertSame('Bronze-2', $this->scalar('SELECT BoardName FROM board_contribution WHERE Id=?', [$bc]));
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM payout_ledger WHERE BoardContributionId=?', [$bc]));
    }

    public function testL2WithReferralPays1250AsReferralBonus(): void
    {
        $bc = $this->newBc($this->newIdentity());
        $this->newBc($this->newIdentity(), $bc);     // bc now HasReferred = 1
        $this->advance($bc, 'L2');
        $pl = $this->row("SELECT * FROM payout_ledger WHERE BoardContributionId=? AND Level='L2'", [$bc]);
        $this->assertSame('1250.00', $pl['GrossAmount']);
        $this->assertSame('0.00', $pl['ReinsertionFee']);
        $this->assertSame('1250.00', $pl['NetAmount']);
        $this->assertSame('1', (string) $pl['IsReferralBonus']);
        $this->assertSame('CALCULATED', $pl['Status']);
        $this->assertSame('1', (string) $this->scalar('SELECT ReferralBonusPaid FROM board_contribution WHERE Id=?', [$bc]));
    }

    public function testL3PaysExactly7500(): void
    {
        $bc = $this->newBc($this->newIdentity());
        $this->advanceTo($bc, 3);
        $this->assertSame('7500.00', $this->scalar(
            "SELECT NetAmount FROM payout_ledger WHERE BoardContributionId=? AND Level='L3'", [$bc]));
    }

    public function testAdvanceRejectsSkippingALevel(): void
    {
        $bc = $this->newBc($this->newIdentity());
        $this->assertSqlError(fn() => $this->advance($bc, 'L3'), '45000', 'exactly one level');
        $this->assertSame('L1', $this->scalar('SELECT CurrentLevel FROM board_contribution WHERE Id=?', [$bc]));
    }

    public function testL9LedgerIsGross375000Fee5000Net370000(): void
    {
        $bc = $this->newBc($this->newIdentity());
        $this->advanceTo($bc, 9);
        $pl = $this->row("SELECT * FROM payout_ledger WHERE BoardContributionId=? AND Level='L9'", [$bc]);
        $this->assertSame('375000.00', $pl['GrossAmount']);
        $this->assertSame('5000.00', $pl['ReinsertionFee']);
        $this->assertSame('370000.00', $pl['NetAmount']);
        $this->assertSame('Platinum-1', $pl['BoardName']);
    }

    // ------------------------------------------------------------ reinsertion

    public function testReinsertionCreditsNet370000AndCreatesNewCycle(): void
    {
        $pi = $this->newIdentity();
        $old = $this->newBc($pi);
        $this->newBc($this->newIdentity(), $old);                 // old BC HasReferred = 1
        $this->advanceTo($old, 9);
        $walletBefore = (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id=?', [$pi]);

        $st = $this->db()->prepare('CALL sp_ProcessReinsertion(?, @newbc)');
        $st->execute([$old]);
        $st->closeCursor();
        $new = (int) $this->scalar('SELECT @newbc');

        $walletAfter = (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id=?', [$pi]);
        $this->assertSame('370000.00', (string) $this->scalar('SELECT CAST(? AS DECIMAL(15,2)) - CAST(? AS DECIMAL(15,2))', [$walletAfter, $walletBefore]));

        $this->assertSame('REINSERTED', $this->scalar('SELECT Status FROM board_contribution WHERE Id=?', [$old]));
        $nb = $this->row('SELECT * FROM board_contribution WHERE Id=?', [$new]);
        $this->assertSame('L1', $nb['CurrentLevel']);
        $this->assertSame('Bronze-3', $nb['BoardName']);
        $this->assertSame(2, (int) $nb['CycleNumber']);
        $this->assertSame('1', (string) $nb['HasReferred']);       // preserved
        $this->assertSame($old, (int) $nb['ReinsertedFromBcId']);
        $this->assertSame('ACTIVE', $nb['Status']);

        $rl = $this->row('SELECT * FROM reinsertion_log WHERE OldBcId=?', [$old]);
        $this->assertSame('375000.00', $rl['GrossPayout']);
        $this->assertSame('5000.00', $rl['FeeAmount']);
        $this->assertSame('370000.00', $rl['NetPayout']);
        $this->assertSame($new, (int) $rl['NewBcId']);

        $this->assertSame('REINSERTION_CREDIT', $this->scalar(
            'SELECT PaymentMethod FROM contribution_payment WHERE BoardContributionId=?', [$new]));
        $this->assertSame('370000.00', $this->scalar(
            "SELECT Amount FROM wallet_transaction WHERE PersonalIdentityId=? AND RelatedBcId=? AND Type='PAYOUT_CREDIT'",
            [$pi, $old]));
        $this->assertSame(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM audit_log WHERE Action='REINSERTION_COMPLETED' AND EntityId=?", [$old]));
        $this->assertSame('COMPLETED_AND_REINSERTED', $this->scalar(
            'SELECT ReinsertionStatus FROM v_board_contribution_status WHERE BoardContributionId=?', [$old]));
    }

    public function testReinsertionReplayIsRejected(): void
    {
        $pi = $this->newIdentity();
        $old = $this->newBc($pi);
        $this->advanceTo($old, 9);
        $this->db()->prepare('CALL sp_ProcessReinsertion(?, @n)')->execute([$old]);
        $wallet = (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id=?', [$pi]);

        $this->assertSqlError(fn() => $this->db()->prepare('CALL sp_ProcessReinsertion(?, @n)')->execute([$old]),
            '45000', 'already reinserted');
        $this->assertSame($wallet, (string) $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id=?', [$pi]));
    }

    public function testReinsertionRequiresL9(): void
    {
        $bc = $this->newBc($this->newIdentity());
        $this->advanceTo($bc, 8);
        $this->assertSqlError(fn() => $this->db()->prepare('CALL sp_ProcessReinsertion(?, @n)')->execute([$bc]),
            '45000', 'L9');
    }

    // ------------------------------------------------------------ mark paid

    public function testRecordPayoutPaidRejectsNonReadyAndCreditsReadyOnce(): void
    {
        $pi = $this->newIdentity();
        $bc = $this->newBc($pi);
        $this->advanceTo($bc, 3);
        $plId = (int) $this->scalar("SELECT Id FROM payout_ledger WHERE BoardContributionId=? AND Level='L3'", [$bc]);

        // CALCULATED -> rejected
        $this->assertSqlError(fn() => $this->db()->prepare('CALL sp_RecordPayoutPaid(?, ?)')->execute([$plId, 'REF1']),
            '45000', 'READY');

        $this->db()->prepare("UPDATE payout_ledger SET Status='READY' WHERE Id=?")->execute([$plId]);
        $this->db()->prepare('CALL sp_RecordPayoutPaid(?, ?)')->execute([$plId, 'BANKREF-001']);

        $this->assertSame('PAID', $this->scalar('SELECT Status FROM payout_ledger WHERE Id=?', [$plId]));
        $this->assertSame('7500.00', $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id=?', [$pi]));
        $this->assertSame(1, (int) $this->scalar(
            "SELECT COUNT(*) FROM audit_log WHERE Action='PAYOUT_PAID' AND EntityId=?", [$plId]));

        // replay -> rejected, no double credit
        $this->assertSqlError(fn() => $this->db()->prepare('CALL sp_RecordPayoutPaid(?, ?)')->execute([$plId, 'BANKREF-001']),
            '45000', 'READY');
        $this->assertSame('7500.00', $this->scalar('SELECT WalletBalance FROM personal_identity WHERE Id=?', [$pi]));
    }

    // ------------------------------------------------------------ placement

    public function testPlaceInMatrixFillsLeftThenRightThenSignalsSpillOver(): void
    {
        $upline = $this->newBc($this->newIdentity());
        $a = $this->newBc($this->newIdentity());
        $b = $this->newBc($this->newIdentity());
        $c = $this->newBc($this->newIdentity());

        $this->db()->prepare('CALL sp_PlaceInMatrix(?, ?)')->execute([$a, $upline]);
        $this->db()->prepare('CALL sp_PlaceInMatrix(?, ?)')->execute([$b, $upline]);
        $row = $this->row('SELECT LeftChildBcId, RightChildBcId FROM board_contribution WHERE Id=?', [$upline]);
        $this->assertSame($a, (int) $row['LeftChildBcId']);
        $this->assertSame($b, (int) $row['RightChildBcId']);
        $this->assertSame($upline, (int) $this->scalar('SELECT UplineBcId FROM board_contribution WHERE Id=?', [$b]));
        $this->assertSame(2, (int) $this->scalar('SELECT fn_CountDownlines(?)', [$upline]));

        $this->assertSqlError(fn() => $this->db()->prepare('CALL sp_PlaceInMatrix(?, ?)')->execute([$c, $upline]),
            '45000', 'spill-over');
    }

    // ------------------------------------------------------------ risk fund

    public function testAllocateSurplusAccumulatesRiskFundBalance(): void
    {
        $before = (string) $this->scalar('SELECT CurrentBalance FROM v_risk_fund_balance');
        $this->db()->prepare('CALL sp_AllocateSurplusToRiskFund(?, ?)')->execute(['1000.00', 'test allocation 1']);
        $this->db()->prepare('CALL sp_AllocateSurplusToRiskFund(?, ?)')->execute(['250.50', 'test allocation 2']);
        $after = (string) $this->scalar('SELECT CurrentBalance FROM v_risk_fund_balance');
        $this->assertSame('1250.50', (string) $this->scalar('SELECT CAST(? AS DECIMAL(15,2)) - CAST(? AS DECIMAL(15,2))', [$after, $before]));
        $this->assertSame($after, (string) $this->scalar('SELECT RiskFundBalance FROM v_admin_dashboard_kpis'));

        $this->assertSqlError(fn() => $this->db()->prepare('CALL sp_AllocateSurplusToRiskFund(?, ?)')->execute(['0', 'x']),
            '45000');
    }

    // ------------------------------------------------- integrity constraints

    public function testAuditLogIsAppendOnly(): void
    {
        $id = (int) $this->scalar('SELECT MAX(Id) FROM audit_log');
        $this->assertGreaterThan(0, $id);
        $this->assertSqlError(fn() => $this->db()->exec("UPDATE audit_log SET Action='TAMPERED' WHERE Id=$id"),
            '45000', 'append-only');
        $this->assertSqlError(fn() => $this->db()->exec("DELETE FROM audit_log WHERE Id=$id"),
            '45000', 'append-only');
    }

    public function testContributionAmountOtherThan5000IsRejected(): void
    {
        $bc = $this->newBc($this->newIdentity());
        $this->assertSqlError(fn() => $this->db()->exec(
            "UPDATE board_contribution SET ContributionAmount = 4999.99 WHERE Id = $bc"), 'HY000', 'ck_bc_contribution_amount');
    }

    public function testReinsertionFeeOnlyAllowedAtL9AndNetMustEqualGrossMinusFee(): void
    {
        $pi = $this->newIdentity();
        $bc = $this->newBc($pi);
        $insert = fn(string $level, string $gross, string $fee, string $net) => $this->db()->prepare(
            "INSERT INTO payout_ledger (Uuid, BoardContributionId, PersonalIdentityId, Level, BoardName,
                 GrossAmount, ReinsertionFee, NetAmount) VALUES (UUID(), ?, ?, ?, fn_GetBoardName(?), ?, ?, ?)"
        )->execute([$bc, $pi, $level, $level, $gross, $fee, $net]);

        $this->assertSqlError(fn() => $insert('L3', '7500.00', '5000.00', '2500.00'), 'HY000', 'ck_pl_fee_l9');
        $this->assertSqlError(fn() => $insert('L9', '375000.00', '5000.00', '375000.00'), 'HY000', 'ck_pl_amounts');
    }
}
