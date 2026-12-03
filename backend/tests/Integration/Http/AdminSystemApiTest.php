<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Http;

use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;

/**
 * Phase 5 deliverables 6, 7, 8 — staff users + role assignment, audit-log search/export, settings, health.
 * Also the staff side of the auth non-negotiable: access ~15 min + refresh ~30 days, rotated on use.
 */
final class AdminSystemApiTest extends ApiTestCase
{
    use AdminFixtures;

    public function testAdminRefreshRotatesAndReuseRevokesTheSession(): void
    {
        $t = $this->adminLogin('TREASURER');
        $r1 = $this->call('POST', '/api/v1/admin/auth/refresh', ['RefreshToken' => $t['refresh']]);
        $this->assertSame(200, $r1['status']);
        $this->assertSame(900, $r1['json']['data']['ExpiresIn']);
        $this->assertNotSame($t['refresh'], $r1['json']['data']['RefreshToken']);
        $this->assertSame(200, $this->call('GET', '/api/v1/admin/payouts', null, self::bearer($r1['json']['data']['AccessToken']))['status']);
        $expires = (string) $this->scalar('SELECT ExpiresAt FROM admin_refresh_token ORDER BY Id DESC LIMIT 1');
        $this->assertSame($this->clock->now()->modify('+30 days')->format('Y-m-d'), substr($expires, 0, 10), 'refresh ~30 d');

        // the old token again → whole session revoked, new tokens stop working too
        $reuse = $this->call('POST', '/api/v1/admin/auth/refresh', ['RefreshToken' => $t['refresh']]);
        $this->assertSame(401, $reuse['status']);
        $this->assertSame(401, $this->call('POST', '/api/v1/admin/auth/refresh', ['RefreshToken' => $r1['json']['data']['RefreshToken']])['status']);
        $this->assertSame(401, $this->call('GET', '/api/v1/admin/payouts', null, self::bearer($r1['json']['data']['AccessToken']))['status']);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'ADMIN_REFRESH_TOKEN_REUSE_DETECTED'
            AND CAST(JSON_EXTRACT(NewValues, '$.AdminUserId') AS UNSIGNED) = ?", [$t['id']]));

        // a member refresh token is not an admin refresh token
        $m = $this->registerMember();
        $this->assertSame(401, $this->call('POST', '/api/v1/admin/auth/refresh', ['RefreshToken' => $m['data']['RefreshToken']])['status']);
    }

    public function testAdminLogoutAndMe(): void
    {
        $t = $this->adminLogin('RISK_MANAGER');
        $me = $this->call('GET', '/api/v1/admin/auth/me', null, self::bearer($t['token']));
        $this->assertSame('RISK_MANAGER', $me['json']['data']['Role']);
        $this->assertContains('risk.write', $me['json']['data']['Permissions']);
        $this->assertNotContains('payout.mark_paid', $me['json']['data']['Permissions']);
        $this->assertSame(204, $this->call('POST', '/api/v1/admin/auth/logout', null, self::bearer($t['token']))['status']);
        $this->assertSame(401, $this->call('GET', '/api/v1/admin/auth/me', null, self::bearer($t['token']))['status']);
        $this->assertSame(401, $this->call('POST', '/api/v1/admin/auth/refresh', ['RefreshToken' => $t['refresh']])['status']);
    }

