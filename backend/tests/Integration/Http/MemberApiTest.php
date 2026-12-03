<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;

/**
 * Phase 7 — member endpoints added for the member web (additive to api-v1.0, PHASE7_NOTES §1).
 * Critical cases: PRD amounts shown exactly as stored (L2 1250 only with HasReferred = 1 … L9 375000 − 5000 = 370000),
 * owner-only access (another member's BC = 404 like a missing one), audit on every state change.
 */
final class MemberApiTest extends ApiTestCase
{
    use AdminFixtures;

    private const LADDER = ['L2' => 1250.0, 'L3' => 7500.0, 'L4' => 5000.0, 'L5' => 15000.0, 'L6' => 12500.0,
        'L7' => 62500.0, 'L8' => 62500.0, 'L9' => 370000.0];

    // ================================================================ profile

    public function testProfileShowsReadOnlyIdentityAndNeverTheFullGovIdNumber(): void
    {
        $m = $this->verifiedMember(['GovIdNumber' => '12345678901']);
        $r = $this->call('GET', '/api/v1/me', null, self::bearer($m['token']));
        $this->assertSame(200, $r['status']);
        $d = $r['json']['data'];
        $this->assertSame($m['uuid'], $d['Uuid']);
        $this->assertSame('NIN', $d['GovIdType']);
        $this->assertSame('8901', $d['GovIdNumberLast4']);
        $this->assertStringNotContainsString('12345678901', json_encode($r['json']));
        $this->assertSame('VERIFIED', $d['KycStatus']);
        $this->assertNull($d['BankAccountNumber']);
        $this->assertSame(0.0, $d['WalletBalance']);
        $this->assertSame(401, $this->call('GET', '/api/v1/me')['status']);
    }

