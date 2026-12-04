<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Tests\Support\ApiTestCase;

/**
 * Phase 3 — Board Contribution endpoints over the real HTTP stack + MySQL.
 * PROGRESS Phase 3 tests: unverified blocked, create OK, referral side-effects,
 * idempotency — plus placement (REQ-BC-003/004), reads, and parity with
 * sp_CreateBoardContribution.
 */
final class BoardContributionApiTest extends ApiTestCase
{
    // ======================================================== KYC gate

    public function testUnverifiedMembersAreBlockedWith403(): void
    {
        foreach (['PENDING', 'REJECTED'] as $kyc) {
            $m = $this->verifiedMember([], $kyc);
            $key = self::newKey();
            $r = $this->createBc($m['token'], ['PaymentMethod' => 'CASH'], $key);
            $this->assertSame(403, $r['status'], $kyc);
            $this->assertSame('FORBIDDEN', $r['json']['error']['code']);
            $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE PersonalIdentityId = ?', [$m['id']]));
            $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM contribution_payment WHERE PersonalIdentityId = ?', [$m['id']]));
            $this->assertSame('0.00', $this->scalar('SELECT TotalContributed FROM personal_identity WHERE Id = ?', [$m['id']]));

            // A rejected attempt does not burn the key: once verified, the same key works.
            self::$pdo->prepare("UPDATE personal_identity SET KycStatus = 'VERIFIED' WHERE Id = ?")->execute([$m['id']]);
            $this->assertSame(201, $this->createBc($m['token'], ['PaymentMethod' => 'CASH'], $key)['status']);
        }
    }

    public function testEndpointsRequireAuthentication(): void
    {
        $uuid = '00000000-0000-4000-8000-000000000000';
        $this->assertSame(401, $this->call('POST', '/api/v1/board-contributions', ['PaymentMethod' => 'CASH'], ['Idempotency-Key' => self::newKey()])['status']);
        $this->assertSame(401, $this->call('GET', "/api/v1/board-contributions/$uuid")['status']);
        $this->assertSame(401, $this->call('GET', "/api/v1/board-contributions/$uuid/status")['status']);
        $this->assertSame(401, $this->call('GET', '/api/v1/me/board-contributions')['status']);
    }

    // ========================================================= create

    public function testCreateReturns201WithPrdShapeAndPersistsEverything(): void
    {
        $m = $this->verifiedMember();
        $this->mails = [];
        $r = $this->createBc($m['token'], ['PaymentMethod' => 'BANK_TRANSFER', 'PaymentReference' => 'TRX-' . random_int(100000, 999999)]);

        $this->assertSame(201, $r['status']);
        $d = $r['json']['data'];
        $this->assertSame(['Uuid', 'ReferralCode', 'CycleNumber', 'CurrentLevel', 'BoardName', 'Status', 'ContributionStatus',
            'ContributionAmount', 'CreatedAt'], array_keys($d));
        $this->assertSame(1, $d['CycleNumber']);
        $this->assertSame('L1', $d['CurrentLevel']);
        $this->assertSame('Bronze-3', $d['BoardName']);
        $this->assertSame('ACTIVE', $d['Status']);
        $this->assertSame('RECEIVED', $d['ContributionStatus']);
        $this->assertSame(5000.0, $d['ContributionAmount']);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{10}$/', $d['ReferralCode']);
        $this->assertStringContainsString('"ContributionAmount":5000.0', (string) $r['response']->getBody());

        $bc = $this->row('SELECT * FROM board_contribution WHERE Uuid = ?', [$d['Uuid']]);
        $this->assertSame('5000.00', $bc['ContributionAmount']);
        // No referral code -> auto-assigned under the entry node (Domain Rules §4.2), but it is NOT a referral.
        $this->assertNull($bc['ReferredByBcId']);
        $this->assertSame('0', (string) $bc['HasReferred']);
        $this->assertNotNull($bc['ContributionReceivedAt']);

        $pay = $this->row('SELECT * FROM contribution_payment WHERE BoardContributionId = ?', [$bc['Id']]);
        $this->assertSame(['5000.00', 'BANK_TRANSFER', 'CONFIRMED'], [$pay['Amount'], $pay['PaymentMethod'], $pay['Status']]);
        $this->assertNotNull($pay['ConfirmedAt']);

        $this->assertSame('5000.00', $this->scalar('SELECT TotalContributed FROM personal_identity WHERE Id = ?', [$m['id']]));
        $audit = $this->row("SELECT * FROM audit_log WHERE Action = 'BC_CREATED' AND EntityId = ?", [$bc['Id']]);
        $this->assertSame(['MEMBER', (string) $m['id'], 'board_contribution'], [$audit['ActorType'], (string) $audit['ActorId'], $audit['EntityType']]);

        // bc.created email (API-First PRD §2.6)
        $this->assertCount(1, $this->mails);
        $this->assertStringContainsString($d['ReferralCode'], $this->mails[0]['html']);
        $this->assertStringContainsString('₦5,000.00', $this->mails[0]['html']);
        $this->assertSame('SENT', $this->scalar("SELECT Status FROM notification WHERE PersonalIdentityId = ? AND TemplateKey = 'bc.created'", [$m['id']]));
    }