    public function testInviteStaffMustChangePasswordThenWorks(): void
    {
        $sa = $this->adminToken('SUPER_ADMIN');
        $email = 'treasurer.' . bin2hex(random_bytes(4)) . '@adashe.test';
        $this->assertSame(422, $this->call('POST', '/api/v1/admin/staff-users', ['FullName' => 'T', 'Email' => 'nope', 'Role' => 'BOSS'], self::bearer($sa))['status']);
        $inv = $this->call('POST', '/api/v1/admin/staff-users', ['FullName' => 'Ada Treasurer', 'Email' => strtoupper($email), 'Role' => 'TREASURER'], self::bearer($sa));
        $this->assertSame(201, $inv['status'], json_encode($inv['json']) . $this->serverLog());
        $this->assertSame('no-store', $inv['response']->getHeaderLine('Cache-Control'));
        $staff = $inv['json']['data'];
        $this->assertSame($email, $staff['Email']);
        $this->assertTrue($staff['MustChangePassword']);
        $this->assertGreaterThanOrEqual(16, strlen($staff['TemporaryPassword']));
        $audit = (string) $this->scalar("SELECT NewValues FROM audit_log WHERE Action = 'STAFF_INVITED' ORDER BY Id DESC LIMIT 1");
        $this->assertStringNotContainsString($staff['TemporaryPassword'], $audit, 'temporary password never logged');
        $this->assertSame(409, $this->call('POST', '/api/v1/admin/staff-users', ['FullName' => 'Dup', 'Email' => $email, 'Role' => 'CEO'], self::bearer($sa))['status']);

        // first login: only me / password / logout until the password is changed
        $t = $this->adminLoginAs($email, $staff['TemporaryPassword']);
        $blocked = $this->call('GET', '/api/v1/admin/payouts', null, self::bearer($t['token']));
        $this->assertSame(403, $blocked['status']);
        $this->assertSame('PASSWORD_CHANGE_REQUIRED', $blocked['json']['error']['code']);
        $this->assertTrue($this->call('GET', '/api/v1/admin/auth/me', null, self::bearer($t['token']))['json']['data']['MustChangePassword']);
        $this->assertSame(422, $this->call('POST', '/api/v1/admin/auth/password', ['CurrentPassword' => $staff['TemporaryPassword'], 'Password' => 'short', 'PasswordConfirmation' => 'short'], self::bearer($t['token']))['status']);
        $this->assertSame(422, $this->call('POST', '/api/v1/admin/auth/password', ['CurrentPassword' => 'wrong-password-123', 'Password' => 'A-New-Password-99', 'PasswordConfirmation' => 'A-New-Password-99'], self::bearer($t['token']))['status']);
        $ok = $this->call('POST', '/api/v1/admin/auth/password', ['CurrentPassword' => $staff['TemporaryPassword'], 'Password' => 'A-New-Password-99', 'PasswordConfirmation' => 'A-New-Password-99'], self::bearer($t['token']));
        $this->assertSame(200, $ok['status']);
        $this->assertSame(200, $this->call('GET', '/api/v1/admin/payouts', null, self::bearer($t['token']))['status']);
        $this->assertSame(401, $this->call('POST', '/api/v1/admin/auth/login', ['Email' => $email, 'Password' => $staff['TemporaryPassword']])['status']);
        $this->adminLoginAs($email, 'A-New-Password-99');

        $list = $this->call('GET', '/api/v1/admin/staff-users?role=TREASURER&search=' . urlencode($email), null, self::bearer($sa));
        $this->assertSame([$staff['Uuid']], array_column($list['json']['data'], 'Uuid'));
        $this->assertFalse($list['json']['data'][0]['MustChangePassword']);
    }

    public function testRoleChangeAndDeactivationTakeEffectImmediately(): void
    {
        $sa = $this->adminToken('SUPER_ADMIN');
        $u = $this->adminLogin('TREASURER');
        $url = "/api/v1/admin/staff-users/{$u['uuid']}";
        $this->assertSame(200, $this->call('GET', '/api/v1/admin/payouts', null, self::bearer($u['token']))['status']);

        $r = $this->call('PATCH', $url, ['Role' => 'MEMBER_WELFARE'], self::bearer($sa));
        $this->assertSame(200, $r['status']);
        $this->assertSame('MEMBER_WELFARE', $r['json']['data']['Role']);
        $this->assertSame(403, $this->call('GET', '/api/v1/admin/payouts', null, self::bearer($u['token']))['status'], 'same token, new role');
        $this->assertSame(200, $this->call('GET', '/api/v1/admin/benefits', null, self::bearer($u['token']))['status']);
        $audit = $this->row("SELECT * FROM audit_log WHERE Action = 'STAFF_ROLE_CHANGED' AND EntityId = ?", [$u['id']]);
        $this->assertSame('TREASURER', json_decode($audit['OldValues'], true)['Role']);

        $d = $this->call('PATCH', $url, ['IsActive' => false], self::bearer($sa));
        $this->assertSame(200, $d['status']);
        $this->assertSame(401, $this->call('GET', '/api/v1/admin/benefits', null, self::bearer($u['token']))['status'], 'sessions revoked');
        $this->assertSame(403, $this->call('POST', '/api/v1/admin/auth/login', ['Email' => $u['email'], 'Password' => self::$adminPassword])['status'],
            'deactivated users cannot log in');
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'STAFF_DEACTIVATED' AND EntityId = ?", [$u['id']]));
        $this->assertSame(422, $this->call('PATCH', $url, ['IsActive' => 'no'], self::bearer($sa))['status']);
    }

