<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;

/** Phase 5 deliverable 2 — admin identities list/detail + PATCH kyc (VERIFIED/REJECTED) + notifications, + account status. */
final class AdminIdentityApiTest extends ApiTestCase
{
    use AdminFixtures;

    private function pending(): array
    {
        $m = $this->registerMember();
        return ['uuid' => $m['data']['PersonalIdentity']['Uuid'], 'email' => $m['input']['Email'], 'phone' => $m['data']['PersonalIdentity']['Phone'],
            'name' => $m['input']['FullName'], 'password' => $m['input']['Password'], 'token' => $m['data']['AccessToken']];
    }

    public function testListFiltersSearchAndKycQueueOrder(): void
    {
        $io = $this->adminToken('IDENTITY_OFFICER');
        $p1 = $this->pending();
        $this->clock->advance('+1 second');
        $p2 = $this->pending();

        $r = $this->call('GET', '/api/v1/admin/personal-identities?kyc_status=pending&per_page=100', null, self::bearer($io));
        $this->assertSame(200, $r['status']);
        $this->assertSame(['page', 'per_page', 'total', 'total_pages'], array_keys($r['json']['meta']));
        $uuids = array_column($r['json']['data'], 'Uuid');
        $this->assertLessThan(array_search($p2['uuid'], $uuids, true), array_search($p1['uuid'], $uuids, true), 'KYC queue is oldest first');
        foreach ($r['json']['data'] as $row) {
            $this->assertSame('PENDING', $row['KycStatus']);
            $this->assertArrayNotHasKey('PasswordHash', $row);
            $this->assertIsInt($row['Id']);
        }

        $s = $this->call('GET', '/api/v1/admin/personal-identities?search=' . urlencode(substr($p2['phone'], -7)), null, self::bearer($io));
        $this->assertSame([$p2['uuid']], array_column($s['json']['data'], 'Uuid'));
        $this->assertSame(1, $s['json']['meta']['total']);

        $this->assertSame(422, $this->call('GET', '/api/v1/admin/personal-identities?kyc_status=MAYBE&per_page=500', null, self::bearer($io))['status']);
        $like = $this->call('GET', '/api/v1/admin/personal-identities?search=%25', null, self::bearer($io));
        $this->assertSame(0, $like['json']['meta']['total'], '% is matched literally, not as a wildcard');
    }

    public function testDetailShowsBankDetailsAndNextOfKinButNoSecrets(): void
    {
        $io = $this->adminToken('IDENTITY_OFFICER');
        $p = $this->pending();
        self::$pdo->prepare("UPDATE personal_identity SET BankName='GTBank', BankAccountNumber='0123456789', NextOfKinName='Chinedu' WHERE Uuid = ?")->execute([$p['uuid']]);
        $d = $this->call('GET', "/api/v1/admin/personal-identities/{$p['uuid']}", null, self::bearer($io));
        $this->assertSame(200, $d['status']);
        $this->assertSame('0123456789', $d['json']['data']['BankAccountNumber']);
        $this->assertSame('Chinedu', $d['json']['data']['NextOfKinName']);
        $this->assertArrayHasKey('BoardContributions', $d['json']['data']);
        $this->assertStringNotContainsString('argon2', json_encode($d['json']));
        $this->assertSame(404, $this->call('GET', '/api/v1/admin/personal-identities/00000000-0000-4000-8000-000000000000', null, self::bearer($io))['status']);
    }

    public function testVerifyKycSendsKycVerifiedAndIsAudited(): void
    {
        $io = $this->adminLogin('IDENTITY_OFFICER');
        $p = $this->pending();
        $r = $this->call('PATCH', "/api/v1/admin/personal-identities/{$p['uuid']}/kyc", ['KycStatus' => 'VERIFIED'], self::bearer($io['token']));
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $this->assertSame('VERIFIED', $r['json']['data']['KycStatus']);
        $this->assertNotNull($r['json']['data']['KycVerifiedAt']);
        $row = $this->row('SELECT Id, KycStatus, KycVerifiedBy FROM personal_identity WHERE Uuid = ?', [$p['uuid']]);
        $this->assertSame($io['id'], (int) $row['KycVerifiedBy']);

        $audit = $this->row("SELECT * FROM audit_log WHERE Action = 'KYC_VERIFIED' AND EntityId = ?", [$row['Id']]);
        $this->assertSame('ADMIN', $audit['ActorType']);
        $this->assertSame($io['id'], (int) $audit['ActorId']);
        $this->assertSame('PENDING', json_decode($audit['OldValues'], true)['KycStatus']);

        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM notification WHERE PersonalIdentityId = ? AND TemplateKey = 'kyc.verified' AND Status = 'SENT'", [$row['Id']]));
        $mail = array_values(array_filter($this->mails, fn($m) => $m['to'] === $p['email'] && str_contains($m['html'], 'verified')));
        $this->assertNotEmpty($mail);

        // now the member can create a Board Contribution (Phase 3 rule: KYC VERIFIED)
        $this->assertSame(201, $this->createBc($p['token'], ['PaymentMethod' => 'CASH'])['status']);

        // VERIFIED cannot be "un-verified" here
        $again = $this->call('PATCH', "/api/v1/admin/personal-identities/{$p['uuid']}/kyc", ['KycStatus' => 'REJECTED', 'Reason' => 'second thoughts'], self::bearer($io['token']));
        $this->assertSame(422, $again['status']);
        $this->assertSame('BUSINESS_RULE_VIOLATION', $again['json']['error']['code']);
    }