    public function testContributionAmountCannotBeOverriddenFromTheBody(): void
    {
        $m = $this->verifiedMember();
        $r = $this->createBc($m['token'], ['PaymentMethod' => 'CASH', 'ContributionAmount' => 1, 'Amount' => 1, 'CurrentLevel' => 'L9', 'HasReferred' => true]);
        $this->assertSame(201, $r['status']);
        $bc = $this->row('SELECT ContributionAmount, CurrentLevel, HasReferred FROM board_contribution WHERE Uuid = ?', [$r['json']['data']['Uuid']]);
        $this->assertSame(['ContributionAmount' => '5000.00', 'CurrentLevel' => 'L1', 'HasReferred' => 0], $bc);
    }

    public function testEveryBcGetsItsOwnUniqueReferralCode(): void
    {
        $m = $this->verifiedMember();
        $codes = [];
        for ($i = 0; $i < 5; $i++) {
            $codes[] = $this->createBc($m['token'])['json']['data']['ReferralCode'];
        }
        $this->assertCount(5, array_unique($codes));
        $this->assertSame('25000.00', $this->scalar('SELECT TotalContributed FROM personal_identity WHERE Id = ?', [$m['id']]));
    }

    public function testRequestValidation(): void
    {
        $m = $this->verifiedMember();
        $cases = [
            [['PaymentMethod' => 'CHEQUE'], 'PaymentMethod'],
            [['PaymentMethod' => 'REINSERTION_CREDIT'], 'PaymentMethod'],     // system-only
            [[], 'PaymentMethod'],
            [['PaymentMethod' => 'BANK_TRANSFER'], 'PaymentReference'],        // required for transfers
            [['PaymentMethod' => 'CASH', 'PaymentReference' => '<script>'], 'PaymentReference'],
            [['PaymentMethod' => 'CASH', 'ReferralCode' => 123], 'ReferralCode'],            // not a string
        ];
        foreach ($cases as [$body, $field]) {
            $r = $this->createBc($m['token'], $body);
            $this->assertSame(422, $r['status'], json_encode($body));
            $this->assertArrayHasKey($field, $r['json']['error']['details'], json_encode($body));
        }
        // A malformed referral code is an invalid code: 400 (Domain Rules §4.1), like an unknown one.
        $bad = $this->createBc($m['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => 'bad code!']);
        $this->assertSame(400, $bad['status']);
        $this->assertArrayHasKey('ReferralCode', $bad['json']['error']['details']);
    }

    public function testIdempotencyKeyIsRequiredAndMustBeAUuid(): void
    {
        $m = $this->verifiedMember();
        $none = $this->call('POST', '/api/v1/board-contributions', ['PaymentMethod' => 'CASH'], self::bearer($m['token']));
        $this->assertSame(422, $none['status']);
        $this->assertArrayHasKey('Idempotency-Key', $none['json']['error']['details']);
        $this->assertSame(422, $this->createBc($m['token'], ['PaymentMethod' => 'CASH'], 'not-a-uuid')['status']);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE PersonalIdentityId = ?', [$m['id']]));
    }

    public function testBankTransferReferenceCannotFundTwoContributions(): void
    {
        $m = $this->verifiedMember();
        $ref = 'TRX-' . random_int(10000000, 99999999);
        $this->assertSame(201, $this->createBc($m['token'], ['PaymentMethod' => 'BANK_TRANSFER', 'PaymentReference' => $ref])['status']);
        $other = $this->verifiedMember();
        $r = $this->createBc($other['token'], ['PaymentMethod' => 'BANK_TRANSFER', 'PaymentReference' => $ref]);
        $this->assertSame(409, $r['status']);
        $this->assertArrayHasKey('PaymentReference', $r['json']['error']['details']);
    }

    // ===================================================== idempotency

    public function testIdempotentReplayReturnsTheOriginalResponseAndCreatesNothing(): void
    {
        $m = $this->verifiedMember();
        $key = self::newKey();
        $body = ['PaymentMethod' => 'BANK_TRANSFER', 'PaymentReference' => 'TRX-' . random_int(100000, 999999)];
        $this->mails = [];

        $first = $this->createBc($m['token'], $body, $key);
        $this->clock->advance('+5 minutes');
        $second = $this->createBc($m['token'], $body, $key);

        $this->assertSame(201, $first['status']);
        $this->assertSame(201, $second['status']);
        $this->assertSame((string) $first['response']->getBody(), (string) $second['response']->getBody());   // byte-identical
        $this->assertSame('', $first['response']->getHeaderLine('Idempotent-Replayed'));
        $this->assertSame('true', $second['response']->getHeaderLine('Idempotent-Replayed'));

        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE PersonalIdentityId = ?', [$m['id']]));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM contribution_payment WHERE PersonalIdentityId = ?', [$m['id']]));
        $this->assertSame('5000.00', $this->scalar('SELECT TotalContributed FROM personal_identity WHERE Id = ?', [$m['id']]));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'BC_CREATED' AND ActorId = ?", [$m['id']]));
        // This member's mail only: the auto-assigned BC is a partner of uplines from earlier tests, who may graduate.
        $this->assertCount(1, array_filter($this->mails, fn($mail) => $mail['to'] === $m['input']['Email']));
    }