    public function testLastActiveSuperAdminCannotBeDeactivatedOrDemoted(): void
    {
        $sa = $this->adminLogin('SUPER_ADMIN');
        self::$pdo->prepare("UPDATE admin_user SET IsActive = 0 WHERE Role = 'SUPER_ADMIN' AND Id <> ?")->execute([$sa['id']]);
        $url = "/api/v1/admin/staff-users/{$sa['uuid']}";
        $this->assertSame(422, $this->call('PATCH', $url, ['IsActive' => false], self::bearer($sa['token']))['status']);
        $this->assertSame(422, $this->call('PATCH', $url, ['Role' => 'CEO'], self::bearer($sa['token']))['status']);
        $this->assertSame(200, $this->call('PATCH', $url, ['FullName' => 'Still Super'], self::bearer($sa['token']))['status']);

        $second = $this->createAdmin('SUPER_ADMIN');
        $this->assertSame(200, $this->call('PATCH', $url, ['Role' => 'CEO'], self::bearer($sa['token']))['status'], 'allowed once another super admin is active');
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM admin_user WHERE Role = 'SUPER_ADMIN' AND IsActive = 1"));
        unset($second);
    }

    public function testResetStaffPasswordForcesChange(): void
    {
        $sa = $this->adminToken('SUPER_ADMIN');
        $u = $this->adminLogin('NETWORK_ADMIN');
        $r = $this->call('POST', "/api/v1/admin/staff-users/{$u['uuid']}/reset-password", null, self::bearer($sa));
        $this->assertSame(200, $r['status']);
        $this->assertTrue($r['json']['data']['MustChangePassword']);
        $this->assertSame(401, $this->call('GET', '/api/v1/admin/matrices', null, self::bearer($u['token']))['status'], 'old sessions revoked');
        $t = $this->adminLoginAs($u['email'], $r['json']['data']['TemporaryPassword']);
        $this->assertSame('PASSWORD_CHANGE_REQUIRED', $this->call('GET', '/api/v1/admin/matrices', null, self::bearer($t['token']))['json']['error']['code']);
    }

    public function testRolesMatrixIsReadableByCeoOnlyForReading(): void
    {
        $ceo = $this->adminToken('CEO');
        $r = $this->call('GET', '/api/v1/admin/roles', null, self::bearer($ceo));
        $this->assertSame(200, $r['status']);
        $this->assertCount(7, $r['json']['data']['Roles']);
        $super = array_values(array_filter($r['json']['data']['Roles'], fn($x) => $x['Role'] === 'SUPER_ADMIN'))[0];
        $this->assertSame(count($r['json']['data']['Permissions']), $super['PermissionCount'], 'SUPER_ADMIN holds every permission');
        $this->assertSame(403, $this->call('POST', '/api/v1/admin/staff-users', ['FullName' => 'X Y', 'Email' => 'x@adashe.test', 'Role' => 'CEO'], self::bearer($ceo))['status']);
    }