    public function testRejectKycRequiresReasonAndSendsKycRejected(): void
    {
        $ceo = $this->adminToken('CEO');
        $p = $this->pending();
        $noReason = $this->call('PATCH', "/api/v1/admin/personal-identities/{$p['uuid']}/kyc", ['KycStatus' => 'REJECTED'], self::bearer($ceo));
        $this->assertSame(422, $noReason['status']);
        $this->assertArrayHasKey('Reason', $noReason['json']['error']['details']);
        $this->assertSame(422, $this->call('PATCH', "/api/v1/admin/personal-identities/{$p['uuid']}/kyc", ['KycStatus' => 'PENDING'], self::bearer($ceo))['status']);

        $r = $this->call('PATCH', "/api/v1/admin/personal-identities/{$p['uuid']}/kyc", ['KycStatus' => 'REJECTED', 'Reason' => 'ID photo <unreadable>'], self::bearer($ceo));
        $this->assertSame(200, $r['status']);
        $this->assertSame('REJECTED', $r['json']['data']['KycStatus']);
        $id = (int) $this->scalar('SELECT Id FROM personal_identity WHERE Uuid = ?', [$p['uuid']]);
        $this->assertSame('ID photo <unreadable>', json_decode((string) $this->scalar(
            "SELECT NewValues FROM audit_log WHERE Action = 'KYC_REJECTED' AND EntityId = ?", [$id]), true)['Reason']);
        $mail = array_values(array_filter($this->mails, fn($m) => $m['to'] === $p['email'] && str_contains($m['html'], 'ID photo &lt;unreadable&gt;')));
        $this->assertCount(1, $mail, 'kyc.rejected carries the escaped reason');

        // REJECTED → VERIFIED is allowed (re-review)
        $this->assertSame(200, $this->call('PATCH', "/api/v1/admin/personal-identities/{$p['uuid']}/kyc", ['KycStatus' => 'VERIFIED'], self::bearer($ceo))['status']);
    }

    public function testSuspendRevokesSessionsAndBlocksLoginThenReactivate(): void
    {
        $io = $this->adminToken('IDENTITY_OFFICER');
        $p = $this->pending();
        $this->assertSame(200, $this->call('GET', '/api/v1/auth/me', null, self::bearer($p['token']))['status']);

        $this->assertSame(422, $this->call('PATCH', "/api/v1/admin/personal-identities/{$p['uuid']}/status", ['AccountStatus' => 'SUSPENDED'], self::bearer($io))['status'], 'Reason required');
        $r = $this->call('PATCH', "/api/v1/admin/personal-identities/{$p['uuid']}/status", ['AccountStatus' => 'SUSPENDED', 'Reason' => 'Suspicious activity'], self::bearer($io));
        $this->assertSame(200, $r['status'], $this->serverLog());
        $this->assertSame('SUSPENDED', $r['json']['data']['AccountStatus']);
        $this->assertSame(401, $this->call('GET', '/api/v1/auth/me', null, self::bearer($p['token']))['status'], 'existing session revoked');
        $this->assertSame(403, $this->call('POST', '/api/v1/auth/login', ['Phone' => $p['phone'], 'Password' => $p['password']])['status']);

        $re = $this->call('PATCH', "/api/v1/admin/personal-identities/{$p['uuid']}/status", ['AccountStatus' => 'ACTIVE', 'Reason' => 'Cleared after review'], self::bearer($io));
        $this->assertSame(200, $re['status'], $this->serverLog());
        $this->assertSame(200, $this->call('POST', '/api/v1/auth/login', ['Phone' => $p['phone'], 'Password' => $p['password']])['status']);

        $this->assertSame(200, $this->call('PATCH', "/api/v1/admin/personal-identities/{$p['uuid']}/status", ['AccountStatus' => 'CLOSED', 'Reason' => 'Member left'], self::bearer($io))['status']);
        $this->assertSame(422, $this->call('PATCH', "/api/v1/admin/personal-identities/{$p['uuid']}/status", ['AccountStatus' => 'ACTIVE', 'Reason' => 'undo'], self::bearer($io))['status'], 'CLOSED is final');
        $this->assertSame(3, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'ACCOUNT_STATUS_CHANGED' AND EntityId = (SELECT Id FROM personal_identity WHERE Uuid = ?)", [$p['uuid']]));
    }
}
