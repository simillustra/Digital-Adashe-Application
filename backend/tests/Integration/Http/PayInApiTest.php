<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;
use Adashe\Tests\Support\PayInFixtures;

/**
 * Phase 3B — Pay-In gate (Payments & Vouchers PRD §2–§3, §5, §6, §10, §12; Domain Rules §2–§3, §6.1, §8).
 * Runs the real stack with the PRODUCTION gate (PAYMENT_GATE=PAYMENT_INTENT). Paystack / Flutterwave are replaced by
 * SimulatedPayInTransport; webhooks are signed exactly as the providers sign them.
 *
 * Prompt deliverable 9: quote fees · initiate · simulated webhook once · duplicate webhook no double BC ·
 * unpaid blocked from place. Plus: verify, failure, expiry, amount mismatch, Flutterwave re-verify, deferred BC.
 */
final class PayInApiTest extends ApiTestCase
{
    use AdminFixtures;
    use PayInFixtures;

    private const FEE_KEYS = ['CONTRIBUTION_PROCESSING_FEE_FIXED' => '0.00', 'CONTRIBUTION_PROCESSING_FEE_PERCENT' => '0.00',
        'CONTRIBUTION_FEE_ABSORBED' => 'false', 'PAYMENT_INTENT_TTL_MINUTES' => '30'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetFeeSettings();
        $this->bootPayIn();
    }

    protected function tearDown(): void
    {
        $this->resetFeeSettings();   // the settings table is shared by the whole suite
        parent::tearDown();
    }

    // ================================================================ quote

    public function testQuoteShowsBase5000PlusConfiguredFeesAndAdminChangesApplyToTheNextQuote(): void
    {
        $m = $this->verifiedMember();
        $q = $this->quote($m['token']);
        $this->assertSame(5000.0, $q['BaseAmount']);
        $this->assertSame(0.0, $q['FeeAmount']);
        $this->assertSame(5000.0, $q['TotalAmount']);
        $this->assertSame('NGN', $q['Currency']);
        $this->assertCount(2, $q['FeeBreakdown']);
        $this->assertEqualsCanonicalizing(['paystack', 'flutterwave'], array_column($q['Providers'], 'Provider'));

        // TREASURER / SUPER_ADMIN changes the fee settings → the very next quote uses them (PRD §12).
        $this->setFee('CONTRIBUTION_PROCESSING_FEE_FIXED', '50');
        $this->setFee('CONTRIBUTION_PROCESSING_FEE_PERCENT', '1.5');
        $q = $this->quote($m['token']);
        $this->assertSame(5000.0, $q['BaseAmount']);
        $this->assertSame(125.0, $q['FeeAmount'], '₦50 + 1.5% of 5000 (₦75)');
        $this->assertSame(5125.0, $q['TotalAmount']);
        $byCode = array_column($q['FeeBreakdown'], null, 'Code');
        $this->assertSame(50.0, $byCode['CONTRIBUTION_PROCESSING_FEE_FIXED']['Amount']);
        $this->assertSame(75.0, $byCode['CONTRIBUTION_PROCESSING_FEE_PERCENT']['Amount']);
        $this->assertSame(1.5, $byCode['CONTRIBUTION_PROCESSING_FEE_PERCENT']['Rate']);
        $this->assertSame('MEMBER', $byCode['CONTRIBUTION_PROCESSING_FEE_FIXED']['BorneBy']);

        // Fee absorbed by the cooperative (PRD §3.1 admin flag): member pays 5000, the breakdown stays visible.
        $this->setFee('CONTRIBUTION_FEE_ABSORBED', 'true');
        $q = $this->quote($m['token']);
        $this->assertSame(0.0, $q['FeeAmount']);
        $this->assertSame(5000.0, $q['TotalAmount']);
        $this->assertTrue($q['FeeAbsorbed']);
        $this->assertSame(['COOPERATIVE'], array_values(array_unique(array_column($q['FeeBreakdown'], 'BorneBy'))));

        // malformed fee settings are refused, so a quote can never show a broken amount
        $sa = $this->adminToken('SUPER_ADMIN');
        foreach (['CONTRIBUTION_PROCESSING_FEE_FIXED' => '-5', 'CONTRIBUTION_PROCESSING_FEE_PERCENT' => '150', 'CONTRIBUTION_FEE_ABSORBED' => 'maybe'] as $k => $bad) {
            $this->assertSame(422, $this->call('PATCH', "/api/v1/admin/settings/$k", ['SettingValue' => $bad], self::bearer($sa))['status'], $k);
        }
    }