    public function testSameKeyWithADifferentRequestIs409(): void
    {
        $m = $this->verifiedMember();
        $key = self::newKey();
        $this->assertSame(201, $this->createBc($m['token'], ['PaymentMethod' => 'CASH'], $key)['status']);
        $r = $this->createBc($m['token'], ['PaymentMethod' => 'BANK_TRANSFER', 'PaymentReference' => 'TRX-123456'], $key);
        $this->assertSame(409, $r['status']);
        $this->assertSame('CONFLICT', $r['json']['error']['code']);
        $this->assertArrayHasKey('Idempotency-Key', $r['json']['error']['details']);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE PersonalIdentityId = ?', [$m['id']]));
    }

    public function testIdempotencyKeysAreScopedPerMember(): void
    {
        $key = self::newKey();
        $a = $this->verifiedMember();
        $b = $this->verifiedMember();
        $ra = $this->createBc($a['token'], ['PaymentMethod' => 'CASH'], $key);
        $rb = $this->createBc($b['token'], ['PaymentMethod' => 'CASH'], $key);
        $this->assertSame([201, 201], [$ra['status'], $rb['status']]);
        $this->assertNotSame($ra['json']['data']['Uuid'], $rb['json']['data']['Uuid']);
        $this->assertSame('', $rb['response']->getHeaderLine('Idempotent-Replayed'));
    }

    // ======================================== referral side-effects