    public function testAuditLogFiltersPaginationAndAuditedCsvExport(): void
    {
        $sa = $this->adminLogin('SUPER_ADMIN');
        $io = $this->adminLogin('IDENTITY_OFFICER');
        $m = $this->registerMember();
        $uuid = $m['data']['PersonalIdentity']['Uuid'];
        $this->call('PATCH', "/api/v1/admin/personal-identities/$uuid/kyc", ['KycStatus' => 'VERIFIED'], self::bearer($io['token']));

        $r = $this->call('GET', "/api/v1/admin/audit-logs?actor_type=admin&actor_id={$io['id']}&action=KYC_VERIFIED", null, self::bearer($sa['token']));
        $this->assertSame(200, $r['status']);
        $this->assertSame(1, $r['json']['meta']['total']);
        $e = $r['json']['data'][0];
        $this->assertSame('Test IDENTITY_OFFICER', $e['ActorName']);
        $this->assertSame('personal_identity', $e['EntityType']);
        $this->assertSame(['KycStatus' => 'PENDING'], $e['OldValues']);

        $today = $this->clock->now()->format('Y-m-d');
        $byDate = $this->call('GET', "/api/v1/admin/audit-logs?from=$today&to=$today&per_page=5&page=2", null, self::bearer($sa['token']));
        $this->assertSame(200, $byDate['status']);
        $this->assertSame(2, $byDate['json']['meta']['page']);
        $this->assertLessThanOrEqual(5, count($byDate['json']['data']));
        $this->assertSame(422, $this->call('GET', '/api/v1/admin/audit-logs?from=2026-02-30', null, self::bearer($sa['token']))['status']);
        $this->assertSame(422, $this->call('GET', '/api/v1/admin/audit-logs?actor_type=ROBOT', null, self::bearer($sa['token']))['status']);

        $csv = $this->call('GET', "/api/v1/admin/audit-logs?action=KYC_VERIFIED&actor_id={$io['id']}&format=csv", null, self::bearer($sa['token']));
        $this->assertSame(200, $csv['status']);
        $this->assertStringStartsWith('text/csv', $csv['response']->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('attachment;', $csv['response']->getHeaderLine('Content-Disposition'));
        $lines = array_values(array_filter(explode("\n", (string) $csv['response']->getBody())));
        $this->assertStringStartsWith('Id,CreatedAt,ActorType', $lines[0]);
        $this->assertCount(2, $lines);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE Action = 'AUDIT_LOG_EXPORTED' AND ActorId = ?", [$sa['id']]));
    }

    public function testCsvCellsCannotRunAsSpreadsheetFormulas(): void
    {
        $sa = $this->adminLogin('SUPER_ADMIN');
        self::$pdo->prepare("INSERT INTO audit_log (ActorType, ActorId, Action, EntityType, IpAddress) VALUES ('ADMIN', ?, 'CSV_PROBE', '=HYPERLINK(\"http://x\")', '@1')")->execute([$sa['id']]);
        $csv = (string) $this->call('GET', '/api/v1/admin/audit-logs?action=CSV_PROBE&format=csv', null, self::bearer($sa['token']))['response']->getBody();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'@1", $csv);
    }

    public function testSettingsMoneyKeysAreLockedOthersAudited(): void
    {
        $sa = $this->adminLogin('SUPER_ADMIN');
        $l = $this->call('GET', '/api/v1/admin/settings', null, self::bearer($sa['token']));
        $this->assertSame(200, $l['status']);
        $byKey = array_column($l['json']['data'], null, 'SettingKey');
        $this->assertSame('375000.00', $byKey['PAYOUT_L9_GROSS']['SettingValue']);
        $this->assertTrue($byKey['PAYOUT_L9_GROSS']['Locked']);
        $this->assertFalse($byKey['WEEKLY_PAYOUT_DAY']['Locked']);

        $locked = $this->call('PATCH', '/api/v1/admin/settings/PAYOUT_L3', ['SettingValue' => '7600.00'], self::bearer($sa['token']));
        $this->assertSame(422, $locked['status']);
        $this->assertSame('7500.00', $this->scalar("SELECT SettingValue FROM system_setting WHERE SettingKey = 'PAYOUT_L3'"));
        $this->assertSame('7500.00', (string) $this->scalar("SELECT fn_GetPayoutAmount('L3')"));

        $this->assertSame(422, $this->call('PATCH', '/api/v1/admin/settings/WEEKLY_PAYOUT_DAY', ['SettingValue' => 'FUNDAY'], self::bearer($sa['token']))['status']);
        $ok = $this->call('PATCH', '/api/v1/admin/settings/weekly_payout_day', ['SettingValue' => 'thursday'], self::bearer($sa['token']));
        $this->assertSame(200, $ok['status']);
        $this->assertSame('THURSDAY', $ok['json']['data']['SettingValue']);
        $this->assertSame('Test SUPER_ADMIN', $ok['json']['data']['UpdatedBy']);
        $a = $this->row("SELECT * FROM audit_log WHERE Action = 'SETTING_UPDATED' AND ActorId = ?", [$sa['id']]);
        $this->assertSame('FRIDAY', json_decode($a['OldValues'], true)['SettingValue']);
        $this->assertSame(404, $this->call('PATCH', '/api/v1/admin/settings/NO_SUCH_KEY', ['SettingValue' => 'x'], self::bearer($sa['token']))['status']);
        $this->call('PATCH', '/api/v1/admin/settings/WEEKLY_PAYOUT_DAY', ['SettingValue' => 'FRIDAY'], self::bearer($sa['token']));
    }

    public function testHealthIsPublicAndQueueHealthIsSuperAdminOnly(): void
    {
        $h = $this->call('GET', '/api/v1/health');
        $this->assertSame(200, $h['status']);
        $this->assertSame(['status', 'checks', 'version', 'timestamp'], array_keys($h['json']));
        $this->assertSame('ok', $h['json']['status']);
        $this->assertSame('ok', $h['json']['checks']['database']);
        $this->assertSame('1.1.0', $h['json']['version']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $h['json']['timestamp']);

        $q = $this->call('GET', '/api/v1/health/queue', null, self::bearer($this->adminToken('SUPER_ADMIN')));
        $this->assertSame(200, $q['status']);
        $this->assertSame('sync', $q['json']['data']['Driver']);
        $this->assertSame('notifications', $q['json']['data']['Queues'][0]['Name']);
        $this->assertSame(401, $this->call('GET', '/api/v1/health/queue')['status']);
    }
}
