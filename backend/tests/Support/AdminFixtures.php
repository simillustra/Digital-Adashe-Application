<?php
declare(strict_types=1);

namespace Adashe\Tests\Support;

use Adashe\Infrastructure\Security\PasswordHasher;
use Adashe\Infrastructure\Security\Random;

/** Staff accounts and logins for admin API tests (used inside ApiTestCase subclasses). */
trait AdminFixtures
{
    protected static string $adminPassword = 'Admin-Pass-123!';

    /** @return array{email:string,id:int,uuid:string} */
    protected function createAdmin(string $role, bool $mustChange = false): array
    {
        $email = strtolower($role) . '.' . bin2hex(random_bytes(5)) . '@adashe.test';
        $uuid = Random::uuid();
        self::$pdo->prepare('INSERT INTO admin_user (Uuid, FullName, Email, PasswordHash, Role, IsActive, MustChangePassword) VALUES (?, ?, ?, ?, ?, 1, ?)')
            ->execute([$uuid, "Test $role", $email, (new PasswordHasher(8192, 1, 1))->hash(self::$adminPassword), $role, $mustChange ? 1 : 0]);
        return ['email' => $email, 'id' => (int) self::$pdo->lastInsertId(), 'uuid' => $uuid];
    }

    /** @return array{token:string,refresh:string,email:string,id:int,uuid:string} */
    protected function adminLogin(string $role): array
    {
        $a = $this->createAdmin($role);
        return $this->adminLoginAs($a['email']) + $a;
    }

    /** @return array{token:string,refresh:string} */
    protected function adminLoginAs(string $email, ?string $password = null): array
    {
        $r = $this->call('POST', '/api/v1/admin/auth/login', ['Email' => $email, 'Password' => $password ?? self::$adminPassword],
            [], '198.51.100.' . random_int(1, 250));
        $this->assertSame(200, $r['status'], json_encode($r['json']) . $this->serverLog());
        return ['token' => $r['json']['data']['AccessToken'], 'refresh' => $r['json']['data']['RefreshToken']];
    }

    protected function adminToken(string $role): string
    {
        return $this->adminLogin($role)['token'];
    }

    /** One BC for a fresh verified member; returns ids. @return array{bcId:int,bcUuid:string,code:string,piId:int,token:string,email:string} */
    protected function memberWithBc(?string $referralCode = null): array
    {
        $m = $this->verifiedMember();
        $body = ['PaymentMethod' => 'CASH'] + ($referralCode === null ? [] : ['ReferralCode' => $referralCode]);
        $r = $this->createBc($m['token'], $body);
        $this->assertSame(201, $r['status'], json_encode($r['json']) . $this->serverLog());
        $uuid = $r['json']['data']['Uuid'];
        return ['bcId' => (int) $this->scalar('SELECT Id FROM board_contribution WHERE Uuid = ?', [$uuid]), 'bcUuid' => $uuid,
            'code' => $r['json']['data']['ReferralCode'], 'piId' => $m['id'], 'token' => $m['token'], 'email' => $m['input']['Email']];
    }
}