    public function testReferralSetsHasReferredRecordsEventAndPlacesUnderReferrer(): void
    {
        $ref = $this->verifiedMember();
        $refBc = $this->createBc($ref['token'])['json']['data'];
        $newbie = $this->verifiedMember();

        $r = $this->createBc($newbie['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => strtolower($refBc['ReferralCode'])]);
        $this->assertSame(201, $r['status']);

        $referrer = $this->row('SELECT * FROM board_contribution WHERE Uuid = ?', [$refBc['Uuid']]);
        $child = $this->row('SELECT * FROM board_contribution WHERE Uuid = ?', [$r['json']['data']['Uuid']]);
        $this->assertSame('1', (string) $referrer['HasReferred']);
        $this->assertSame('0', (string) $referrer['ReferralBonusPaid']);   // bonus is Phase 4 (L2), not paid on referral
        $this->assertSame($referrer['Id'], $child['ReferredByBcId']);
        $this->assertSame($referrer['Id'], $child['UplineBcId']);
        $this->assertSame($child['Id'], $referrer['LeftChildBcId']);
        $this->assertSame(1, (int) $referrer['TotalPartnersUnder']);

        $ev = $this->row('SELECT * FROM referral_event WHERE ReferrerBcId = ? AND ReferredBcId = ?', [$referrer['Id'], $child['Id']]);
        $this->assertSame(['1250.00', 0], [$ev['BonusAmount'], (int) $ev['BonusPaid']]);
        $placed = $this->row("SELECT * FROM audit_log WHERE Action = 'PLACEMENT' AND EntityId = ?", [$child['Id']]);
        $this->assertSame('LEFT', json_decode($placed['NewValues'], true)['Side']);

        // The referrer's own GET shows the referral.
        $view = $this->call('GET', '/api/v1/board-contributions/' . $refBc['Uuid'], null, self::bearer($ref['token']))['json']['data'];
        $this->assertTrue($view['HasReferred']);
        $this->assertSame(['Uuid' => $child['Uuid'], 'ReferralCode' => $child['ReferralCode']], $view['LeftChild']);
        $this->assertNull($view['RightChild']);
    }

    public function testPlacementFillsReferrerThenSpillsBreadthFirst(): void
    {
        $ref = $this->verifiedMember();
        $root = $this->createBc($ref['token'])['json']['data'];
        $ids = [];
        for ($i = 0; $i < 6; $i++) {
            $m = $this->verifiedMember();
            $ids[] = (int) $this->scalar('SELECT Id FROM board_contribution WHERE Uuid = ?',
                [$this->createBc($m['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => $root['ReferralCode']])['json']['data']['Uuid']]);
        }
        [$a, $b, $c, $d, $e, $f] = $ids;
        $rootRow = $this->row('SELECT Id, LeftChildBcId, RightChildBcId, TotalPartnersUnder FROM board_contribution WHERE Uuid = ?', [$root['Uuid']]);
        $this->assertSame([$a, $b], [(int) $rootRow['LeftChildBcId'], (int) $rootRow['RightChildBcId']]);
        $this->assertSame([$c, $d], $this->children($a));
        $this->assertSame([$e, $f], $this->children($b));
        $this->assertSame(6, (int) $rootRow['TotalPartnersUnder']);
        $this->assertSame(2, (int) $this->scalar('SELECT TotalPartnersUnder FROM board_contribution WHERE Id = ?', [$a]));
        $this->assertSame(0, (int) $this->scalar('SELECT TotalPartnersUnder FROM board_contribution WHERE Id = ?', [$c]));
        $this->assertSame((int) $rootRow['Id'], (int) $this->scalar('SELECT UplineBcId FROM board_contribution WHERE Id = ?', [$a]));
        // All six were referred by the root, even those spilled deeper.
        $this->assertSame(6, (int) $this->scalar('SELECT COUNT(*) FROM referral_event WHERE ReferrerBcId = ?', [$rootRow['Id']]));
    }

    public function testSamePersonIsNeverPlacedInSuccessivePositions(): void
    {
        $ref = $this->verifiedMember();
        $root = $this->createBc($ref['token'])['json']['data'];
        $x = $this->verifiedMember();
        $x1 = $this->createBc($x['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => $root['ReferralCode']])['json']['data'];

        // X again: beside its own BC (root RIGHT) or under it are both forbidden -> no eligible slot yet.
        $blocked = $this->createBc($x['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => $root['ReferralCode']]);
        $this->assertSame(422, $blocked['status']);
        $this->assertSame('BUSINESS_RULE_VIOLATION', $blocked['json']['error']['code']);
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM board_contribution WHERE PersonalIdentityId = ?', [$x['id']]));

        // A different person intervenes (root RIGHT); now X fits under that person.
        $y = $this->verifiedMember();
        $y1 = $this->createBc($y['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => $root['ReferralCode']])['json']['data'];
        $x2 = $this->createBc($x['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => $root['ReferralCode']])['json']['data'];

        $x2Row = $this->row('SELECT UplineBcId FROM board_contribution WHERE Uuid = ?', [$x2['Uuid']]);
        $this->assertSame($this->scalar('SELECT Id FROM board_contribution WHERE Uuid = ?', [$y1['Uuid']]), $x2Row['UplineBcId']);
        $this->assertSame([null, null], $this->children((int) $this->scalar('SELECT Id FROM board_contribution WHERE Uuid = ?', [$x1['Uuid']])));
    }

    public function testReferralCodeRules(): void
    {
        $m = $this->verifiedMember();
        $own = $this->createBc($m['token'])['json']['data'];

        // Invalid / inactive code -> 400 VALIDATION_ERROR (Domain Rules §4.1; API-First PRD §3.1), never a silent swap.
        $unknown = $this->createBc($m['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => 'ZZZZZZZZZZ']);
        $this->assertSame(400, $unknown['status']);
        $this->assertSame('VALIDATION_ERROR', $unknown['json']['error']['code']);
        $this->assertArrayHasKey('ReferralCode', $unknown['json']['error']['details']);

        $self = $this->createBc($m['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => $own['ReferralCode']]);
        $this->assertSame(422, $self['status']);
        $this->assertSame('BUSINESS_RULE_VIOLATION', $self['json']['error']['code']);
        $this->assertSame('0', (string) $this->scalar('SELECT HasReferred FROM board_contribution WHERE Uuid = ?', [$own['Uuid']]));

        self::$pdo->prepare("UPDATE board_contribution SET Status = 'REINSERTED' WHERE Uuid = ?")->execute([$own['Uuid']]);
        $other = $this->verifiedMember();
        $inactive = $this->createBc($other['token'], ['PaymentMethod' => 'CASH', 'ReferralCode' => $own['ReferralCode']]);
        $this->assertSame(400, $inactive['status']);
        $this->assertSame('VALIDATION_ERROR', $inactive['json']['error']['code']);
    }

    // =========================================================== reads

    public function testAnotherMembersBcIsNotFound(): void
    {
        $owner = $this->verifiedMember();
        $bc = $this->createBc($owner['token'])['json']['data'];
        $stranger = $this->verifiedMember();
        foreach (['', '/status'] as $suffix) {
            $r = $this->call('GET', '/api/v1/board-contributions/' . $bc['Uuid'] . $suffix, null, self::bearer($stranger['token']));
            $this->assertSame(404, $r['status']);
            $this->assertSame('NOT_FOUND', $r['json']['error']['code']);
        }
        $this->assertSame(404, $this->call('GET', '/api/v1/board-contributions/00000000-0000-4000-8000-000000000000', null, self::bearer($owner['token']))['status']);
    }

    public function testShowReturnsPrdFields(): void
    {
        $m = $this->verifiedMember();
        $bc = $this->createBc($m['token'])['json']['data'];
        $d = $this->call('GET', '/api/v1/board-contributions/' . $bc['Uuid'], null, self::bearer($m['token']))['json']['data'];
        $this->assertSame(['Uuid', 'ReferralCode', 'CycleNumber', 'CurrentLevel', 'BoardName', 'Status', 'ContributionStatus',
            'HasReferred', 'ReferralBonusPaid', 'TotalPartnersUnder', 'Upline', 'LeftChild', 'RightChild', 'CreatedAt', 'ReinsertedFrom'], array_keys($d));
        $this->assertSame([false, false, 0, null], [$d['HasReferred'], $d['ReferralBonusPaid'], $d['TotalPartnersUnder'], $d['ReinsertedFrom']]);
        // Auto-assigned (no code): the Upline is the tree parent the placement engine chose.
        $upline = $this->scalar('SELECT p.Uuid FROM board_contribution b LEFT JOIN board_contribution p ON p.Id = b.UplineBcId WHERE b.Uuid = ?', [$bc['Uuid']]);
        $this->assertSame($upline === null ? null : $upline, $d['Upline']['Uuid'] ?? null);
    }

    public function testStatusReturnsContributionAndReinsertionStatus(): void
    {
        $m = $this->verifiedMember();
        $bc = $this->createBc($m['token'])['json']['data'];
        $s = $this->call('GET', '/api/v1/board-contributions/' . $bc['Uuid'] . '/status', null, self::bearer($m['token']));
        $this->assertSame(200, $s['status']);
        $this->assertSame([
            'BoardContributionUuid' => $bc['Uuid'], 'CycleNumber' => 1, 'CurrentLevel' => 'L1', 'BoardName' => 'Bronze-3',
            'ContributionStatus' => 'RECEIVED', 'ContributionReceivedAt' => $bc['CreatedAt'], 'Status' => 'ACTIVE',
            'ReinsertionStatus' => 'IN_PROGRESS', 'ReinsertionFee' => null, 'ReinsertedAt' => null, 'ReinsertedToBcUuid' => null,
        ], $s['json']['data']);

        // Drive the BC to L9 and reinsert with the Phase 1 procedures: status must follow.
        $id = (int) $this->scalar('SELECT Id FROM board_contribution WHERE Uuid = ?', [$bc['Uuid']]);
        for ($l = 2; $l <= 9; $l++) {
            self::$pdo->prepare('CALL sp_AdvanceBoardLevel(?, ?)')->execute([$id, "L$l"]);
        }
        $due = $this->call('GET', '/api/v1/board-contributions/' . $bc['Uuid'] . '/status', null, self::bearer($m['token']))['json']['data'];
        $this->assertSame(['L9', 'Platinum-1', 'DUE_FOR_REINSERTION'], [$due['CurrentLevel'], $due['BoardName'], $due['ReinsertionStatus']]);

        self::$pdo->prepare('CALL sp_ProcessReinsertion(?, @n)')->execute([$id]);
        $done = $this->call('GET', '/api/v1/board-contributions/' . $bc['Uuid'] . '/status', null, self::bearer($m['token']))['json']['data'];
        $newUuid = $this->scalar('SELECT Uuid FROM board_contribution WHERE ReinsertedFromBcId = ?', [$id]);
        $this->assertSame('COMPLETED_AND_REINSERTED', $done['ReinsertionStatus']);
        $this->assertSame('REINSERTED', $done['Status']);
        $this->assertSame(5000.0, $done['ReinsertionFee']);
        $this->assertSame($newUuid, $done['ReinsertedToBcUuid']);
        $this->assertNotNull($done['ReinsertedAt']);

        $newBc = $this->call('GET', "/api/v1/board-contributions/$newUuid", null, self::bearer($m['token']))['json']['data'];
        $this->assertSame(['Uuid' => $bc['Uuid'], 'CycleNumber' => 1], $newBc['ReinsertedFrom']);
        $this->assertSame([2, 'CREDITED'], [$newBc['CycleNumber'], $newBc['ContributionStatus']]);
    }

    public function testListMineIsPaginatedFilteredAndOnlyMine(): void
    {
        $m = $this->verifiedMember();
        $uuids = [];
        for ($i = 0; $i < 3; $i++) {
            $this->clock->advance('+1 second');
            $uuids[] = $this->createBc($m['token'])['json']['data']['Uuid'];
        }
        $this->createBc($this->verifiedMember()['token']);   // someone else's

        $r = $this->call('GET', '/api/v1/me/board-contributions?per_page=2', null, self::bearer($m['token']));
        $this->assertSame(200, $r['status']);
        $this->assertSame(['page' => 1, 'per_page' => 2, 'total' => 3, 'total_pages' => 2], $r['json']['meta']);
        $this->assertSame([$uuids[2], $uuids[1]], array_column($r['json']['data'], 'Uuid'));   // newest first
        $this->assertSame(['Uuid', 'ReferralCode', 'CycleNumber', 'CurrentLevel', 'BoardName', 'Status', 'ContributionStatus',
            'HasReferred', 'TotalPartnersUnder', 'CreatedAt'], array_keys($r['json']['data'][0]));

        $p2 = $this->call('GET', '/api/v1/me/board-contributions?per_page=2&page=2', null, self::bearer($m['token']))['json'];
        $this->assertSame([$uuids[0]], array_column($p2['data'], 'Uuid'));

        self::$pdo->prepare("UPDATE board_contribution SET Status = 'SUSPENDED' WHERE Uuid = ?")->execute([$uuids[0]]);
        $filtered = $this->call('GET', '/api/v1/me/board-contributions?status=suspended', null, self::bearer($m['token']))['json'];
        $this->assertSame([$uuids[0]], array_column($filtered['data'], 'Uuid'));

        foreach (['status=WINNING', 'per_page=101', 'page=0', 'page=abc'] as $bad) {
            $this->assertSame(422, $this->call('GET', "/api/v1/me/board-contributions?$bad", null, self::bearer($m['token']))['status'], $bad);
        }
    }

    // ============================================ parity with the PRD procedure

    public function testApiCreateMatchesSpCreateBoardContribution(): void
    {
        $viaApi = $this->verifiedMember();
        $viaSp = $this->verifiedMember();
        $apiUuid = $this->createBc($viaApi['token'], ['PaymentMethod' => 'CASH', 'PaymentReference' => 'CASH-001'])['json']['data']['Uuid'];
        $st = self::$pdo->prepare('CALL sp_CreateBoardContribution(?, NULL, ?, ?, @bc, @u, @c)');
        $st->execute([$viaSp['id'], 'CASH', 'CASH-002']);
        $st->closeCursor();
        $spId = (int) $this->scalar('SELECT @bc');

        // UplineBcId is left out: the procedure only creates (sp_PlaceInMatrix is separate), the API also places.
        $cols = 'CycleNumber, CurrentLevel, BoardName, ContributionAmount, ContributionStatus, Status, HasReferred, ReferralBonusPaid, ReferredByBcId, TotalPartnersUnder, (ContributionReceivedAt IS NOT NULL) AS Received';
        $api = $this->row("SELECT $cols FROM board_contribution WHERE Uuid = ?", [$apiUuid]);
        $sp = $this->row("SELECT $cols FROM board_contribution WHERE Id = ?", [$spId]);
        $this->assertSame($sp, $api);

        $pcols = 'Amount, PaymentMethod, Status, (ConfirmedAt IS NOT NULL) AS Confirmed';
        $this->assertSame(
            $this->row("SELECT $pcols FROM contribution_payment WHERE BoardContributionId = ?", [$spId]),
            $this->row("SELECT $pcols FROM contribution_payment WHERE BoardContributionId = (SELECT Id FROM board_contribution WHERE Uuid = ?)", [$apiUuid]),
        );
        $this->assertSame(
            $this->scalar('SELECT TotalContributed FROM personal_identity WHERE Id = ?', [$viaSp['id']]),
            $this->scalar('SELECT TotalContributed FROM personal_identity WHERE Id = ?', [$viaApi['id']]),
        );
    }

    /** @return array{0:?int,1:?int} */
    private function children(int $id): array
    {
        $r = $this->row('SELECT LeftChildBcId, RightChildBcId FROM board_contribution WHERE Id = ?', [$id]);
        return [$r['LeftChildBcId'] === null ? null : (int) $r['LeftChildBcId'], $r['RightChildBcId'] === null ? null : (int) $r['RightChildBcId']];
    }
}