    public function testPatchMeUpdatesEditableFieldsOnlyAndIsAudited(): void
    {
        $m = $this->verifiedMember();
        $body = ['Email' => ' New.Address@Example.com ', 'NextOfKinName' => 'Emeka Okonkwo', 'NextOfKinPhone' => '+234 809 876 5432',
            'NextOfKinRelation' => 'Brother', 'BankName' => 'Access Bank', 'BankAccountNumber' => '0123456789',
            'BankAccountName' => 'Adaobi Okonkwo',
            'FullName' => 'Somebody Else', 'Phone' => '+2348000000000', 'KycStatus' => 'VERIFIED', 'WalletBalance' => 999999];
        $r = $this->call('PATCH', '/api/v1/me', $body, self::bearer($m['token']));
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $d = $r['json']['data'];
        $this->assertSame('new.address@example.com', $d['Email']);
        $this->assertSame('+2348098765432', $d['NextOfKinPhone']);
        $this->assertSame('0123456789', $d['BankAccountNumber']);
        $this->assertSame('Adaobi Okonkwo', $d['FullName'], 'FullName is read-only');
        $this->assertSame($m['input']['Phone'], $d['Phone'], 'Phone is read-only');
        $this->assertSame(0.0, $d['WalletBalance'], 'never mass-assigned');

        $audit = $this->row("SELECT * FROM audit_log WHERE Action = 'PROFILE_UPDATED' AND EntityId = ? ORDER BY Id DESC", [$m['id']]);
        $this->assertSame('MEMBER', $audit['ActorType']);
        $new = json_decode($audit['NewValues'], true);
        $this->assertSame('******6789', $new['BankAccountNumber'], 'account number masked in the audit log');
        $this->assertSame('Access Bank', $new['BankName']);
        $this->assertArrayNotHasKey('FullName', $new);
        $this->assertNull(json_decode($audit['OldValues'], true)['BankName']);

        // unchanged values: nothing written, nothing audited
        $before = (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PROFILE_UPDATED' AND EntityId = ?", [$m['id']]);
        $same = $this->call('PATCH', '/api/v1/me', ['NextOfKinRelation' => 'Brother'], self::bearer($m['token']));
        $this->assertSame(200, $same['status']);
        $this->assertSame($before, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PROFILE_UPDATED' AND EntityId = ?", [$m['id']]));
    }

    public function testPatchMeValidation(): void
    {
        $m = $this->verifiedMember();
        $other = $this->verifiedMember();

        $partialBank = $this->call('PATCH', '/api/v1/me', ['BankName' => 'Access Bank'], self::bearer($m['token']));
        $this->assertSame(422, $partialBank['status']);
        $this->assertArrayHasKey('BankAccountNumber', $partialBank['json']['error']['details']);

        $badAccount = $this->call('PATCH', '/api/v1/me', ['BankName' => 'Access Bank', 'BankAccountNumber' => '01234-ABC',
            'BankAccountName' => 'A Okonkwo'], self::bearer($m['token']));
        $this->assertSame(422, $badAccount['status']);
        $this->assertArrayHasKey('BankAccountNumber', $badAccount['json']['error']['details']);

        $taken = $this->call('PATCH', '/api/v1/me', ['Email' => $other['input']['Email']], self::bearer($m['token']));
        $this->assertSame(409, $taken['status']);
        $this->assertSame('CONFLICT', $taken['json']['error']['code']);

        $nothing = $this->call('PATCH', '/api/v1/me', ['FullName' => 'Read Only'], self::bearer($m['token']));
        $this->assertSame(422, $nothing['status'], 'no editable field sent');

        $xss = $this->call('PATCH', '/api/v1/me', ['NextOfKinName' => '<script>x</script>'], self::bearer($m['token']));
        $this->assertSame(422, $xss['status']);

        // clearing the bank set (all three null) is allowed
        $this->call('PATCH', '/api/v1/me', ['BankName' => 'Access Bank', 'BankAccountNumber' => '0123456789', 'BankAccountName' => 'A Okonkwo'],
            self::bearer($m['token']));
        $clear = $this->call('PATCH', '/api/v1/me', ['BankName' => null, 'BankAccountNumber' => null, 'BankAccountName' => null], self::bearer($m['token']));
        $this->assertSame(200, $clear['status']);
        $this->assertNull($clear['json']['data']['BankAccountNumber']);
    }

    public function testChangePasswordEndsOtherSessionsAndIsAudited(): void
    {
        $m = $this->verifiedMember();
        $phone = $m['input']['Phone'];
        $other = $this->call('POST', '/api/v1/auth/login', ['Phone' => $phone, 'Password' => 'SecurePass1!'])['json']['data'];

        $wrong = $this->call('POST', '/api/v1/me/password', ['CurrentPassword' => 'nope-nope', 'Password' => 'BrandNewPass9!',
            'PasswordConfirmation' => 'BrandNewPass9!'], self::bearer($m['token']));
        $this->assertSame(422, $wrong['status']);
        $this->assertArrayHasKey('CurrentPassword', $wrong['json']['error']['details']);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'PASSWORD_CHANGE_FAILED' AND EntityId = ?", [$m['id']]));

        $same = $this->call('POST', '/api/v1/me/password', ['CurrentPassword' => 'SecurePass1!', 'Password' => 'SecurePass1!',
            'PasswordConfirmation' => 'SecurePass1!'], self::bearer($m['token']));
        $this->assertSame(422, $same['status']);
        $short = $this->call('POST', '/api/v1/me/password', ['CurrentPassword' => 'SecurePass1!', 'Password' => 'short',
            'PasswordConfirmation' => 'short'], self::bearer($m['token']));
        $this->assertSame(422, $short['status']);

        $ok = $this->call('POST', '/api/v1/me/password', ['CurrentPassword' => 'SecurePass1!', 'Password' => 'BrandNewPass9!',
            'PasswordConfirmation' => 'BrandNewPass9!'], self::bearer($m['token']));
        $this->assertSame(200, $ok['status'], json_encode($ok['json']) . $this->serverLog());
        $this->assertSame('Password updated successfully.', $ok['json']['data']['Message']);

        $this->assertSame(200, $this->call('GET', '/api/v1/me', null, self::bearer($m['token']))['status'], 'current session stays');
        $this->assertSame(401, $this->call('GET', '/api/v1/me', null, self::bearer($other['AccessToken']))['status'], 'other session ended');
        $this->assertSame(401, $this->call('POST', '/api/v1/auth/refresh', ['RefreshToken' => $other['RefreshToken']])['status']);
        $this->assertSame(401, $this->call('POST', '/api/v1/auth/login', ['Phone' => $phone, 'Password' => 'SecurePass1!'])['status']);
        $this->assertSame(200, $this->call('POST', '/api/v1/auth/login', ['Phone' => $phone, 'Password' => 'BrandNewPass9!'])['status']);
        $audit = $this->row("SELECT * FROM audit_log WHERE Action = 'PASSWORD_CHANGED' AND EntityId = ?", [$m['id']]);
        $this->assertSame(1, json_decode($audit['NewValues'], true)['OtherSessionsRevoked']);
        $this->assertStringNotContainsString('BrandNewPass9!', (string) $audit['NewValues']);
    }

    // ================================================================ L2 referral bonus — payouts, wallet, history, referrals, tree

    public function testL2ReferralBonusIsVisibleToTheMemberExactlyAsCalculatedAndPaid(): void
    {
        $root = $this->memberWithBc();
        $referred = [];
        for ($i = 0; $i < 3; $i++) {                              // 3 referrals → 4 partners → L2 with HasReferred = 1
            $referred[] = $this->memberWithBc($root['code']);
        }
        $auth = self::bearer($root['token']);

        $p = $this->call('GET', '/api/v1/me/payouts', null, $auth);
        $this->assertSame(200, $p['status']);
        $this->assertCount(1, $p['json']['data']);
        $l2 = $p['json']['data'][0];
        $this->assertSame(['L2', 'Bronze-2', 1250.0, 0.0, 1250.0, true, 'CALCULATED', null, $root['bcUuid']],
            [$l2['Level'], $l2['BoardName'], $l2['GrossAmount'], $l2['ReinsertionFee'], $l2['NetAmount'], $l2['IsReferralBonus'],
             $l2['Status'], $l2['PaidAt'], $l2['BoardContributionUuid']]);

        // Treasurer runs the batch and marks it paid → the member's wallet shows the credit
        $treasurer = self::bearer($this->adminToken('TREASURER'));
        $this->call('POST', '/api/v1/admin/payouts/batch-run', ['Levels' => ['L2']], $treasurer);
        $paid = $this->call('POST', "/api/v1/admin/payouts/{$l2['Uuid']}/mark-paid", ['PaymentReference' => 'BANK-REF-P7-0001'], $treasurer);
        $this->assertSame(200, $paid['status'], json_encode($paid['json']));

        $this->assertSame('PAID', $this->call('GET', '/api/v1/me/payouts?status=paid', null, $auth)['json']['data'][0]['Status']);
        $this->assertSame(0, $this->call('GET', '/api/v1/me/payouts?status=CALCULATED', null, $auth)['json']['meta']['total']);
        $w = $this->call('GET', '/api/v1/me/wallet', null, $auth)['json']['data'];
        $this->assertSame(['Balance' => 1250.0, 'Currency' => 'NGN', 'TotalCredited' => 1250.0, 'TotalWithdrawn' => 0.0], $w);
        $tx = $this->call('GET', '/api/v1/me/wallet/transactions', null, $auth)['json'];
        $this->assertSame(1, $tx['meta']['total']);
        $this->assertSame(['PAYOUT_CREDIT', 1250.0, 1250.0, $root['bcUuid']],
            [$tx['data'][0]['Type'], $tx['data'][0]['Amount'], $tx['data'][0]['BalanceAfter'], $tx['data'][0]['BoardContributionUuid']]);
        $this->assertSame(0, $this->call('GET', '/api/v1/me/wallet/transactions?type=WITHDRAWAL', null, $auth)['json']['meta']['total']);
        $this->assertSame(422, $this->call('GET', '/api/v1/me/wallet/transactions?type=BOGUS', null, $auth)['status']);

        // history: CREATED → LEVEL_ADVANCED L1→L2 → PAYOUT_CALCULATED 1250 → PAYOUT_PAID 1250
        $h = $this->call('GET', "/api/v1/board-contributions/{$root['bcUuid']}/history", null, $auth)['json']['data'];
        $this->assertSame(['CREATED', 'LEVEL_ADVANCED', 'PAYOUT_CALCULATED', 'PAYOUT_PAID'], array_column($h, 'Event'));
        $this->assertSame(['L1', 'L2'], [$h[1]['From'], $h[1]['To']]);
        $this->assertSame([1250.0, 1250.0], [$h[2]['NetAmount'], $h[3]['NetAmount']]);

        // referrals: 3 members, ONE L2 bonus (PAID) in meta
        $ref = $this->call('GET', "/api/v1/board-contributions/{$root['bcUuid']}/referrals", null, $auth)['json'];
        $this->assertSame(3, $ref['meta']['total']);
        $this->assertTrue($ref['meta']['has_referred']);
        $this->assertSame(array_column($referred, 'bcUuid'), array_column($ref['data'], 'ReferredBcUuid'));
        $this->assertSame('Adaobi Okonkwo', $ref['data'][0]['ReferredMemberName']);
        $this->assertSame(['PAID', 1250.0, true], [$ref['meta']['referral_bonus']['Status'], $ref['meta']['referral_bonus']['NetAmount'],
            $ref['meta']['referral_bonus']['IsReferralBonus']]);

        // tree: root is "you", its 2 children are not; partners under from the server
        $t = $this->call('GET', "/api/v1/board-contributions/{$root['bcUuid']}/tree", null, $auth)['json']['data'];
        $this->assertSame([$root['bcUuid'], true, null, 'L2', 3, 'ACTIVE', 'IN_PROGRESS'],
            [$t['Uuid'], $t['IsYou'], $t['Side'], $t['CurrentLevel'], $t['TotalPartnersUnder'], $t['Status'], $t['ReinsertionStatus']]);
        $this->assertCount(2, $t['Children']);
        $this->assertSame(['LEFT', 'RIGHT'], array_column($t['Children'], 'Side'));
        $this->assertSame([false, false], array_column($t['Children'], 'IsYou'));
        $this->assertCount(1, $t['Children'][0]['Children'], 'the 3rd referral spilled under the left child (BFS)');
        $d1 = $this->call('GET', "/api/v1/board-contributions/{$root['bcUuid']}/tree?depth=1", null, $auth)['json']['data'];
        $this->assertSame([], $d1['Children'][0]['Children'], 'depth=1 stops after the first generation');
        $this->assertSame(422, $this->call('GET', "/api/v1/board-contributions/{$root['bcUuid']}/tree?depth=5", null, $auth)['status'], 'max depth 4');

        // a referred member sees their own seat as "you" in their own tree, and no money from the root
        $kid = $referred[0];
        $kt = $this->call('GET', "/api/v1/board-contributions/{$kid['bcUuid']}/tree", null, self::bearer($kid['token']))['json']['data'];
        $this->assertTrue($kt['IsYou']);
        $this->assertSame(0, $this->call('GET', '/api/v1/me/payouts', null, self::bearer($kid['token']))['json']['meta']['total']);
    }

    public function testNoReferralMeansNoL2BonusInTheMemberView(): void
    {
        $a = $this->memberWithBc();
        $sa = self::bearer($this->adminToken('SUPER_ADMIN'));
        $this->call('POST', "/api/v1/admin/board-contributions/{$a['bcUuid']}/force-advance",
            ['NewLevel' => 'L2', 'Reason' => 'Phase 7 test: no referral, no bonus'], $sa);
        $auth = self::bearer($a['token']);
        $this->assertSame(0, $this->call('GET', '/api/v1/me/payouts', null, $auth)['json']['meta']['total']);
        $ref = $this->call('GET', "/api/v1/board-contributions/{$a['bcUuid']}/referrals", null, $auth)['json'];
        $this->assertSame([], $ref['data']);
        $this->assertFalse($ref['meta']['has_referred']);
        $this->assertNull($ref['meta']['referral_bonus']);
        $h = $this->call('GET', "/api/v1/board-contributions/{$a['bcUuid']}/history", null, $auth)['json']['data'];
        $this->assertSame(['CREATED', 'LEVEL_ADVANCED'], array_column($h, 'Event'), 'level change, but no payout');
    }

    // ================================================================ L9 reinsertion as the member sees it

    public function testL9ReinsertionShowsNet370000InWalletPayoutsHistoryAndStatus(): void
    {
        $a = $this->memberWithBc();
        $this->memberWithBc($a['code']);                 // HasReferred = 1 → the L2 bonus applies
        $sa = self::bearer($this->adminToken('SUPER_ADMIN'));
        foreach (array_keys(self::LADDER) as $level) {
            $r = $this->call('POST', "/api/v1/admin/board-contributions/{$a['bcUuid']}/force-advance",
                ['NewLevel' => $level, 'Reason' => "Phase 7 member view test to $level"], $sa);
            $this->assertSame(200, $r['status'], json_encode($r['json']) . $this->serverLog());
        }
        $auth = self::bearer($a['token']);

        $payouts = $this->call('GET', '/api/v1/me/payouts?per_page=100', null, $auth)['json']['data'];
        $byLevel = array_column($payouts, null, 'Level');
        foreach (self::LADDER as $level => $net) {
            $this->assertSame($net, $byLevel[$level]['NetAmount'], "$level net");
        }
        $this->assertSame([375000.0, 5000.0, 370000.0, 'PAID'],
            [$byLevel['L9']['GrossAmount'], $byLevel['L9']['ReinsertionFee'], $byLevel['L9']['NetAmount'], $byLevel['L9']['Status']]);
        $this->assertTrue($byLevel['L2']['IsReferralBonus']);

        // only the L9 net is in the wallet (L2–L8 are still CALCULATED until the Treasurer pays them)
        $w = $this->call('GET', '/api/v1/me/wallet', null, $auth)['json']['data'];
        $this->assertSame(370000.0, $w['Balance']);
        $this->assertSame(370000.0, $w['TotalCredited']);

        // old BC: COMPLETED_AND_REINSERTED, history ends with REINSERTED → the new cycle-2 BC (also the member's)
        $status = $this->call('GET', "/api/v1/board-contributions/{$a['bcUuid']}/status", null, $auth)['json']['data'];
        $this->assertSame('COMPLETED_AND_REINSERTED', $status['ReinsertionStatus']);
        $h = $this->call('GET', "/api/v1/board-contributions/{$a['bcUuid']}/history", null, $auth)['json']['data'];
        $last = end($h);
        $this->assertSame('REINSERTED', $last['Event']);
        $this->assertSame($status['ReinsertedToBcUuid'], $last['ReinsertedToBcUuid']);
        $this->assertSame(8, count(array_filter($h, fn($e) => $e['Event'] === 'LEVEL_ADVANCED')));
        $l9 = array_values(array_filter($h, fn($e) => $e['Event'] === 'PAYOUT_PAID' && $e['Level'] === 'L9'));
        $this->assertSame([375000.0, 5000.0, 370000.0], [$l9[0]['GrossAmount'], $l9[0]['ReinsertionFee'], $l9[0]['NetAmount']]);

        $mine = $this->call('GET', '/api/v1/me/board-contributions', null, $auth)['json']['data'];
        $this->assertCount(2, $mine);
        $this->assertSame([2, 'L1', 'ACTIVE'], [$mine[0]['CycleNumber'], $mine[0]['CurrentLevel'], $mine[0]['Status']]);
        $this->assertSame('REINSERTED', $mine[1]['Status']);
    }

    // ================================================================ notifications

    public function testNotificationsListReadAndReadAll(): void
    {
        $a = $this->memberWithBc();                       // registration + bc.created → notifications
        $b = $this->memberWithBc();
        $auth = self::bearer($a['token']);
        $list = $this->call('GET', '/api/v1/me/notifications', null, $auth)['json'];
        $this->assertGreaterThanOrEqual(1, $list['meta']['total']);
        $this->assertSame($list['meta']['total'], $list['meta']['unread']);
        $n = $list['data'][0];
        $this->assertSame(['Id', 'Channel', 'TemplateKey', 'Title', 'Body', 'IsRead', 'CreatedAt'], array_keys($n));
        $this->assertFalse($n['IsRead']);
        $this->assertStringNotContainsString('<html', $n['Body'], 'plain text, never the rendered email');

        $r = $this->call('POST', "/api/v1/me/notifications/{$n['Id']}/read", null, $auth);
        $this->assertSame(['Id' => $n['Id'], 'IsRead' => true], $r['json']['data']);
        $this->call('POST', "/api/v1/me/notifications/{$n['Id']}/read", null, $auth);   // idempotent: audited once
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'NOTIFICATION_READ' AND EntityId = ?", [$n['Id']]));
        $this->assertSame($list['meta']['unread'] - 1, $this->call('GET', '/api/v1/me/notifications', null, $auth)['json']['meta']['unread']);

        // another member's notification answers like a missing one
        $bN = (int) $this->scalar('SELECT Id FROM notification WHERE PersonalIdentityId = ? ORDER BY Id LIMIT 1', [$b['piId']]);
        $other = $this->call('POST', "/api/v1/me/notifications/$bN/read", null, $auth);
        $missing = $this->call('POST', '/api/v1/me/notifications/999999999/read', null, $auth);
        $this->assertSame(404, $other['status']);
        $this->assertSame($missing['json'], $other['json']);
        $this->assertSame('0', (string) $this->scalar('SELECT IsRead FROM notification WHERE Id = ?', [$bN]));

        $all = $this->call('POST', '/api/v1/me/notifications/read-all', null, $auth);
        $this->assertSame($list['meta']['unread'] - 1, $all['json']['data']['Updated']);
        $this->assertSame(0, $this->call('GET', '/api/v1/me/notifications?unread_only=true', null, $auth)['json']['meta']['total']);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'NOTIFICATIONS_READ_ALL' AND ActorId = ?", [$a['piId']]));
        $this->assertSame(0, $this->call('POST', '/api/v1/me/notifications/read-all', null, $auth)['json']['data']['Updated']);
        $this->assertGreaterThan(0, (int) $this->scalar('SELECT COUNT(*) FROM notification WHERE PersonalIdentityId = ? AND IsRead = 0', [$b['piId']]),
            "B's notifications untouched");
    }

    // ================================================================ benefits

    public function testBenefitCatalogueAndClaimRequireVerifiedKycAndAnActiveItem(): void
    {
        $now = date('Y-m-d H:i:s');
        self::$pdo->prepare("INSERT INTO benefit_item (Name, Category, Description, UnitValue, StockQuantity, IsActive, CreatedAt, UpdatedAt)
                             VALUES ('P7 Rice 50kg', 'FOOD', 'Bag of rice', 45000.00, 12, 1, ?, ?), ('P7 Retired TV', 'ELECTRONICS', NULL, NULL, 0, 0, ?, ?)")
            ->execute([$now, $now, $now, $now]);
        $rice = (int) $this->scalar("SELECT Id FROM benefit_item WHERE Name = 'P7 Rice 50kg' ORDER BY Id DESC LIMIT 1");
        $tv = (int) $this->scalar("SELECT Id FROM benefit_item WHERE Name = 'P7 Retired TV' ORDER BY Id DESC LIMIT 1");

        $verified = $this->verifiedMember();
        $pending = $this->verifiedMember([], 'PENDING');
        $auth = self::bearer($verified['token']);

        $cat = $this->call('GET', '/api/v1/me/benefits?per_page=100', null, $auth)['json'];
        $ids = array_column($cat['data'], 'Id');
        $this->assertContains($rice, $ids);
        $this->assertNotContains($tv, $ids, 'inactive items are not listed');
        $item = $cat['data'][array_search($rice, $ids, true)];
        $this->assertSame(['FOOD', 45000.0, 12], [$item['Category'], $item['UnitValue'], $item['StockQuantity']]);
        $this->assertSame(['Id', 'Name', 'Category', 'Description', 'UnitValue', 'StockQuantity'], array_keys($item));
        $this->assertNotContains($rice, array_column($this->call('GET', '/api/v1/me/benefits?category=HEALTH', null, $auth)['json']['data'], 'Id'));

        $kyc = $this->call('POST', '/api/v1/me/benefit-claims', ['BenefitItemId' => $rice], self::bearer($pending['token']));
        $this->assertSame(403, $kyc['status']);
        $this->assertSame('FORBIDDEN', $kyc['json']['error']['code']);

        $inactive = $this->call('POST', '/api/v1/me/benefit-claims', ['BenefitItemId' => $tv], $auth);
        $this->assertSame(422, $inactive['status']);
        $this->assertSame('BUSINESS_RULE_VIOLATION', $inactive['json']['error']['code']);
        $unknown = $this->call('POST', '/api/v1/me/benefit-claims', ['BenefitItemId' => 99999999], $auth);
        $this->assertSame(422, $unknown['status']);
        $this->assertSame('VALIDATION_ERROR', $unknown['json']['error']['code']);
        $this->assertSame(422, $this->call('POST', '/api/v1/me/benefit-claims', ['BenefitItemId' => $rice, 'Quantity' => 0], $auth)['status']);

        $ok = $this->call('POST', '/api/v1/me/benefit-claims', ['BenefitItemId' => $rice], $auth);
        $this->assertSame(201, $ok['status'], json_encode($ok['json']));
        $c = $ok['json']['data'];
        $this->assertSame(['P7 Rice 50kg', 'FOOD', 1, 'SUBMITTED'], [$c['ItemName'], $c['ItemCategory'], $c['Quantity'], $c['Status']]);
        $this->assertSame('12', (string) $this->scalar('SELECT StockQuantity FROM benefit_item WHERE Id = ?', [$rice]), 'stock is taken by staff at FULFILLED, not here');
        $audit = $this->row("SELECT * FROM audit_log WHERE Action = 'BENEFIT_CLAIM_SUBMITTED' AND ActorId = ? ORDER BY Id DESC", [$verified['id']]);
        $this->assertSame('MEMBER', $audit['ActorType']);
        $this->assertSame($c['Uuid'], json_decode($audit['NewValues'], true)['Uuid']);

        $mine = $this->call('GET', '/api/v1/me/benefit-claims', null, $auth)['json'];
        $this->assertSame([$c['Uuid']], array_column($mine['data'], 'Uuid'));
        $this->assertSame(0, $this->call('GET', '/api/v1/me/benefit-claims', null, self::bearer($pending['token']))['json']['meta']['total']);

        // the staff side sees and processes it (Phase 5 endpoint) → the member sees the new status
        $mw = self::bearer($this->adminToken('MEMBER_WELFARE'));
        $this->assertSame(200, $this->call('PATCH', "/api/v1/admin/benefit-claims/{$c['Uuid']}", ['Status' => 'APPROVED'], $mw)['status']);
        $this->assertSame('APPROVED', $this->call('GET', '/api/v1/me/benefit-claims', null, $auth)['json']['data'][0]['Status']);
    }

    // ================================================================ access control

    public function testAnotherMembersBcTreeHistoryAndReferralsAnswerLikeAMissingOne(): void
    {
        $a = $this->memberWithBc();
        $b = $this->memberWithBc();
        $ghost = '00000000-0000-4000-8000-00000000abcd';
        foreach (['tree', 'history', 'referrals'] as $what) {
            $this->assertSame(200, $this->call('GET', "/api/v1/board-contributions/{$a['bcUuid']}/$what", null, self::bearer($a['token']))['status']);
            $other = $this->call('GET', "/api/v1/board-contributions/{$b['bcUuid']}/$what", null, self::bearer($a['token']));
            $missing = $this->call('GET', "/api/v1/board-contributions/$ghost/$what", null, self::bearer($a['token']));
            $this->assertSame(404, $other['status'], $what);
            $this->assertSame($missing['json'], $other['json'], "$what: indistinguishable from a missing BC");
            $this->assertStringNotContainsString($b['code'], json_encode($other['json']));
        }
    }

    public function testEveryMemberRouteNeedsAMemberTokenAndRejectsStaffTokens(): void
    {
        $a = $this->memberWithBc();
        $staff = self::bearer($this->adminToken('SUPER_ADMIN'));
        $routes = [['GET', '/api/v1/me'], ['PATCH', '/api/v1/me'], ['POST', '/api/v1/me/password'], ['GET', '/api/v1/me/wallet'],
            ['GET', '/api/v1/me/wallet/transactions'], ['GET', '/api/v1/me/payouts'], ['GET', '/api/v1/me/notifications'],
            ['POST', '/api/v1/me/notifications/read-all'], ['POST', '/api/v1/me/notifications/1/read'],
            ['GET', "/api/v1/board-contributions/{$a['bcUuid']}/tree"], ['GET', "/api/v1/board-contributions/{$a['bcUuid']}/history"],
            ['GET', "/api/v1/board-contributions/{$a['bcUuid']}/referrals"], ['GET', '/api/v1/me/benefits'],
            ['GET', '/api/v1/me/benefit-claims'], ['POST', '/api/v1/me/benefit-claims']];
        foreach ($routes as [$method, $path]) {
            $this->assertSame(401, $this->call($method, $path, $method === 'GET' ? null : [])['status'], "$method $path without a token");
            $this->assertSame(401, $this->call($method, $path, $method === 'GET' ? null : [], $staff)['status'], "$method $path with a staff token");
        }
    }

    public function testSuspendedMemberIsLockedOut(): void
    {
        $a = $this->memberWithBc();
        self::$pdo->prepare("UPDATE personal_identity SET AccountStatus = 'SUSPENDED' WHERE Id = ?")->execute([$a['piId']]);
        $this->assertSame(403, $this->call('GET', '/api/v1/me/wallet', null, self::bearer($a['token']))['status']);
    }
}