    // ============================================================= initiate

    public function testInitiateCreatesAPendingIntentWithCheckoutUrlAndNoBoardContribution(): void
    {
        $this->setFee('CONTRIBUTION_PROCESSING_FEE_FIXED', '50');
        $m = $this->verifiedMember();
        $key = self::newKey();
        $r = $this->call('POST', '/api/v1/payments/contribution/initiate', ['Provider' => 'paystack', 'Method' => 'card', 'IdempotencyKey' => $key],
            self::bearer($m['token']));
        $this->assertSame(201, $r['status'], json_encode($r['json']) . $this->serverLog());
        $i = $r['json']['data'];
        $this->assertSame('PENDING', $i['Status']);
        $this->assertSame(['paystack', 'card', 5000.0, 50.0, 5050.0, 'NGN'],
            [$i['Provider'], $i['Method'], $i['BaseAmount'], $i['FeeAmount'], $i['TotalAmount'], $i['Currency']]);
        $this->assertStringStartsWith('https://checkout.paystack.test/', $i['CheckoutUrl']);
        $this->assertMatchesRegularExpression('/^DA-[0-9A-F]{32}$/', $i['ProviderReference']);
        $this->assertSame($this->clock->now()->modify('+30 minutes')->format('Y-m-d\TH:i:s.v\Z'), $i['ExpiresAt'], 'TTL setting (30 min)');
        $this->assertNull($i['BoardContributionUuid']);

        // the provider got kobo, our reference, the chosen channel, the bearer secret from env
        $call = end($this->sim->calls);
        $this->assertSame(505000, $call['json']['amount']);
        $this->assertSame($i['ProviderReference'], $call['json']['reference']);
        $this->assertSame(['card'], $call['json']['channels']);
        $this->assertSame('Bearer ' . self::PAYSTACK_TEST_SECRET, $call['headers']['Authorization']);

        // unpaid: no BC, no contribution_payment, no ledger credit
        $this->assertSame(0, $this->countFor('board_contribution', $m['id']));
        $this->assertSame(0, $this->countFor('contribution_payment', $m['id']));
        $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM ledger_entry WHERE OwnerType = 'PERSONAL_IDENTITY' AND OwnerId = ?", [$m['id']]));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PAYMENT_INITIATED' AND ActorId = ?", [$m['id']]));

        // idempotent: same key + same request → the same intent (200 + header), nothing new at the provider
        $calls = count($this->sim->calls);
        $again = $this->call('POST', '/api/v1/payments/contribution/initiate', ['Provider' => 'paystack', 'Method' => 'card', 'IdempotencyKey' => $key],
            self::bearer($m['token']));
        $this->assertSame(200, $again['status']);
        $this->assertSame('true', $again['response']->getHeaderLine('Idempotent-Replayed'));
        $this->assertSame($i['PaymentIntentUuid'], $again['json']['data']['PaymentIntentUuid']);
        $this->assertCount($calls, $this->sim->calls);
        // same key, different request → 409
        $conflict = $this->call('POST', '/api/v1/payments/contribution/initiate', ['Provider' => 'flutterwave', 'IdempotencyKey' => $key],
            self::bearer($m['token']));
        $this->assertSame(409, $conflict['status']);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM payment_intent WHERE PersonalIdentityId = ?', [$m['id']]));
    }

    public function testInitiateNeedsVerifiedKycAKnownProviderAndAValidReferralCode(): void
    {
        $pending = $this->verifiedMember([], 'PENDING');
        $this->assertSame(403, $this->call('POST', '/api/v1/payments/contribution/initiate', ['Provider' => 'paystack', 'IdempotencyKey' => self::newKey()],
            self::bearer($pending['token']))['status']);

        $m = $this->verifiedMember();
        $bad = [
            [['Provider' => 'stripe', 'IdempotencyKey' => self::newKey()], 422, 'Provider'],
            [['Provider' => 'flutterwave', 'Method' => 'ussd', 'IdempotencyKey' => self::newKey()], 422, 'Method'],
            [['Provider' => 'paystack'], 422, 'IdempotencyKey'],
            [['Provider' => 'paystack', 'IdempotencyKey' => self::newKey(), 'ReferralCode' => 'NOSUCHCODE'], 400, 'ReferralCode'],
        ];
        foreach ($bad as [$body, $status, $field]) {
            $r = $this->call('POST', '/api/v1/payments/contribution/initiate', $body, self::bearer($m['token']));
            $this->assertSame($status, $r['status'], json_encode($r['json']));
            $this->assertArrayHasKey($field, $r['json']['error']['details']);
        }
        $noEmail = $this->verifiedMember();
        self::$pdo->prepare('UPDATE personal_identity SET Email = NULL WHERE Id = ?')->execute([$noEmail['id']]);
        $this->assertSame(422, $this->call('POST', '/api/v1/payments/contribution/initiate', ['Provider' => 'paystack', 'IdempotencyKey' => self::newKey()],
            self::bearer($noEmail['token']))['status']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM payment_intent WHERE PersonalIdentityId IN (?, ?, ?)',
            [$pending['id'], $m['id'], $noEmail['id']]), 'a refused initiate writes nothing');

        // provider down → intent FAILED, 503, no BC
        $this->sim->failNextInitialize = true;
        $r = $this->call('POST', '/api/v1/payments/contribution/initiate', ['Provider' => 'paystack', 'IdempotencyKey' => self::newKey()], self::bearer($m['token']));
        $this->assertSame(503, $r['status']);
        $this->assertSame('FAILED', $this->scalar('SELECT Status FROM payment_intent WHERE PersonalIdentityId = ?', [$m['id']]));
        $this->assertSame(0, $this->countFor('board_contribution', $m['id']));
    }

    // ============================================== webhook → BC (end to end)

    public function testVerifiedMemberPaysAndTheSignedWebhookCreatesAPlacedBcWithLedgerAuditAndEmails(): void
    {
        $this->setFee('CONTRIBUTION_PROCESSING_FEE_FIXED', '50');
        $sponsor = $this->paidMemberWithBc();
        $m = $this->verifiedMember();
        $i = $this->initiatePayIn($m['token'], 'paystack', ['ReferralCode' => strtolower($sponsor['code'])]);
        $this->assertSame($sponsor['code'], $i['ReferralCode']);
        $this->mails = [];

        $raw = self::paystackChargeSuccess($i, paidAt: $this->clock->now()->format(DATE_ATOM));
        $r = $this->postWebhook('paystack', $raw, self::paystackSignature($raw));
        $this->assertSame(200, $r['status'], json_encode($r['json']) . $this->serverLog());
        $this->assertSame(['Received' => true, 'Processed' => true, 'Event' => 'charge.success', 'Status' => 'SUCCESS'], $r['json']['data']);

        // payment_intent SUCCESS, linked to the new BC
        $intent = $this->row('SELECT * FROM payment_intent WHERE Uuid = ?', [$i['PaymentIntentUuid']]);
        $this->assertSame('SUCCESS', $intent['Status']);
        $this->assertNotNull($intent['CompletedAt']);
        $bc = $this->row('SELECT * FROM board_contribution WHERE PersonalIdentityId = ?', [$m['id']]);
        $this->assertSame($bc['Id'], $intent['BoardContributionId']);
        // BC ACTIVE, placed under the referrer, referral credited (Domain Rules §3 step 5)
        $this->assertSame(['ACTIVE', 'RECEIVED', '5000.00', 'L1'], [$bc['Status'], $bc['ContributionStatus'], $bc['ContributionAmount'], $bc['CurrentLevel']]);
        $this->assertSame($sponsor['bcId'], (int) $bc['ReferredByBcId']);
        $this->assertSame($sponsor['bcId'], (int) $bc['UplineBcId']);
        $this->assertSame('1', (string) $this->scalar('SELECT HasReferred FROM board_contribution WHERE Id = ?', [$sponsor['bcId']]));
        $this->assertSame('REFERRAL', $this->scalar('SELECT Mode FROM placement_log WHERE BoardContributionId = ?', [$bc['Id']]));
        // contribution_payment CONFIRMED (the PRD's "PAID"), method from the provider channel, linked to the intent
        $cp = $this->row('SELECT * FROM contribution_payment WHERE BoardContributionId = ?', [$bc['Id']]);
        $this->assertSame(['CONFIRMED', 'CARD', '5000.00', $i['ProviderReference'], $intent['Id']],
            [$cp['Status'], $cp['PaymentMethod'], $cp['Amount'], $cp['PaymentReference'], $cp['PaymentIntentId']]);
        $this->assertSame('5000.00', (string) $this->scalar('SELECT TotalContributed FROM personal_identity WHERE Id = ?', [$m['id']]));

        // ledger: CREDIT pay-in 5050 (fee 50, net 5000) → DEBIT fee 50 → DEBIT settlement 5000 → balance 0
        $ledger = $this->ledger((int) $intent['Id']);
        $this->assertSame([
            ['CREDIT', 'CONTRIBUTION_PAYIN', '5050.00', '50.00', '5000.00', '5050.00'],
            ['DEBIT', 'FEE', '50.00', '0.00', '50.00', '5000.00'],
            ['DEBIT', 'CONTRIBUTION_SETTLEMENT', '5000.00', '0.00', '5000.00', '0.00'],
        ], $ledger);

        // audit: PAYMENT_SUCCEEDED by SYSTEM (webhook), BC_CREATED, PLACEMENT, REFERRAL_ASSIGNED
        $this->assertSame('SYSTEM', $this->scalar("SELECT ActorType FROM audit_log WHERE Action = 'PAYMENT_SUCCEEDED' AND EntityId = ?", [$intent['Id']]));
        foreach (['BC_CREATED', 'PLACEMENT', 'REFERRAL_ASSIGNED'] as $action) {
            $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM audit_log WHERE Action = ? AND EntityId = ?', [$action, $bc['Id']]), $action);
        }
        // notifications: payment.received, then bc.created ("board.created" in the Payments PRD)
        // (this member's mail only: uplines from earlier tests may graduate when this BC is placed under them)
        $this->assertSame(['We received your contribution payment', 'Your Board Contribution is active'],
            array_column(array_values(array_filter($this->mails, fn($mail) => $mail['to'] === $m['input']['Email'])), 'subject'));
        $this->assertSame(['payment.received', 'bc.created'], array_column(self::$pdo->query(
            "SELECT TemplateKey FROM notification WHERE PersonalIdentityId = {$m['id']} AND TemplateKey IN ('payment.received', 'bc.created') ORDER BY Id")->fetchAll(), 'TemplateKey'));

        // the member sees it all
        $show = $this->call('GET', "/api/v1/payments/intents/{$i['PaymentIntentUuid']}", null, self::bearer($m['token']))['json']['data'];
        $this->assertSame('SUCCESS', $show['Status']);
        $this->assertSame($bc['Uuid'], $show['BoardContributionUuid']);
        $this->assertNull($show['CheckoutUrl']);
        $mine = $this->call('GET', '/api/v1/me/board-contributions', null, self::bearer($m['token']))['json']['data'];
        $this->assertSame([$bc['Uuid']], array_column($mine, 'Uuid'));
    }

    public function testDuplicateWebhooksAndVerifyNeverCreateASecondBcOrCreditTwice(): void
    {
        $m = $this->verifiedMember();
        $i = $this->initiatePayIn($m['token']);
        $raw = self::paystackChargeSuccess($i, paidAt: $this->clock->now()->format(DATE_ATOM));
        $this->sim->settle($i['ProviderReference']);
        for ($n = 0; $n < 3; $n++) {
            $r = $this->postWebhook('paystack', $raw, self::paystackSignature($raw));
            $this->assertSame(200, $r['status']);
            $this->assertSame('SUCCESS', $r['json']['data']['Status']);
        }
        $v = $this->call('POST', "/api/v1/payments/intents/{$i['PaymentIntentUuid']}/verify", null, self::bearer($m['token']));
        $this->assertSame('SUCCESS', $v['json']['data']['Status']);

        $intentId = (int) $this->scalar('SELECT Id FROM payment_intent WHERE Uuid = ?', [$i['PaymentIntentUuid']]);
        $this->assertSame(1, $this->countFor('board_contribution', $m['id']), 'one payment → one BC');
        $this->assertSame(1, $this->countFor('contribution_payment', $m['id']));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM placement_log p JOIN board_contribution b ON b.Id = p.BoardContributionId WHERE b.PersonalIdentityId = ?', [$m['id']]));
        $this->assertCount(2, $this->ledger($intentId), 'one CONTRIBUTION_PAYIN + one CONTRIBUTION_SETTLEMENT (no fee configured)');
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PAYMENT_SUCCEEDED' AND EntityId = ?", [$intentId]));
        $this->assertSame('5000.00', (string) $this->scalar('SELECT TotalContributed FROM personal_identity WHERE Id = ?', [$m['id']]));

        // the database itself refuses a second credit for the same intent (uq_le_reference)
        $this->expectException(\PDOException::class);
        self::$pdo->prepare("INSERT INTO ledger_entry (Uuid, OwnerType, OwnerId, Direction, Amount, NetAmount, TxnType, ReferenceType, ReferenceId, BalanceAfter)
            VALUES (?, 'PERSONAL_IDENTITY', ?, 'CREDIT', 5000.00, 5000.00, 'CONTRIBUTION_PAYIN', 'PAYMENT_INTENT', ?, 5000.00)")
            ->execute([self::newKey(), $m['id'], $intentId]);
    }

    public function testWebhookWithAMissingOrWrongSignatureIsRejectedAndChangesNothing(): void
    {
        $m = $this->verifiedMember();
        $i = $this->initiatePayIn($m['token']);
        $raw = self::paystackChargeSuccess($i);
        foreach ([[], self::paystackSignature($raw, 'sk_test_attacker_guess'), self::paystackSignature($raw . ' ')] as $headers) {
            $r = $this->postWebhook('paystack', $raw, $headers);
            $this->assertSame(401, $r['status']);
            $this->assertSame('UNAUTHENTICATED', $r['json']['error']['code']);
        }
        // a body changed after signing fails too
        $forged = str_replace((string) ((int) ($i['TotalAmount'] * 100)), '100', $raw);
        $this->assertSame(401, $this->postWebhook('paystack', $forged, self::paystackSignature($raw))['status']);
        $this->assertSame('PENDING', $this->scalar('SELECT Status FROM payment_intent WHERE Uuid = ?', [$i['PaymentIntentUuid']]));
        $this->assertSame(0, $this->countFor('board_contribution', $m['id']));
        $this->assertGreaterThanOrEqual(4, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PAYMENT_WEBHOOK_REJECTED' AND IpAddress = '52.31.139.75'"));
        // unknown provider → 404; irrelevant events → 200, not processed
        $this->assertSame(404, $this->postWebhook('stripe', $raw, self::paystackSignature($raw))['status']);
        $event = json_encode(['event' => 'transfer.success', 'data' => ['reference' => $i['ProviderReference']]]);
        $this->assertSame(['Received' => true, 'Processed' => false, 'Event' => 'transfer.success'],
            $this->postWebhook('paystack', $event, self::paystackSignature($event))['json']['data']);
    }

    // ========================================================= gate / verify

    public function testUnpaidOrPendingMemberIsBlockedFromGettingAPlacedBc(): void
    {
        $m = $this->verifiedMember();
        // the old self-declared path no longer works with the production gate
        $r = $this->createBc($m['token'], ['PaymentMethod' => 'CASH']);
        $this->assertSame(422, $r['status']);
        $this->assertSame('BUSINESS_RULE_VIOLATION', $r['json']['error']['code']);
        $this->assertStringContainsString('payment', $r['json']['error']['message']);

        // a PENDING intent is not a payment: verify asks the provider (still pending) and nothing is created
        $i = $this->initiatePayIn($m['token']);
        $v = $this->call('POST', "/api/v1/payments/intents/{$i['PaymentIntentUuid']}/verify", null, self::bearer($m['token']));
        $this->assertSame('PENDING', $v['json']['data']['Status']);
        $this->assertSame(422, $this->createBc($m['token'], ['PaymentMethod' => 'BANK_TRANSFER', 'PaymentReference' => 'TRX-CLAIMED-1'])['status']);
        $this->assertSame(422, $this->createBc($m['token'], ['PaymentIntentUuid' => $i['PaymentIntentUuid']])['status']);
        // a client cannot "verify" by itself: the verify call ignores any body and asks the provider
        $this->call('POST', "/api/v1/payments/intents/{$i['PaymentIntentUuid']}/verify", ['Status' => 'SUCCESS'], self::bearer($m['token']));
        $this->assertSame('PENDING', $this->scalar('SELECT Status FROM payment_intent WHERE Uuid = ?', [$i['PaymentIntentUuid']]));
        $this->assertSame(0, $this->countFor('board_contribution', $m['id']));
        $this->assertSame(0, $this->countFor('contribution_payment', $m['id']));
    }

    public function testVerifySettlesFromTheProviderAndIntentsAreOwnerOnly(): void
    {
        $m = $this->verifiedMember();
        $i = $this->initiatePayIn($m['token'], 'paystack', ['Method' => 'bank_transfer']);
        $other = $this->verifiedMember();
        $this->assertSame(404, $this->call('GET', "/api/v1/payments/intents/{$i['PaymentIntentUuid']}", null, self::bearer($other['token']))['status']);
        $this->assertSame(404, $this->call('POST', "/api/v1/payments/intents/{$i['PaymentIntentUuid']}/verify", null, self::bearer($other['token']))['status']);

        $this->sim->settle($i['ProviderReference']);
        $v = $this->call('POST', "/api/v1/payments/intents/{$i['PaymentIntentUuid']}/verify", null, self::bearer($m['token']));
        $this->assertSame(200, $v['status'], json_encode($v['json']) . $this->serverLog());
        $this->assertSame('SUCCESS', $v['json']['data']['Status']);
        $this->assertNotNull($v['json']['data']['BoardContributionUuid']);
        $this->assertSame('BANK_TRANSFER', $this->scalar('SELECT PaymentMethod FROM contribution_payment WHERE PersonalIdentityId = ?', [$m['id']]));
        $this->assertSame('MEMBER', $this->scalar("SELECT a.ActorType FROM audit_log a JOIN payment_intent p ON p.Id = a.EntityId
            WHERE a.Action = 'PAYMENT_SUCCEEDED' AND p.Uuid = ?", [$i['PaymentIntentUuid']]));
    }

    public function testFailedPaymentCreatesNoBcAndTellsTheMember(): void
    {
        $m = $this->verifiedMember();
        $i = $this->initiatePayIn($m['token']);
        $this->sim->settle($i['ProviderReference'], 'failed');
        $this->mails = [];
        $v = $this->call('POST', "/api/v1/payments/intents/{$i['PaymentIntentUuid']}/verify", null, self::bearer($m['token']))['json']['data'];
        $this->assertSame('FAILED', $v['Status']);
        $this->assertSame(0, $this->countFor('board_contribution', $m['id']));
        $this->assertSame(['Your contribution payment did not go through'], array_column($this->mails, 'subject'));
        // a later "success" for a FAILED intent cannot resurrect it
        $raw = self::paystackChargeSuccess($i);
        $this->assertSame('FAILED', $this->postWebhook('paystack', $raw, self::paystackSignature($raw))['json']['data']['Status']);
        $this->assertSame(0, $this->countFor('board_contribution', $m['id']));
    }

    public function testExpiredIntentIsNotPaidEvenIfMoneyArrivesAfterExpiry(): void
    {
        $this->setFee('PAYMENT_INTENT_TTL_MINUTES', '5');   // short TTL, so the member's 15-min access token is still valid
        $m = $this->verifiedMember();
        $i = $this->initiatePayIn($m['token']);
        $this->assertSame($this->clock->now()->modify('+5 minutes')->format('Y-m-d\TH:i:s.v\Z'), $i['ExpiresAt']);
        $this->clock->advance('+6 minutes');
        $this->assertSame('EXPIRED', $this->call('GET', "/api/v1/payments/intents/{$i['PaymentIntentUuid']}", null, self::bearer($m['token']))['json']['data']['Status']);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log a JOIN payment_intent p ON p.Id = a.EntityId WHERE a.Action = 'PAYMENT_EXPIRED' AND p.Uuid = ?", [$i['PaymentIntentUuid']]));

        // the provider says it was paid AFTER ExpiresAt → stays EXPIRED, flagged for Treasurer review, no BC
        $raw = self::paystackChargeSuccess($i, paidAt: $this->clock->now()->format(DATE_ATOM));
        $r = $this->postWebhook('paystack', $raw, self::paystackSignature($raw));
        $this->assertSame('EXPIRED', $r['json']['data']['Status']);
        $intent = $this->row('SELECT * FROM payment_intent WHERE Uuid = ?', [$i['PaymentIntentUuid']]);
        $this->assertSame(['EXPIRED', 'PAID_AFTER_EXPIRY'], [$intent['Status'], $intent['FailureReason']]);
        $this->assertTrue(json_decode($intent['MetadataJson'], true)['NeedsReview']);
        $this->assertSame(0, $this->countFor('board_contribution', $m['id']));
        $this->assertSame([], $this->ledger((int) $intent['Id']));
        $this->assertSame(422, $this->createBc($m['token'], ['PaymentIntentUuid' => $i['PaymentIntentUuid']])['status']);
        // repeated deliveries do not re-audit or change it
        $this->postWebhook('paystack', $raw, self::paystackSignature($raw));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PAYMENT_RECEIVED_AFTER_EXPIRY' AND EntityId = ?", [$intent['Id']]));
    }

    public function testPaymentMadeBeforeExpiryStillSettlesWhenTheWebhookArrivesLate(): void
    {
        $this->setFee('PAYMENT_INTENT_TTL_MINUTES', '5');
        $m = $this->verifiedMember();
        $i = $this->initiatePayIn($m['token']);
        $paidAt = $this->clock->now()->modify('+4 minutes')->format(DATE_ATOM);
        $this->clock->advance('+12 minutes');
        $this->assertSame(1, $this->app->payments->expirePending() >= 1 ? 1 : 0, 'the sweep expires it first');
        $raw = self::paystackChargeSuccess($i, paidAt: $paidAt);
        $this->assertSame('SUCCESS', $this->postWebhook('paystack', $raw, self::paystackSignature($raw))['json']['data']['Status']);
        $this->assertSame(1, $this->countFor('board_contribution', $m['id']));
    }

    public function testAWrongAmountOrCurrencyIsRefused(): void
    {
        $m = $this->verifiedMember();
        $i = $this->initiatePayIn($m['token']);
        $raw = self::paystackChargeSuccess($i, amount: '100.00');
        $this->assertSame('FAILED', $this->postWebhook('paystack', $raw, self::paystackSignature($raw))['json']['data']['Status']);
        $this->assertSame('AMOUNT_MISMATCH', $this->scalar('SELECT FailureReason FROM payment_intent WHERE Uuid = ?', [$i['PaymentIntentUuid']]));
        $this->assertSame(0, $this->countFor('board_contribution', $m['id']));

        $j = $this->initiatePayIn($m['token']);
        $usd = str_replace('"NGN"', '"USD"', self::paystackChargeSuccess($j));
        $this->assertSame('FAILED', $this->postWebhook('paystack', $usd, self::paystackSignature($usd))['json']['data']['Status']);
        $this->assertSame(0, $this->countFor('board_contribution', $m['id']));
    }

    public function testFlutterwaveWebhookIsCheckedWithTheSecretHashAndReVerifiedWithTheProvider(): void
    {
        $m = $this->verifiedMember();
        $i = $this->initiatePayIn($m['token'], 'flutterwave');
        $this->assertStringStartsWith('https://checkout.flutterwave.test/', $i['CheckoutUrl']);
        $call = end($this->sim->calls);
        $this->assertSame('5000.00', $call['json']['amount']);
        $this->assertSame('card', $call['json']['payment_options']);

        // the webhook body claims "successful", but Flutterwave's API says pending → nothing happens
        $raw = json_encode(['event' => 'charge.completed', 'data' => ['tx_ref' => $i['ProviderReference'], 'status' => 'successful', 'amount' => 5000, 'currency' => 'NGN']]);
        $this->assertSame(401, $this->postWebhook('flutterwave', $raw, ['verif-hash' => 'wrong'])['status']);
        $r = $this->postWebhook('flutterwave', $raw, ['verif-hash' => self::FLW_TEST_HASH]);
        $this->assertSame('PENDING', $r['json']['data']['Status']);
        $this->assertSame(0, $this->countFor('board_contribution', $m['id']));

        // once the API confirms it, the same webhook settles it (HMAC header variant)
        $this->sim->settle($i['ProviderReference']);
        $sig = base64_encode(hash_hmac('sha256', $raw, self::FLW_TEST_HASH, true));
        $r = $this->postWebhook('flutterwave', $raw, ['flutterwave-signature' => $sig]);
        $this->assertSame('SUCCESS', $r['json']['data']['Status'], json_encode($r['json']) . $this->serverLog());
        $this->assertSame(1, $this->countFor('board_contribution', $m['id']));
    }

    public function testWhenTheBcCannotBeCreatedAtSettlementThePaymentIsKeptAndCanFinishLater(): void
    {
        $sponsor = $this->paidMemberWithBc();
        $m = $this->verifiedMember();
        $i = $this->initiatePayIn($m['token'], 'paystack', ['ReferralCode' => $sponsor['code']]);
        // the referrer's BC leaves the tree before the member pays (e.g. L9 reinsertion)
        self::$pdo->prepare("UPDATE board_contribution SET Status = 'REINSERTED' WHERE Id = ?")->execute([$sponsor['bcId']]);

        $raw = self::paystackChargeSuccess($i, paidAt: $this->clock->now()->format(DATE_ATOM));
        $this->assertSame('SUCCESS', $this->postWebhook('paystack', $raw, self::paystackSignature($raw))['json']['data']['Status']);
        $intent = $this->row('SELECT * FROM payment_intent WHERE Uuid = ?', [$i['PaymentIntentUuid']]);
        $this->assertNull($intent['BoardContributionId']);
        $this->assertSame(0, $this->countFor('board_contribution', $m['id']), 'never silently re-assigned (Domain Rules §4.1)');
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PAYMENT_BC_DEFERRED' AND EntityId = ?", [$intent['Id']]));
        $this->assertSame([['CREDIT', 'CONTRIBUTION_PAYIN', '5000.00', '0.00', '5000.00', '5000.00']], $this->ledger((int) $intent['Id']),
            'the money is held on the member ledger until it is applied');
        $show = $this->call('GET', "/api/v1/payments/intents/{$i['PaymentIntentUuid']}", null, self::bearer($m['token']))['json']['data'];
        $this->assertTrue($show['BoardContributionPending']);

        // the member finishes without a code (auto-assign) using the paid intent
        $r = $this->createBc($m['token'], ['PaymentIntentUuid' => $i['PaymentIntentUuid']]);
        $this->assertSame(201, $r['status'], json_encode($r['json']) . $this->serverLog());
        $bcId = (int) $this->scalar('SELECT Id FROM board_contribution WHERE Uuid = ?', [$r['json']['data']['Uuid']]);
        $this->assertSame($bcId, (int) $this->scalar('SELECT BoardContributionId FROM payment_intent WHERE Id = ?', [$intent['Id']]));
        $this->assertSame('CARD', $this->scalar('SELECT PaymentMethod FROM contribution_payment WHERE BoardContributionId = ?', [$bcId]));
        $rows = $this->ledger((int) $intent['Id']);
        $this->assertSame(['DEBIT', 'CONTRIBUTION_SETTLEMENT', '5000.00', '0.00', '5000.00', '0.00'], end($rows));
        // one payment funds one BC
        $this->assertSame(422, $this->createBc($m['token'], ['PaymentIntentUuid' => $i['PaymentIntentUuid']])['status']);
        $this->assertSame(1, $this->countFor('board_contribution', $m['id']));
    }

    // ============================================================== helpers

    /** @return array<string,mixed> */
    private function quote(string $token): array
    {
        $r = $this->call('POST', '/api/v1/payments/contribution/quote', null, self::bearer($token));
        $this->assertSame(200, $r['status'], json_encode($r['json']) . $this->serverLog());
        return $r['json']['data'];
    }

    private function setFee(string $key, string $value): void
    {
        $r = $this->call('PATCH', "/api/v1/admin/settings/$key", ['SettingValue' => $value], self::bearer($this->adminToken('SUPER_ADMIN')));
        $this->assertSame(200, $r['status'], json_encode($r['json']));
    }

    private function resetFeeSettings(): void
    {
        $st = self::$pdo->prepare('UPDATE system_setting SET SettingValue = ? WHERE SettingKey = ?');
        foreach (self::FEE_KEYS as $k => $v) {
            $st->execute([$v, $k]);
        }
    }

    /** A member whose BC was paid through the real gate (webhook). @return array{token:string,id:int,bcId:int,code:string} */
    private function paidMemberWithBc(): array
    {
        $m = $this->verifiedMember();
        $i = $this->initiatePayIn($m['token']);
        $raw = self::paystackChargeSuccess($i, paidAt: $this->clock->now()->format(DATE_ATOM));
        $this->assertSame('SUCCESS', $this->postWebhook('paystack', $raw, self::paystackSignature($raw))['json']['data']['Status']);
        $bc = $this->row('SELECT Id, ReferralCode FROM board_contribution WHERE PersonalIdentityId = ?', [$m['id']]);
        return ['token' => $m['token'], 'id' => $m['id'], 'bcId' => (int) $bc['Id'], 'code' => $bc['ReferralCode']];
    }

    private function countFor(string $table, int $identityId): int
    {
        return (int) $this->scalar("SELECT COUNT(*) FROM $table WHERE PersonalIdentityId = ?", [$identityId]);
    }

    /** @return list<array{0:string,1:string,2:string,3:string,4:string,5:string}> Direction, TxnType, Amount, Fee, Net, BalanceAfter */
    private function ledger(int $intentId): array
    {
        $st = self::$pdo->prepare("SELECT Direction, TxnType, Amount, FeeAmount, NetAmount, BalanceAfter FROM ledger_entry
            WHERE ReferenceType = 'PAYMENT_INTENT' AND ReferenceId = ? ORDER BY Id");
        $st->execute([$intentId]);
        return array_map(fn(array $r) => array_map('strval', array_values($r)), $st->fetchAll());
    }
}
